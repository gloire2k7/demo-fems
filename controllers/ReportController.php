<?php

class ReportController extends Controller
{
    public function index()
    {
        AuthMiddleware::check();
        $role = $_SESSION['role_name'] ?? '';

        if ($role === 'Inspector') {
            $userId = (int) $_SESSION['user_id'];
            $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
            $limit = 5;
            $offset = ($page - 1) * $limit;

            $db = Database::getConnection();
            $stmt = $db->prepare("SELECT COUNT(*) FROM generated_reports WHERE user_id = ?");
            $stmt->execute([$userId]);
            $totalReports = $stmt->fetchColumn();

            $stmt = $db->prepare(
                "SELECT * FROM generated_reports WHERE user_id = ? ORDER BY created_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->bindValue(3, $offset, PDO::PARAM_INT);
            $stmt->execute();
            $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $this->jsonResponse([
                "reports" => $reports,
                "total" => $totalReports,
                "page" => $page,
                "last_page" => ceil($totalReports / $limit)
            ]);
            return;
        }

        AuthMiddleware::hasRoleOrPermission(['Super Admin', 'Admin'], 'reports.view');

        $db = Database::getConnection();
        $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
        $limit = 5;
        $offset = ($page - 1) * $limit;

        // Company users only ever see the reports they generated themselves.
        $ownOnly = ($role === 'Company User');
        $where = $ownOnly ? 'WHERE user_id = :uid' : '';

        $stmt = $db->prepare("SELECT COUNT(*) FROM generated_reports $where");
        if ($ownOnly) {
            $stmt->bindValue(':uid', (int) $_SESSION['user_id'], PDO::PARAM_INT);
        }
        $stmt->execute();
        $totalReports = $stmt->fetchColumn();

        $stmt = $db->prepare("SELECT * FROM generated_reports $where ORDER BY created_at DESC LIMIT :limit OFFSET :offset");
        if ($ownOnly) {
            $stmt->bindValue(':uid', (int) $_SESSION['user_id'], PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->jsonResponse([
            "reports" => $reports,
            "total" => $totalReports,
            "page" => $page,
            "last_page" => ceil($totalReports / $limit)
        ]);
    }

    public function generate()
    {
        AuthMiddleware::check();
        $role = $_SESSION['role_name'] ?? '';

        // Accept both form posts and JSON bodies.
        $input = $_POST ?: ($this->getJsonInput() ?: []);
        $type = (string) ($input['type'] ?? 'inventory');
        $format = strtolower((string) ($input['format'] ?? 'pdf'));
        $startDate = $this->validDate($input['start_date'] ?? null);
        $endDate = $this->validDate($input['end_date'] ?? null);
        $userId = (int) $_SESSION['user_id'];
        $companyId = isset($_SESSION['company_id']) ? (int) $_SESSION['company_id'] : 0;

        if (!in_array($format, ['csv', 'pdf'], true)) {
            $this->jsonResponse(["message" => "Format must be csv or pdf"], 400);
        }
        if (!empty($input['start_date']) && !$startDate || !empty($input['end_date']) && !$endDate) {
            $this->jsonResponse(["message" => "Dates must be in YYYY-MM-DD format"], 400);
        }
        if ($startDate && $endDate && $startDate > $endDate) {
            $this->jsonResponse(["message" => "Start date must be before end date"], 400);
        }

        if ($role === 'Inspector') {
            if ($type !== 'my_inspections') {
                $this->jsonResponse(["message" => "Inspectors can only generate my_inspections reports"], 403);
            }
        } elseif ($role === 'Company User') {
            // Clients only get reports about their own company.
            AuthMiddleware::hasPermission('reports.generate');
            if (!$companyId || !in_array($type, ['my_units', 'my_compliance', 'my_orders'], true)) {
                $this->jsonResponse(["message" => "This report type is not available for your account"], 403);
            }
        } else {
            AuthMiddleware::hasRoleOrPermission(['Super Admin', 'Admin'], 'reports.generate');
            if (strpos($type, 'my_') === 0) {
                $this->jsonResponse(["message" => "Invalid report type"], 400);
            }
        }
        $rangeParams = ($startDate && $endDate)
            ? [':start' => $startDate . ' 00:00:00', ':end' => $endDate . ' 23:59:59']
            : [];

        require_once __DIR__ . '/../helpers/report_pdf_helper.php';
        require_once __DIR__ . '/../helpers/excel_helper.php';

        $db = Database::getConnection();
        $data = [];
        $headers = [];
        $title = "";

        switch ($type) {
            case 'my_inspections':
                $title = "My Inspections Report";
                $headers = ['ID', 'Serial', 'Location', 'Client', 'Result', 'Inspection Date', 'Notes'];
                $assignmentModel = new InspectionAssignment();
                $rows = $assignmentModel->getCompletedForInspector($userId);
                foreach ($rows as $row) {
                    $data[] = [
                        'ID' => $row['id'],
                        'Serial' => $row['serial_number'],
                        'Location' => $row['location_name'] ?? '—',
                        'Client' => $row['company_name'] ?? '—',
                        'Result' => $row['result_status'],
                        'Inspection Date' => $row['inspection_date'],
                        'Notes' => $row['notes'] ?? '',
                    ];
                }
                break;

            case 'inventory':
                $title = "Inventory Report";
                $headers = ['ID', 'Serial', 'Type', 'Capacity', 'Status', 'Client'];
                $where = $rangeParams ? "WHERE f.created_at BETWEEN :start AND :end" : '';
                $query = "SELECT f.id, f.serial_number, f.type, f.capacity, f.status, c.company_name
                          FROM fire_extinguishers f
                          LEFT JOIN clients c ON f.client_id = c.id $where ORDER BY f.created_at DESC";
                $stmt = $db->prepare($query);
                $stmt->execute($rangeParams);
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'orders':
                $title = "Orders Report";
                $headers = ['ID', 'Client', 'Status', 'Total (RWF)', 'Date'];
                $where = $rangeParams ? "WHERE o.created_at BETWEEN :start AND :end" : '';
                $query = "SELECT o.id, c.company_name, o.status, o.total_price, DATE(o.created_at) as order_date
                          FROM orders o LEFT JOIN clients c ON o.client_id = c.id
                          $where ORDER BY o.created_at DESC";
                $stmt = $db->prepare($query);
                $stmt->execute($rangeParams);
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'expired':
                $title = "Expired Extinguisher Report";
                $headers = ['ID', 'Serial', 'Type', 'Capacity', 'Expiry Date', 'Client'];
                $query = "SELECT f.id, f.serial_number, f.type, f.capacity, f.expiry_date, c.company_name 
                          FROM fire_extinguishers f 
                          LEFT JOIN clients c ON f.client_id = c.id 
                          WHERE f.expiry_date < CURDATE()";
                $stmt = $db->prepare($query);
                $stmt->execute();
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'compliance':
                $title = "Inspection Compliance Report";
                $headers = ['Ext. ID', 'Serial', 'Type', 'Last Inspection', 'Next Due', 'Status'];
                $query = "SELECT f.id, f.serial_number, f.type, MAX(i.inspection_date) AS last_insp,
                                 MAX(i.next_due_date) AS next_due, f.status
                          FROM fire_extinguishers f
                          JOIN inspections i ON f.id = i.extinguisher_id
                          GROUP BY f.id, f.serial_number, f.type, f.status
                          HAVING next_due < CURDATE() OR next_due IS NULL";
                $stmt = $db->prepare($query);
                $stmt->execute();
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'service':
                $title = "Service & Maintenance History";
                $headers = ['Ext. ID', 'Serial', 'Type', 'Service', 'Date', 'Admin'];
                $query = "SELECT f.id, f.serial_number, f.type, m.service_type, m.service_date, u.name 
                          FROM maintenance_records m
                          JOIN fire_extinguishers f ON m.extinguisher_id = f.id
                          JOIN users u ON m.performed_by = u.id";

                if ($startDate && $endDate) {
                    $query .= " WHERE m.service_date BETWEEN :start AND :end";
                }

                $stmt = $db->prepare($query);
                if ($startDate && $endDate) {
                    $stmt->bindParam(':start', $startDate);
                    $stmt->bindParam(':end', $endDate);
                }
                $stmt->execute();
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            // ---- Client-scoped reports (Company User) ----
            case 'my_units':
                $title = "My Extinguishers Report";
                $headers = ['Serial', 'Type', 'Capacity (kg)', 'Status', 'Location', 'Expiry Date'];
                $stmt = $db->prepare(
                    "SELECT f.serial_number, f.type, f.capacity, f.status, l.location_name, f.expiry_date
                     FROM fire_extinguishers f
                     LEFT JOIN locations l ON l.id = f.location_id
                     WHERE f.client_id = :cid
                     ORDER BY l.location_name, f.serial_number"
                );
                $stmt->execute([':cid' => $companyId]);
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'my_compliance':
                $title = "Compliance Status Report";
                $headers = ['Serial', 'Type', 'Location', 'Status', 'Expiry Date', 'Compliance'];
                $stmt = $db->prepare(
                    "SELECT f.serial_number, f.type, l.location_name, f.status, f.expiry_date,
                            CASE
                              WHEN f.status IN ('expired', 'condemned') OR f.expiry_date < CURDATE() THEN 'Non-compliant'
                              WHEN f.status IN ('requires_refill', 'requires_maintenance', 'unfilled', 'under_maintenance') THEN 'Action required'
                              WHEN f.expiry_date < DATE_ADD(CURDATE(), INTERVAL 30 DAY) THEN 'Due within 30 days'
                              ELSE 'Compliant'
                            END AS compliance
                     FROM fire_extinguishers f
                     LEFT JOIN locations l ON l.id = f.location_id
                     WHERE f.client_id = :cid
                     ORDER BY f.expiry_date IS NULL, f.expiry_date"
                );
                $stmt->execute([':cid' => $companyId]);
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'my_orders':
                $title = "My Orders Report";
                $headers = ['Order #', 'Type', 'Capacity (kg)', 'Quantity', 'Status', 'Total (RWF)', 'Date'];
                $where = 'WHERE o.client_id = :cid' . ($rangeParams ? ' AND o.created_at BETWEEN :start AND :end' : '');
                $stmt = $db->prepare(
                    "SELECT o.id, o.type, o.capacity, o.quantity, o.status, o.total_price, DATE(o.created_at) AS order_date
                     FROM orders o $where ORDER BY o.created_at DESC"
                );
                $stmt->execute([':cid' => $companyId] + $rangeParams);
                $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;

            default:
                $this->jsonResponse(["message" => "Invalid report type"], 400);
        }

        $reportName = $title . ($startDate && $endDate ? " - ($startDate to $endDate)" : " - " . date('Y-m-d'));
        $dateRange = ($startDate && $endDate) ? "{$startDate} to {$endDate}" : null;
        // Random suffix: files under /uploads are publicly served, so names must not be guessable.
        $fileName = preg_replace('/[^a-z0-9_\-]+/', '_', strtolower($title)) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $format;
        $uploadDir = __DIR__ . '/../uploads/reports/';
        
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $fullPath = $uploadDir . $fileName;

        if ($format === 'csv') {
            require_once __DIR__ . '/../helpers/pdf_branding_helper.php';
            PdfBrandingHelper::writeCsvFile($fullPath, $title, $headers, $data, $dateRange);
            $filePath = '/uploads/reports/' . $fileName;
        } else {
            $filePath = ReportPDFHelper::generate($title, $headers, $data, $dateRange);
            $fileName = basename($filePath);
        }

        // Save to DB
        $stmt = $db->prepare("INSERT INTO generated_reports (user_id, name, type, file_path, format, start_date, end_date) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$userId, $reportName, $title, $filePath, $format, $startDate, $endDate]);
        $reportId = (int) $db->lastInsertId();

        require_once __DIR__ . '/../helpers/audit_helper.php';
        AuditHelper::log('export', 'report', $reportId, $reportName,
            strtoupper($format) . ' report generated');

        $this->jsonResponse([
            "message" => "Report generated successfully",
            "report" => [
                "name" => $reportName,
                "file_path" => $filePath
            ]
        ]);
    }

    public function exportZip()
    {
        AuthMiddleware::hasRoleOrPermission(['Super Admin', 'Admin'], 'reports.export');

        $uploadDir = __DIR__ . '/../uploads/reports/';
        $zipName = 'fems_reports_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.zip';
        $zipPath = $uploadDir . $zipName;

        if (!file_exists($uploadDir)) {
            $this->jsonResponse(["message" => "No reports found"], 404);
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
            $this->jsonResponse(["message" => "Could not create ZIP file"], 500);
        }

        // Only include files recorded as generated reports (never activity-log
        // exports or earlier ZIPs that also live in this folder).
        $baseDir = realpath($uploadDir);
        $rows = Database::getConnection()->query("SELECT file_path FROM generated_reports")->fetchAll(PDO::FETCH_COLUMN);
        $added = 0;
        foreach (array_unique($rows) as $publicPath) {
            $filePath = realpath(__DIR__ . '/..' . $publicPath);
            if ($filePath && $baseDir && strpos($filePath, $baseDir . DIRECTORY_SEPARATOR) === 0 && is_file($filePath)) {
                $zip->addFile($filePath, basename($filePath));
                $added++;
            }
        }

        if ($added === 0) {
            $zip->close();
            @unlink($zipPath);
            $this->jsonResponse(["message" => "No reports found"], 404);
        }
        $zip->close();

        if (file_exists($zipPath)) {
            require_once __DIR__ . '/../helpers/audit_helper.php';
            AuditHelper::log('export', 'report', null, $zipName, 'Bulk reports ZIP export');
            $this->jsonResponse([
                "message" => "ZIP exported successfully",
                "file_path" => "/uploads/reports/" . $zipName
            ]);
        } else {
            $this->jsonResponse(["message" => "Failed to generate ZIP"], 500);
        }
    }

    /** Return the date if it is a valid YYYY-MM-DD string, otherwise null. */
    private function validDate($value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $value);
        return ($d && $d->format('Y-m-d') === $value) ? $value : null;
    }
}
