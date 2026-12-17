<?php
$host = getenv('DB_HOST') ?: 'localhost';
$port = getenv('DB_PORT') ?: 3306;
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
$name = getenv('DB_NAME') ?: 'whatsapp_clone';

$conn = mysqli_init();

if ($host !== 'localhost' && $host !== '127.0.0.1') {
    mysqli_ssl_set($conn, NULL, NULL, NULL, NULL, NULL);
    $connected = @mysqli_real_connect($conn, $host, $user, $pass, $name, (int)$port, NULL, MYSQLI_CLIENT_SSL);
} else {
    $connected = @mysqli_real_connect($conn, $host, $user, $pass, $name, (int)$port);
}

if (!$connected) {
    die("Database connection failed: " . mysqli_connect_error());
}
?>