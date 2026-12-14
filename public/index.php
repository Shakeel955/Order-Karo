<?php
declare(strict_types=1);

/**
 * Front controller. Apache sends every request that is not a real file here.
 */

define('BASE_PATH', dirname(__DIR__));

// The PHP built-in server can send static requests to the router. Serve public
// files directly and keep app routing from interpreting asset paths as base paths.
$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestPath = is_string($requestPath) ? rawurldecode($requestPath) : '/';
$scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
if ($scriptDir !== '/' && $scriptDir !== '.' && str_starts_with($requestPath, $scriptDir . '/')) {
    $requestPath = substr($requestPath, strlen($scriptDir));
}
$publicFile = realpath(__DIR__ . '/' . ltrim($requestPath, '/'));
$publicRoot = realpath(__DIR__);
if ($publicFile !== false && $publicRoot !== false
    && str_starts_with($publicFile, $publicRoot . DIRECTORY_SEPARATOR)
    && is_file($publicFile)) {
    $mime = function_exists('mime_content_type') ? mime_content_type($publicFile) : false;
    $types = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
    ];
    $extension = strtolower(pathinfo($publicFile, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($types[$extension] ?? ($mime !== false ? $mime : 'application/octet-stream')));
    header('Cache-Control: public, max-age=3600');
    header('Content-Length: ' . filesize($publicFile));
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
        readfile($publicFile);
    }
    exit;
}

require BASE_PATH . '/app/bootstrap.php';

App\Core\App::run();
