<?php
$host = $_ENV['DB_HOST'] ?? $_SERVER['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
$port = $_ENV['DB_PORT'] ?? $_SERVER['DB_PORT'] ?? getenv('DB_PORT') ?: 3306;
$user = $_ENV['DB_USER'] ?? $_SERVER['DB_USER'] ?? getenv('DB_USER') ?: 'root';
$pass = $_ENV['DB_PASS'] ?? $_SERVER['DB_PASS'] ?? getenv('DB_PASS') ?: '';
$name = $_ENV['DB_NAME'] ?? $_SERVER['DB_NAME'] ?? getenv('DB_NAME') ?: 'whatsapp_clone';

try {
    $dsn = "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    // TiDB Cloud SSL ke liye
    if ($host !== 'localhost' && $host !== '127.0.0.1') {
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
        $options[PDO::MYSQL_ATTR_SSL_CA] = '';
    }

    $conn = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    die("Database connection failed (Host: $host): " . $e->getMessage());
}

// Helper: Safe Redirect (relative path ko absolute bana deta hai)
if (!function_exists('redirect')) {
    function redirect($url) {
        if (!preg_match('/^https?:\/\//i', $url) && strpos($url, '/') !== 0) {
            $url = '/' . ltrim($url, '/');
        }
        header("Location: $url");
        exit();
    }
}

// Helper: HTML Escape (XSS protection)
if (!function_exists('e')) {
    function e($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

// Helper: Generate CSRF Token (Vercel Serverless Safe - Cookie based)
if (!function_exists('csrf_token')) {
    function csrf_token() {
        if (empty($_COOKIE['csrf_token'])) {
            $token = bin2hex(random_bytes(32));
            setcookie('csrf_token', $token, [
                'expires' => time() + 3600,
                'path' => '/',
                'secure' => isset($_SERVER['HTTPS']),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE['csrf_token'] = $token;
        }
        return $_COOKIE['csrf_token'];
    }
}

// Helper: Verify CSRF Token
if (!function_exists('verify_csrf')) {
    function verify_csrf() {
        $postToken = $_POST['csrf_token'] ?? '';
        $cookieToken = $_COOKIE['csrf_token'] ?? '';

        if (empty($postToken) || empty($cookieToken) || !hash_equals($cookieToken, $postToken)) {
            die('Invalid CSRF token. Please refresh the page and try again.');
        }
    }
}
// Helper: Login user (Vercel Serverless Safe - Cookie + Session)
if (!function_exists('set_auth_user')) {
    function set_auth_user($user_id, $phone) {
        $_SESSION['user_id'] = (int) $user_id;
        $_SESSION['phone'] = $phone;

        $payload = base64_encode(json_encode([
            'user_id' => (int) $user_id,
            'phone' => $phone,
            'exp' => time() + (86400 * 7) // 7 days
        ]));
        $secret = $_ENV['APP_SECRET'] ?? 'wa_clone_secret_key_change_me';
        $sig = hash_hmac('sha256', $payload, $secret);
        $token = $payload . '.' . $sig;

        setcookie('auth_token', $token, [
            'expires' => time() + (86400 * 7),
            'path' => '/',
            'secure' => isset($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

// Helper: Restore login from Cookie into $_SESSION
if (!function_exists('restore_auth_session')) {
    function restore_auth_session() {
        if (empty($_SESSION['user_id']) && !empty($_COOKIE['auth_token'])) {
            $parts = explode('.', $_COOKIE['auth_token']);
            if (count($parts) === 2) {
                [$payload, $sig] = $parts;
                $secret = $_ENV['APP_SECRET'] ?? 'wa_clone_secret_key_change_me';
                if (hash_equals(hash_hmac('sha256', $payload, $secret), $sig)) {
                    $data = json_decode(base64_decode($payload), true);
                    if ($data && !empty($data['user_id']) && ($data['exp'] ?? 0) > time()) {
                        $_SESSION['user_id'] = (int) $data['user_id'];
                        $_SESSION['phone'] = $data['phone'] ?? '';
                    }
                }
            }
        }
    }
}

// Har request par login restore karne ki koshish karein
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
restore_auth_session();