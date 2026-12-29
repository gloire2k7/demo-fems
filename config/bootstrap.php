<?php
/**
 * FEMS configuration bootstrap.
 *
 * Loads settings from (highest priority first):
 *   1. Real environment variables (Docker, Apache SetEnv, hosting panel)
 *   2. A `.env` file in the project root (see .env.example)
 *   3. Built-in development defaults
 *
 * Legacy support: if a hand-written config/database.php or config/app.php
 * exists (older deployments), it is still loaded and takes precedence, so
 * existing servers keep working without changes.
 *
 * Include this file (once) from any entry point instead of config/database.php.
 */

if (defined('FEMS_BOOTSTRAPPED')) {
    return;
}
define('FEMS_BOOTSTRAPPED', true);
define('FEMS_ROOT', dirname(__DIR__));

// ---------------------------------------------------------------------------
// .env loader (minimal, dependency-free). Does not override real env vars.
// ---------------------------------------------------------------------------
(function () {
    $file = FEMS_ROOT . '/.env';
    if (!is_readable($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (strncmp($key, 'export ', 7) === 0) {
            $key = trim(substr($key, 7));
        }
        $len = strlen($value);
        if ($len >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$len - 1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
        }
    }
})();

if (!function_exists('env')) {
    /**
     * Read a configuration value from the environment.
     * Strings "true"/"false"/"null"/"" are converted to their PHP equivalents.
     */
    function env(string $key, $default = null)
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }
        if ($value === null) {
            return $default;
        }
        switch (strtolower((string) $value)) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'null':
                return null;
            case '':
                return $default;
        }
        return $value;
    }
}

if (!function_exists('app_debug')) {
    /** True when APP_DEBUG is on — controls whether internal errors are shown to API clients. */
    function app_debug(): bool
    {
        // Safe default: an unconfigured server is treated as production.
        return (bool) env('APP_DEBUG', env('APP_ENV', 'production') === 'local');
    }
}

// ---------------------------------------------------------------------------
// Database
// ---------------------------------------------------------------------------
if (is_readable(__DIR__ . '/database.php')) {
    require_once __DIR__ . '/database.php';   // legacy hand-written config
}

if (!class_exists('Database')) {
    class Database
    {
        private static $connection = null;

        public static function getConnection(): PDO
        {
            if (self::$connection === null) {
                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    env('DB_HOST', '127.0.0.1'),
                    env('DB_PORT', '3306'),
                    env('DB_NAME', 'fems_db')
                );
                try {
                    self::$connection = new PDO($dsn, env('DB_USER', 'root'), (string) env('DB_PASS', ''), [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    ]);
                } catch (PDOException $e) {
                    error_log('[FEMS] Database connection failed: ' . $e->getMessage());
                    if (PHP_SAPI === 'cli') {
                        fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . PHP_EOL);
                        exit(1);
                    }
                    http_response_code(503);
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode([
                        'message' => 'Service temporarily unavailable (database connection failed).',
                    ] + (app_debug() ? ['error' => $e->getMessage()] : []));
                    exit;
                }
            }
            return self::$connection;
        }
    }
}

// ---------------------------------------------------------------------------
// App settings
// ---------------------------------------------------------------------------
if (is_readable(__DIR__ . '/app.php')) {
    require_once __DIR__ . '/app.php';        // legacy hand-written config
}

if (!defined('OPENAI_API_KEY')) {
    // Name kept for backward compatibility; the key is for any OpenAI-compatible API (Groq by default).
    define('OPENAI_API_KEY', (string) env('AI_API_KEY', env('OPENAI_API_KEY', '')));
}

date_default_timezone_set((string) env('APP_TIMEZONE', 'Africa/Kigali'));
