<?php
ob_start();

ini_set('display_errors', 1);
error_reporting(E_ALL);
// Request URL se path nikal lein (e.g., /auth/login.php ya /)
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = ltrim($uri, '/');

// Agar root (/) hai toh index.php load karein
if ($uri === '' || $uri === '/') {
    require __DIR__ . '/../index.php';
    exit();
}

// Target file ka poora path
$file = __DIR__ . '/../' . $uri;

// Agar requested .php file mojood hai toh usay run karein
if (file_exists($file) && is_file($file) && pathinfo($file, PATHINFO_EXTENSION) === 'php') {
    require $file;
    exit();
}

// Agar folder hai aur usmein index.php hai
if (is_dir($file) && file_exists($file . '/index.php')) {
    require $file . '/index.php';
    exit();
}

// Warna 404
http_response_code(404);
echo "404 Not Found: " . htmlspecialchars($uri);