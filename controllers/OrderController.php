<?php

require_once __DIR__ . '/../helpers/mail_helper.php';
require_once __DIR__ . '/../helpers/notification_helper.php';
require_once __DIR__ . '/../helpers/audit_helper.php';

class OrderController extends Controller
{
    private $orderModel;
    private $extModel;
    private $priceModel;

    public function __construct()
    {
        $this->orderModel = new Order();
        $this->extModel = new Extinguisher();
        $this->priceModel = new ProductPrice();
    }

    public function index()
    {
        AuthMiddleware::check();
        $roleName = $_SESSION['role_name'] ?? '';
        $companyId = $_SESSION['company_id'] ?? null;
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(5, max(1, (int) ($_GET['limit'] ?? 5)));

        if (in_array($roleName, ['Super Admin', 'Admin'], true)) {
            if ($roleName === 'Admin') {
                AuthMiddleware::hasPermission('orders.view');
            }
            $this->jsonResponse($this->orderModel->findPaginated($page, $limit));
        }

        if (!$companyId) {
            $this->jsonResponse(["message" => "No client linked to this account."], 400);
        }
        $this->jsonResponse($this->orderModel->findPaginated($page, $limit, $companyId));
    }

    public function show($id)
    {
        AuthMiddleware::check();
        $order = $this->orderModel->findById($id);
        if (!$order) {
            $this->jsonResponse(["message" => "Order not found"], 404);
        }

        $role = $_SESSION['role_name'] ?? '';
        if ($role === 'Company User') {
            if ((int) $order['client_id'] !== (int) ($_SESSION['company_id'] ?? 0)) {
                $this->jsonResponse(["message" => "Forbidden"], 403);
            }
        } else {
            AuthMiddleware::hasPermission('orders.view');
        }

        $available = $this->extModel->findAvailableInStock($order['type'], $order['capacity'], 9999);
        $stockCount = count($available);
        $qty = (int) $order['quantity'];

        $order['stock_available'] = $stockCount;
        $order['can_grant_full'] = $stockCount >= $qty;
        $order['max_grantable'] = min($stockCount, $qty);
        $order['stock_shortfall'] = max(0, $qty - $stockCount);

        if ($role !== 'Company User') {
            $order['assigned_units'] = $this->getAssignedUnits($id);
        }

        $this->jsonResponse($order);
    }

    public function store()
    {
        AuthMiddleware::check();
        $clientId = $_SESSION['company_id'] ?? null;
        if (!$clientId) {
            $this->jsonResponse(["message" => "Your account is not linked to a company."], 400);
        }

        $data = $this->getJsonInput();
        $required = ['type', 'capacity', 'quantity', 'delivery_address', 'payment_method'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || (is_string($data[$field]) && trim($data[$field]) === '')) {
                $this->jsonResponse(["message" => "Missing field: $field"], 400);
            }
        }

        if (!$this->priceModel->validateType($data['type'])) {
            $this->jsonResponse(['message' => 'Invalid extinguisher type'], 400);
        }
        if (!$this->priceModel->validateCapacity($data['capacity'])) {
            $this->jsonResponse(['message' => 'Capacity must be 6, 9, or 12 kg'], 400);
        }

        $quantity = max(1, (int) $data['quantity']);
        $capacity = $this->priceModel->normalizeCapacity($data['capacity']);
        $unitPrice = $this->priceModel->getPrice($data['type'], $capacity);

        if ($unitPrice === null) {
            $this->jsonResponse(['message' => 'Price not configured for this product. Contact administrator.'], 400);
        }

        $orderData = [
            'client_id' => $clientId,
            'type' => $data['type'],
            'capacity' => $capacity,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice * $quantity,
            'delivery_address' => trim($data['delivery_address']),
            'payment_method' => trim($data['payment_method']),
            'notes' => $data['notes'] ?? null,
        ];

