<?php
/**
 * Configuration file for Book Browser
 */

// Error reporting (set to 0 in production)
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Output buffering to prevent headers already sent
ob_start();

// Session - only start if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Paths
define('BASE_DIR', __DIR__);
define('DATA_DIR', BASE_DIR . '/data');
define('USERONLY_DIR', BASE_DIR . '/useronly');
define('DB_PATH', BASE_DIR . '/books.db');
define('USERS_DIR', BASE_DIR . '/users');

// Ensure directories exist
if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0777, true);
if (!is_dir(USERONLY_DIR)) mkdir(USERONLY_DIR, 0777, true);
if (!is_dir(USERS_DIR)) mkdir(USERS_DIR, 0777, true);

// Supported file extensions
define('SUPPORTED_EXTENSIONS', ['pdf', 'md', 'txt', 'markdown']);

// Admin credentials
define('ADMIN_USERNAME', 'admin');
define('ADMIN_PASSWORD', 'Tact');

// Helper function to check if user is admin
function isAdmin(): bool {
    return isset($_SESSION['user']) && $_SESSION['user']['is_admin'] === 1;
}

// Helper function to check if user is logged in
function isLoggedIn(): bool {
    return isset($_SESSION['user']);
}

// Helper function to get current user
function getCurrentUser(): ?array {
    return $_SESSION['user'] ?? null;
}

// Helper function to get device ID from cookie/header
function getDeviceId(): string {
    // Check header first (sent via JavaScript)
    $headers = getallheaders();
    if (isset($headers['X-Device-Id'])) {
        return $headers['X-Device-Id'];
    }
    
    // Check cookie
    if (isset($_COOKIE['device_id'])) {
        return $_COOKIE['device_id'];
    }
    
    // Generate new one
    $deviceId = 'DEV_' . bin2hex(random_bytes(8));
    if (!headers_sent()) {
        setcookie('device_id', $deviceId, time() + (365 * 24 * 60 * 60), '/');
    }
    return $deviceId;
}

// HTML escape helper
function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

// JSON response helper
function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
