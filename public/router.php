<?php

/**
 * Router for PHP built-in server: route /api/* to index.php, serve other files as static.
 * Run: php -S localhost:8000 -t public public/router.php
 * (from repo root, run: php -S localhost:8000 -t public public/router.php)
 */

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
if ($path === false) {
    $path = '/';
}
$path = '/' . trim($path, '/');

if (str_starts_with($path, '/api/')) {
    require __DIR__ . '/index.php';
    return true;
}

// Root path: serve index.html (built-in server does not map / to index.html when router returns false)
if ($path === '/' || $path === '') {
    $file = __DIR__ . '/index.html';
    if (is_file($file) && is_readable($file)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($file);
        return true;
    }
}

// Other static files
$file = __DIR__ . $path;
if (is_file($file) && is_readable($file)) {
    return false; // let built-in server serve the file
}

// SPA fallback
if (is_file(__DIR__ . '/index.html')) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    return true;
}

http_response_code(404);
echo '404 Not Found';
return true;
