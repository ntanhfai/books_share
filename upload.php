<?php
/**
 * File Upload API
 */

require_once __DIR__ . '/database.php';

// Clean output buffer
while (ob_get_level()) {
    ob_end_clean();
}

header('Content-Type: application/json; charset=UTF-8');

if (!isLoggedIn()) {
    jsonResponse(['success' => false, 'error' => 'Vui lòng đăng nhập'], 401);
}

$currentUser = getCurrentUser();
$isAdmin = isAdmin();
$folder = $_POST['folder'] ?? 'data';
$userId = (int)$currentUser['id'];

// Determine target directory and check permissions
$targetDir = '';
if ($folder === 'personal') {
    $targetDir = USERS_DIR . '/' . $userId;
} elseif ($folder === 'useronly') {
    if (!$isAdmin && !PermissionModel::hasAccess($userId, 'useronly/*')) {
        jsonResponse(['success' => false, 'error' => 'Không có quyền upload vào thư mục này'], 403);
    }
    $targetDir = USERONLY_DIR;
} else {
    // Default to data
    if (!$isAdmin && !PermissionModel::hasAccess($userId, 'data/*')) {
        // By default, allow upload to data if user is logged in? 
        // User request says "đứng ở vị trí nào thì sẽ được upload vào vị trí đó".
        // Let's allow if admin or if we want to enable public uploads for logged-in users?
        // Let's stick to restricting data/ to admins for safety, unless user explicitly noted.
        if (!$isAdmin) {
             jsonResponse(['success' => false, 'error' => 'Chỉ Admin mới có thể upload vào Sách công khai'], 403);
        }
    }
    $targetDir = DATA_DIR;
}

if (!is_dir($targetDir)) {
    mkdir($targetDir, 0777, true);
}

if (!isset($_FILES['file'])) {
    jsonResponse(['success' => false, 'error' => 'Không tìm thấy file'], 400);
}

$file = $_FILES['file'];
$filename = basename($file['name']);
$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

if (!in_array($ext, SUPPORTED_EXTENSIONS)) {
    jsonResponse(['success' => false, 'error' => 'Định dạng file không được hỗ trợ'], 400);
}

$targetPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

if (move_uploaded_file($file['tmp_name'], $targetPath)) {
    jsonResponse(['success' => true]);
} else {
    jsonResponse(['success' => false, 'error' => 'Lỗi khi lưu file'], 500);
}
