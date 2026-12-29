<?php

require_once __DIR__ . '/config/bootstrap.php';

// When running under PHP's built-in server (php -S ... index.php), let it
// serve real files such as uploaded QR codes / labels directly.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $file = realpath(__DIR__ . $path);
    if ($file && is_file($file) && strpos($file, realpath(__DIR__ . '/uploads')) === 0) {
        return false;
    }
}

// ---------------------------------------------------------------------------
// CORS and headers
// ---------------------------------------------------------------------------
$allowedOrigins = array_filter(array_map('trim', explode(',', (string) env('CORS_ORIGINS', 'https://fems.codebrige.rw'))));
if (env('APP_ENV', 'production') === 'local') {
    $allowedOrigins[] = 'http://localhost:4200';
    $allowedOrigins[] = 'http://127.0.0.1:4200';
}
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
}
header('Access-Control-Allow-Credentials: true');
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Methods: OPTIONS,GET,POST,PUT,DELETE');
header('Access-Control-Max-Age: 3600');
header('Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ---------------------------------------------------------------------------
// Errors: never leak stack traces / SQL to clients in production.
// ---------------------------------------------------------------------------
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e) {
    error_log('[FEMS] Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
    }
    $body = ['message' => 'An unexpected server error occurred.'];
    if (app_debug()) {
        $body['error'] = $e->getMessage();
        $body['where'] = basename($e->getFile()) . ':' . $e->getLine();
    }
    echo json_encode($body);
});

// ---------------------------------------------------------------------------
// Session
// ---------------------------------------------------------------------------
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.use_strict_mode', '1');
session_start();

// ---------------------------------------------------------------------------
// Autoloader
// ---------------------------------------------------------------------------
spl_autoload_register(function ($class_name) {
    $directories = [
        __DIR__ . '/Core/',
        __DIR__ . '/models/',
        __DIR__ . '/controllers/',
        __DIR__ . '/middleware/',
    ];

    foreach ($directories as $directory) {
        $file = $directory . $class_name . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

require_once __DIR__ . '/routes/api.php';
