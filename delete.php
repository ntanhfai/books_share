<?php
/**
 * File Deletion API
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

// Security: Only logged in users can delete
if (!isLoggedIn()) {
    jsonResponse(['success' => false, 'error' => 'Vui lòng đăng nhập'], 401);
}

$currentUser = getCurrentUser();
$isAdminUser = isAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'error' => 'Method not allowed'], 405);
}

$filename = $_POST['file'] ?? '';
$folder = $_POST['folder'] ?? 'data';
$targetUserId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : (int)$currentUser['id'];

if (empty($filename)) {
    jsonResponse(['success' => false, 'error' => 'Thiếu tên file'], 400);
}

// Security Check: 
// 1. If personal folder, must be owner or admin
if ($folder === 'personal') {
    if (!$isAdminUser && $targetUserId !== (int)$currentUser['id']) {
        jsonResponse(['success' => false, 'error' => 'Bạn không có quyền xóa file của người khác'], 403);
    }
    $targetDir = USERS_DIR . '/' . $targetUserId;
} elseif ($folder === 'data' || $folder === 'useronly') {
    // Only admin can delete from public/restricted folders for now
    if (!$isAdminUser) {
        jsonResponse(['success' => false, 'error' => 'Chỉ quản trị viên mới có quyền xóa file ở thư mục chung'], 403);
    }
    $targetDir = ($folder === 'useronly') ? USERONLY_DIR : DATA_DIR;
} else {
    jsonResponse(['success' => false, 'error' => 'Thư mục không hợp lệ'], 400);
}

// Path validation
$filepath = realpath($targetDir . DIRECTORY_SEPARATOR . $filename);
$baseTarget = realpath($targetDir);

if (!$filepath || !$baseTarget || strpos($filepath, $baseTarget) !== 0) {
    jsonResponse(['success' => false, 'error' => 'Yêu cầu không hợp lệ'], 400);
}

if (!is_file($filepath)) {
    jsonResponse(['success' => false, 'error' => 'File không tồn tại'], 404);
}

// Extension check
$ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
if (!in_array($ext, SUPPORTED_EXTENSIONS)) {
    jsonResponse(['success' => false, 'error' => 'Định dạng file không được hỗ trợ để xóa'], 400);
}

// Execute deletion
if (unlink($filepath)) {
    jsonResponse(['success' => true, 'message' => 'Đã xóa file thành công']);
} else {
    jsonResponse(['success' => false, 'error' => 'Không thể xóa file. Lỗi hệ thống.'], 500);
}
