<?php
// Test API content response
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/database.php';

// Simulate API call
$_GET['api'] = 'content';
$_GET['file'] = 'báo cáo 01.md';

// Clean buffer
while (ob_get_level()) {
    ob_end_clean();
}

header('Content-Type: application/json; charset=UTF-8');

function getValidFilePath(string $filename): ?array {
    global $isAdminUser, $isLoggedInUser, $currentUser;
    
    $filename = basename($filename);
    
    if (empty($filename)) {
        return null;
    }
    
    // Try DATA_DIR first
    $filepath = DATA_DIR . DIRECTORY_SEPARATOR . $filename;
    $realPath = realpath($filepath);
    $realDataDir = realpath(DATA_DIR);
    
    if ($realPath !== false && $realDataDir !== false && strpos($realPath, $realDataDir) === 0 && is_file($realPath)) {
        $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
        if (in_array($ext, SUPPORTED_EXTENSIONS)) {
            return ['path' => $realPath, 'folder' => 'data'];
        }
    }
    
    return null;
}

$filename = $_GET['file'] ?? '';
$fileResult = getValidFilePath($filename);

if ($fileResult === null) {
    echo json_encode(['error' => 'File not found']);
    exit;
}

$filepath = $fileResult['path'];
$content = file_get_contents($filepath);

echo json_encode([
    'content' => $content,
    'filename' => basename($filepath),
    'size' => filesize($filepath),
    'modified' => filemtime($filepath)
], JSON_UNESCAPED_UNICODE);