        $orderId = $this->orderModel->create($orderData);
        if ($orderId) {
            NotificationHelper::notifyByPermission('orders.view', 'info', 'New order submitted',
                "Order #{$orderId}: {$quantity}× {$data['type']} {$capacity} from client.",
                '/admin-orders', 'order', (int) $orderId, "order_new:{$orderId}");
            AuditHelper::log('create', 'order', (int) $orderId, "Order #{$orderId}",
                "{$quantity}× {$data['type']} {$capacity} kg");
            $this->jsonResponse([
                'message' => 'Order submitted successfully. Awaiting admin review.',
                'order_id' => $orderId,
                'unit_price' => $unitPrice,
                'total_price' => $unitPrice * $quantity,
            ], 201);
        }
        $this->jsonResponse(["message" => "Failed to place order"], 500);
    }

    public function grant($id)
    {
        AuthMiddleware::hasPermission('orders.grant');

        $order = $this->orderModel->findById($id);
        if (!$order || $order['status'] !== 'pending') {
            $this->jsonResponse(["message" => "Order not found or not pending"], 400);
        }

        $data = $this->getJsonInput();
        $grantQty = isset($data['quantity']) ? (int) $data['quantity'] : (int) $order['quantity'];
        $deliveryDate = $data['expected_delivery_date'] ?? null;

        if (!$deliveryDate) {
            $this->jsonResponse(['message' => 'Expected delivery date is required'], 400);
        }
        if ($grantQty < 1 || $grantQty > (int) $order['quantity']) {
            $this->jsonResponse(['message' => 'Invalid grant quantity'], 400);
        }

        $d = DateTime::createFromFormat('!Y-m-d', (string) $deliveryDate);
        if (!$d || $d->format('Y-m-d') !== $deliveryDate) {
            $this->jsonResponse(['message' => 'Expected delivery date must be YYYY-MM-DD'], 400);
        }

        // Allocate stock atomically: lock the order and the chosen units so two
        // admins granting at the same time can never hand out the same unit.
        $db = Database::getConnection();
        $remainderOrderId = null;
        $remainderQty = (int) $order['quantity'] - $grantQty;
        try {
            $db->beginTransaction();

            $lock = $db->prepare("SELECT status FROM orders WHERE id = ? FOR UPDATE");
            $lock->execute([$id]);
            if ($lock->fetchColumn() !== 'pending') {
                $db->rollBack();
                $this->jsonResponse(["message" => "Order is no longer pending"], 409);
            }

            $cap = preg_replace('/[^0-9]/', '', (string) $order['capacity']);
            $stmt = $db->prepare(
                "SELECT * FROM fire_extinguishers
                 WHERE client_id IS NULL AND status = 'filled' AND type = :type
                   AND REPLACE(REPLACE(LOWER(capacity), ' kg', ''), 'kg', '') = :capacity
                 ORDER BY expiry_date IS NULL, expiry_date DESC, id
                 LIMIT :limit
                 FOR UPDATE"
            );
            $stmt->bindValue(':type', $order['type']);
            $stmt->bindValue(':capacity', $cap);
            $stmt->bindValue(':limit', $grantQty, PDO::PARAM_INT);
            $stmt->execute();
            $selected = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (count($selected) < $grantQty) {
                $db->rollBack();
                $this->jsonResponse([
                    'message' => "Insufficient stock. Requested: {$grantQty}, Available: " . count($selected),
                    'stock_available' => count($selected),
                ], 409);
            }

            $alloc = $db->prepare(
                "UPDATE fire_extinguishers SET client_id = :client_id, order_id = :order_id
                 WHERE id = :id AND client_id IS NULL"
            );
            foreach ($selected as $unit) {
                $alloc->execute([':client_id' => $order['client_id'], ':order_id' => $id, ':id' => $unit['id']]);
                if ($alloc->rowCount() !== 1) {
                    throw new RuntimeException("Unit {$unit['id']} was allocated concurrently");
                }
                $this->extModel->logMovement($unit['id'], 'allocated', $_SESSION['user_id'], "Order #$id");
            }

            $this->orderModel->updateStatus($id, 'granted', [
                'granted_quantity' => $grantQty,
                'expected_delivery_date' => $deliveryDate,
            ]);

            if ($remainderQty > 0) {
                $remainderOrderId = $this->orderModel->create([
                    'client_id' => $order['client_id'],
                    'type' => $order['type'],
                    'capacity' => $order['capacity'],
                    'quantity' => $remainderQty,
                    'unit_price' => $order['unit_price'],
                    'total_price' => $order['unit_price'] * $remainderQty,
                    'delivery_address' => $order['delivery_address'],
                    'payment_method' => $order['payment_method'],
                    'notes' => 'Remainder from order #' . $id,
                    'parent_order_id' => $id,
                ]);
            }

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[FEMS] grant order ' . $id . ': ' . $e->getMessage());
            $this->jsonResponse(['message' => 'Could not grant the order — no stock was changed. Please try again.'], 500);
        }

        // Labels are generated after commit; failures here never affect the allocation.
        require_once __DIR__ . '/../helpers/pdf_helper.php';
        $pdfFiles = [];
        foreach ($selected as $unit) {
            $labelData = [
                'serial_number' => $unit['serial_number'],
                'type' => $unit['type'],
                'capacity' => $unit['capacity'],
                'client_name' => $order['client_name'] ?? 'Client',
                'filling_date' => $unit['filling_date'] ?? date('Y-m-d'),
                'expiry_date' => $unit['expiry_date'] ?? 'N/A',
            ];
            try {
                $pdfPath = PDFHelper::generateLabel($unit['id'], $labelData);
                $ext = $this->extModel->findById($unit['id']);
                $ext['label_pdf_path'] = $pdfPath;
                $this->extModel->update($unit['id'], $ext);
                $pdfFiles[] = __DIR__ . '/..' . $pdfPath;
            } catch (Throwable $e) {
                error_log('[FEMS] label for unit ' . $unit['id'] . ': ' . $e->getMessage());
            }
        }

        MailHelper::sendOrderStatusUpdate(
            $order['client_email'],
            $id,
            $remainderQty > 0 ? 'partially_granted' : 'granted',
            null,
            $deliveryDate,
            $grantQty,
            (int) $order['quantity']
        );

        $grantLabel = $remainderQty > 0 ? 'partially approved' : 'approved';
        NotificationHelper::notifyCompanyUsers(
            (int) $order['client_id'],
            'info',
            'Order ' . $grantLabel,
            "Order #{$id}: {$grantQty} unit(s) {$grantLabel}. Expected delivery: {$deliveryDate}.",
            '/my-orders',
            'order',
            (int) $id,
            "order_granted:{$id}"
        );

        $zipUrl = $this->createLabelZip($id, $pdfFiles);

        AuditHelper::log('grant', 'order', (int) $id, "Order #{$id}",
            "Granted {$grantQty} unit(s), delivery {$deliveryDate}");

        $this->jsonResponse([
            'message' => $remainderQty > 0
                ? "Partially granted {$grantQty} of {$order['quantity']} units. Remainder order #{$remainderOrderId} created."
                : 'Order fully granted.',
            'units_assigned' => array_column($selected, 'serial_number'),
            'granted_quantity' => $grantQty,
            'remainder_order_id' => $remainderOrderId,
            'labels_zip' => $zipUrl,
        ]);
    }

    public function confirm($id)
    {
        AuthMiddleware::hasPermission('orders.grant');
        $order = $this->orderModel->findById($id);
        if (!$order) {
            $this->jsonResponse(["message" => "Order not found"], 404);
        }

        $data = $this->getJsonInput();
        if (($data['action'] ?? '') === 'deny') {
            if ($order['status'] !== 'pending') {
                $this->jsonResponse(['message' => 'Only pending orders can be denied'], 400);
            }
            $reason = trim($data['reason'] ?? '') ?: 'No reason provided';
            $this->orderModel->updateStatus($id, 'cancelled', ['denial_reason' => $reason]);
            MailHelper::sendOrderStatusUpdate($order['client_email'], $id, 'cancelled', $reason);
            NotificationHelper::notifyCompanyUsers((int) $order['client_id'], 'critical', 'Order denied',
                "Order #{$id} was denied. Reason: {$reason}", '/my-orders', 'order', (int) $id, "order_denied:{$id}");
            AuditHelper::log('deny', 'order', (int) $id, "Order #{$id}", $reason);
            $this->jsonResponse(['message' => 'Order denied.']);
        }
        $this->jsonResponse(["message" => "Unknown action"], 400);
    }

    public function deliver($id)
    {
        AuthMiddleware::check();
        $order = $this->orderModel->findById($id);
        if (!$order) {
            $this->jsonResponse(["message" => "Order not found"], 404);
        }

        $role = $_SESSION['role_name'] ?? '';

        if ($role === 'Company User') {
            if ((int) $order['client_id'] !== (int) ($_SESSION['company_id'] ?? 0)) {
                $this->jsonResponse(["message" => "Forbidden"], 403);
            }
            if ($order['status'] !== 'granted') {
                $this->jsonResponse(["message" => "Order must be approved before confirming delivery"], 400);
            }
            $this->orderModel->updateStatus($id, 'delivered', ['client_confirmed' => true]);
            MailHelper::sendOrderStatusUpdate($order['client_email'], $id, 'delivered');
            NotificationHelper::notifyByPermission('orders.view', 'info', 'Order delivery confirmed',
                "Client confirmed delivery for order #{$id}.", '/admin-orders', 'order', (int) $id, "order_delivered:{$id}");
            AuditHelper::log('deliver', 'order', (int) $id, "Order #{$id}", 'Client confirmed delivery');
            $this->jsonResponse(['message' => 'Delivery confirmed. Thank you!']);
        }

        AuthMiddleware::hasPermission('orders.deliver');
        if ($order['status'] !== 'granted') {
            $this->jsonResponse(["message" => "Order must be in granted status"], 400);
        }
        $this->orderModel->updateStatus($id, 'delivered');
        MailHelper::sendOrderStatusUpdate($order['client_email'], $id, 'delivered');
        NotificationHelper::notifyCompanyUsers((int) $order['client_id'], 'info', 'Order delivered',
            "Order #{$id} has been marked as delivered.", '/my-orders', 'order', (int) $id, "order_delivered_client:{$id}");
        AuditHelper::log('deliver', 'order', (int) $id, "Order #{$id}", 'Marked as delivered by admin');
        $this->jsonResponse(['message' => 'Order marked as delivered.']);
    }

    private function getAssignedUnits($orderId)
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            "SELECT id, serial_number, type, capacity, status FROM fire_extinguishers WHERE order_id = ?"
        );
        $stmt->execute([$orderId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function createLabelZip($orderId, array $pdfFiles)
    {
        $zipDir = __DIR__ . '/../uploads/order_zips/';
        if (!is_dir($zipDir)) {
            mkdir($zipDir, 0777, true);
        }
        $zipFilename = "order_{$orderId}_labels_" . bin2hex(random_bytes(6)) . ".zip";
        $zipPath = $zipDir . $zipFilename;
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach ($pdfFiles as $file) {
                if (file_exists($file)) {
                    $zip->addFile($file, basename($file));
                }
            }
            $zip->close();
            return '/uploads/order_zips/' . $zipFilename;
        }
        return null;
    }
}
