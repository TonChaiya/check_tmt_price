<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path, ['/assets/app.css', '/assets/app.js', '/assets/scope.js'], true)) {
    return false;
}
if ($path !== '/' && $path !== '/index.php') {
    http_response_code(404);
    return true;
}
require dirname(__DIR__) . '/index.php';
