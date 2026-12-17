
<?php

date_default_timezone_set('UTC');

// Database configuration
$host = 'localhost';
$dbname = 'whatsapp_clone';
$username = 'root';
$password = 'Alvi@123';

try {
    $conn = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    $conn->exec("SET time_zone = '+00:00'");

} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('Database connection failed. Please check config/database.php');
}

// Session configuration
if (session_status() === PHP_SESSION_NONE) {

    $isSecure = (
        !empty($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== 'off'
    );

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

// Escape HTML output
function e($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Redirect helper
function redirect($url)
{
    header("Location: $url");
    exit;
}

// Generate CSRF token
function csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Validate CSRF token
function verify_csrf()
{
    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }

    return true;
}

// Require logged-in user
function require_login()
{
    if (empty($_SESSION['user_id'])) {
        redirect('login.php');
    }
}
