<?php
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$_SESSION = [];

// Delete ALL cookies set by this app (auth_*, csrf_*, PHPSESSID, etc.)
if (!empty($_COOKIE)) {
    foreach ($_COOKIE as $name => $value) {
        setcookie($name, '', time() - 42000, '/');
        setcookie($name, '', time() - 42000, '/', '', true, true);
        setcookie($name, '', time() - 42000, '/', '', false, true);
    }
}

session_destroy();

header('Location: /auth/login.php', true, 302);
exit;