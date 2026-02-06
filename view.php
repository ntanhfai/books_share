<?php
/**
 * Book Viewer - View individual book files
 * 
 * Supports PDF (via PDF.js) and Markdown (via Marked.js) rendering.
 * Features: Table of contents, zoom, fullscreen, download control, search, comments.
 * 
 * @author Senior Developer
 * @version 3.0.0
 */

declare(strict_types=1);

// Load config and database
require_once __DIR__ . '/database.php';

$currentUser = getCurrentUser();
$deviceId = getDeviceId();
$isAdminUser = isAdmin();
$isLoggedInUser = isLoggedIn();

/**
 * Send JSON error response
 */
function jsonError(string $message, int $code = 400): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

/**
 * Validate and get file path (supports both data/ and useronly/)
 * Returns [filepath, folder] or null
 */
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
    
    // Try USERONLY_DIR
    $filepath = USERONLY_DIR . DIRECTORY_SEPARATOR . $filename;
    $realPath = realpath($filepath);
    $realUserOnlyDir = realpath(USERONLY_DIR);
    
    if ($realPath !== false && $realUserOnlyDir !== false && strpos($realPath, $realUserOnlyDir) === 0 && is_file($realPath)) {
        $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
        if (in_array($ext, SUPPORTED_EXTENSIONS)) {
            // Check permission for useronly
            if ($isAdminUser) {
                return ['path' => $realPath, 'folder' => 'useronly'];
            }
            if ($isLoggedInUser && PermissionModel::hasAccess((int)$currentUser['id'], 'useronly/*')) {
                return ['path' => $realPath, 'folder' => 'useronly'];
            }
            // No permission
            return null;
        }
    }
    
    // Try USERS_DIR (Personal storage)
    $targetUserId = isset($_GET['user_id']) && $isAdminUser ? (int)$_GET['user_id'] : (int)($currentUser['id'] ?? 0);
    if ($targetUserId > 0) {
        $userDir = USERS_DIR . DIRECTORY_SEPARATOR . $targetUserId;
        $filepath = $userDir . DIRECTORY_SEPARATOR . $filename;
        $realPath = realpath($filepath);
        $realUserDir = realpath($userDir);
        
        if ($realPath !== false && $realUserDir !== false && strpos($realPath, $realUserDir) === 0 && is_file($realPath)) {
            return ['path' => $realPath, 'folder' => 'personal'];
        }
    }

    // If admin is looking for a file not in their own personal folder, they might be looking in someone else's
    if ($isAdminUser) {
        // Since we don't know which user folder it belongs to without a user_id, 
        // we can either scan all user folders (expensive) or just rely on user_id param.
        // For now, let's assume admin uses the URL correctly.
    }
    
    return null;
}

// Handle API request for file content
if (isset($_GET['api']) && $_GET['api'] === 'content') {
    // Clean output buffer before JSON response
    while (ob_get_level()) {
        ob_end_clean();
    }
    
    header('Content-Type: application/json; charset=UTF-8');
    
    $filename = $_GET['file'] ?? '';
    $fileResult = getValidFilePath($filename);
    
    if ($fileResult === null) {
        jsonError('File không tồn tại hoặc không được hỗ trợ', 404);
    }
    
    $filepath = $fileResult['path'];
    $content = file_get_contents($filepath);
    if ($content === false) {
        jsonError('Không thể đọc file', 500);
    }
    
    echo json_encode([
        'content' => $content,
        'filename' => basename($filepath),
        'size' => filesize($filepath),
        'modified' => filemtime($filepath)
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Handle PDF file request - check download permission
if (isset($_GET['api']) && $_GET['api'] === 'pdf') {
    $filename = $_GET['file'] ?? '';
    $fileResult = getValidFilePath($filename);
    
    // Check if download is blocked via nodownload parameter
    $noDownload = isset($_GET['nodownload']) && $_GET['nodownload'] === '1';
    
    if ($fileResult === null) {
        http_response_code(404);
        exit('File not found');
    }
    
    $filepath = $fileResult['path'];
    $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if ($ext !== 'pdf') {
        http_response_code(400);
        exit('Not a PDF file');
    }
    
    // Clean output buffer before binary output
    while (ob_get_level()) {
        ob_end_clean();
    }
    
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($filepath));
    header('Content-Disposition: inline; filename="' . basename($filepath) . '"');
    header('Cache-Control: public, max-age=86400');
    
    readfile($filepath);
    exit;
}

// Get file info for page render
$filename = $_GET['file'] ?? '';
$fileResult = getValidFilePath($filename);

if ($fileResult === null) {
    header('Location: index.php');
    exit;
}

$filepath = $fileResult['path'];
$fileFolder = $fileResult['folder'];

$fileInfo = [
    'name' => pathinfo($filepath, PATHINFO_FILENAME),
    'basename' => basename($filepath),
    'extension' => strtolower(pathinfo($filepath, PATHINFO_EXTENSION)),
    'size' => filesize($filepath),
    'modified' => filemtime($filepath)
];

$isPdf = $fileInfo['extension'] === 'pdf';
$isMarkdown = in_array($fileInfo['extension'], ['md', 'markdown']);

// Share mode options
$isShareMode = isset($_GET['share']) && $_GET['share'] === '1';
$allowDownload = !isset($_GET['nodownload']) || $_GET['nodownload'] !== '1';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($fileInfo['name']) ?> | Thư Viện Sách</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <?php if ($isMarkdown): ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/github-dark.min.css">
    <?php endif; ?>
    <style>
        :root {
            --header-height: 56px;
            --toc-width: 280px;
        }
        
        /* Optimized Layout */
        body {
            overflow: hidden;
        }
        
        .viewer-header {
            height: var(--header-height);
            padding: 0 1rem;
        }
        
        .content-wrapper {
            display: flex;
            height: calc(100vh - var(--header-height));
            overflow: hidden;
        }
        
        .main-content {
            flex: 1;
            overflow-y: auto;
            overflow-x: hidden;
        }
        
        /* TOC Sidebar - Always visible on desktop */
        .toc-sidebar {
            width: var(--toc-width);
            height: 100%;
            background: var(--bg-card);
            backdrop-filter: blur(10px);
            border-right: 1px solid var(--border-color);
            overflow-y: auto;
            flex-shrink: 0;
            position: relative;
            transform: none;
            top: 0;
        }
        
        .toc-sidebar.collapsed {
            width: 0;
            padding: 0;
            border: none;
            overflow: hidden;
        }
        
        /* Search Panel - Now part of flex layout, not overlapping */
        .search-panel {
            width: 0;
            height: 100%;
            background: var(--bg-card);
            backdrop-filter: blur(20px);
            border-left: 1px solid var(--border-color);
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
            overflow: hidden;
            transition: width 0.3s ease;
        }
        
        .search-panel.open {
            width: 350px;
        }
        
        .search-panel-header {
            padding: 1rem;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            gap: 0.5rem;
        }
        
        .search-panel-header input {
            flex: 1;
            padding: 0.75rem 1rem;
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            color: var(--text-primary);
            font-size: 1rem;
        }
        
        .search-panel-header input:focus {
            outline: none;
            border-color: var(--primary);
        }
        
        .search-close-btn {
            padding: 0.75rem;
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            color: var(--text-primary);
            cursor: pointer;
        }
        
        .search-results {
            flex: 1;
            overflow-y: auto;
            padding: 1rem;
        }
        
        .search-result-item {
            padding: 0.75rem;
            margin-bottom: 0.5rem;
            background: var(--bg-secondary);
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.2s;
        }
        
        .search-result-item:hover {
            background: var(--primary);
        }
        
        .search-result-item .context {
            font-size: 0.875rem;
            color: var(--text-secondary);
            margin-top: 0.25rem;
        }
        
        .search-result-item mark {
            background: rgba(234, 179, 8, 0.4);
            color: inherit;
            padding: 0 2px;
            border-radius: 2px;
        }
        
        .search-count {
            padding: 0.5rem 1rem;
            font-size: 0.875rem;
            color: var(--text-muted);
            border-bottom: 1px solid var(--border-color);
        }
        
        /* Share Options Modal */
        .share-modal {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.7);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s;
        }
        
        .share-modal.open {
            opacity: 1;
            visibility: visible;
        }
        
        .share-modal-content {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            padding: 1.5rem;
            width: 400px;
            max-width: 90%;
        }
        
        .share-modal h3 {
            margin-bottom: 1rem;
            font-size: 1.25rem;
        }
        
        .share-option {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.75rem 0;
            border-bottom: 1px solid var(--border-color);
        }
        
        .share-option:last-child {
            border-bottom: none;
        }
        
        .share-option label {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .toggle-switch {
            position: relative;
            width: 48px;
            height: 26px;
        }
        
        .toggle-switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }
        
        .toggle-slider {
            position: absolute;
            cursor: pointer;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: var(--bg-tertiary);
            border-radius: 26px;
            transition: 0.3s;
        }
        
        .toggle-slider:before {
            position: absolute;
            content: "";
            height: 20px;
            width: 20px;
            left: 3px;
            bottom: 3px;
            background: white;
            border-radius: 50%;
            transition: 0.3s;
        }
        
        .toggle-switch input:checked + .toggle-slider {
            background: var(--primary);
        }
        
        .toggle-switch input:checked + .toggle-slider:before {
            transform: translateX(22px);
        }
        
        /* Make the whole toggle clickable */
        .toggle-switch {
            display: inline-block;
        }
        
        .toggle-switch input {
            position: absolute;
            opacity: 0;
            width: 0;
            height: 0;
        }
        
        .share-link-box {
            margin-top: 1rem;
            padding: 0.75rem;
            background: var(--bg-tertiary);
            border-radius: 8px;
            font-family: monospace;
            font-size: 0.875rem;
            word-break: break-all;
            color: var(--text-secondary);
        }
        
        .share-modal-actions {
            display: flex;
            gap: 0.75rem;
            margin-top: 1.5rem;
        }
        
        .share-modal-actions button {
            flex: 1;
            padding: 0.75rem 1rem;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-weight: 500;
            transition: all 0.2s;
        }
        
        .btn-primary {
            background: var(--primary);
            color: white;
        }
        
        .btn-primary:hover {
            background: var(--primary-dark);
        }
        
        .btn-secondary {
            background: var(--bg-tertiary);
            color: var(--text-primary);
            border: 1px solid var(--border-color);
        }
        
        /* PDF specific - Render all pages */
        #pdf-canvas-container {
            padding: 1rem;
        }
        
        #pdf-canvas-container canvas {
            display: block;
            margin: 0 auto 1rem;
            box-shadow: var(--shadow-lg);
        }
        
        /* Highlight search results */
        .search-highlight {
            background: rgba(234, 179, 8, 0.4);
            padding: 0 2px;
            border-radius: 2px;
            scroll-margin-top: 100px;
        }
        
        .search-highlight.active {
            background: rgba(234, 179, 8, 0.8);
            outline: 2px solid #eab308;
        }
        
        /* Share mode styles */
        .share-mode .back-btn {
            display: none;
        }
        
        .share-copied {
            background: #22c55e !important;
            border-color: #22c55e !important;
        }
        
        /* TOC improvements */
        .toc-header {
            padding: 1rem;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        
        .toc-title {
            margin: 0;
            font-size: 0.875rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: var(--text-muted);
        }
        
        .toc-collapse-btn {
            background: none;
            border: none;
            color: var(--text-muted);
            cursor: pointer;
            padding: 0.25rem;
            font-size: 1.25rem;
        }
        
        .toc-content {
            padding: 0.5rem;
        }
        
        .toc-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }
        
        .toc-list li {
            margin: 0;
        }
        
        .toc-list a {
            display: block;
            padding: 0.5rem 0.75rem;
            color: var(--text-secondary);
            border-radius: 6px;
            font-size: 0.9rem;
            transition: all 0.15s;
            border-left: 2px solid transparent;
        }
        
        .toc-list a:hover {
            background: var(--bg-glass);
            color: var(--text-primary);
        }
        
        .toc-list a.active {
            background: rgba(99, 102, 241, 0.15);
            color: var(--primary-light);
            border-left-color: var(--primary);
        }
        
        .toc-list .toc-h2 {
            padding-left: 1.5rem;
            font-size: 0.85rem;
        }
        
        .toc-list .toc-h3 {
            padding-left: 2.25rem;
            font-size: 0.8rem;
        }
        
        /* Viewer content optimization */
        .viewer-content {
            max-width: 850px;
            margin: 0 auto;
            padding: 2rem;
        }
        
        /* Mobile responsive */
        @media (max-width: 1024px) {
            .toc-sidebar {
                position: fixed;
                left: 0;
                top: var(--header-height);
                height: calc(100vh - var(--header-height));
                z-index: 100;
                transform: translateX(-100%);
                transition: transform 0.3s ease;
            }
            
            .toc-sidebar.open {
                transform: translateX(0);
            }
            
            .toc-sidebar.collapsed {
                transform: translateX(-100%);
            }
            
            /* Search panel fixed on mobile */
            .search-panel {
                position: fixed;
                top: var(--header-height);
                right: 0;
                height: calc(100vh - var(--header-height));
                z-index: 150;
                width: 0;
            }
            
            .search-panel.open {
                width: 100%;
            }
        }
        
        @media (max-width: 768px) {
            .viewer-content {
                padding: 1rem;
            }
            
            .pdf-controls {
                flex-wrap: wrap;
                gap: 0.5rem;
            }
            
            .viewer-title {
                display: none;
            }
        }
        
        /* User Info Styles */
        .user-info {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0 0.5rem;
            border-right: 1px solid var(--border-color);
            margin-right: 0.5rem;
        }
        
        .user-badge {
            font-size: 0.85rem;
            padding: 0.25rem 0.5rem;
            background: var(--bg-secondary);
            border-radius: 4px;
            color: var(--text-secondary);
        }
        
        .user-badge.admin {
            background: linear-gradient(135deg, #f59e0b, #d97706);
            color: white;
        }
        
        .device-id {
            font-family: monospace;
            font-size: 0.75rem;
            color: var(--text-muted);
            background: var(--bg-tertiary);
            padding: 0.25rem 0.5rem;
            border-radius: 4px;
        }
        
        .action-btn.small {
            padding: 0.25rem 0.5rem;
            font-size: 0.9rem;
        }
        
        /* Auth Modal */
        .auth-modal {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.7);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            backdrop-filter: blur(4px);
        }
        
        .auth-modal.open {
            display: flex;
        }
        
        .auth-modal-content {
            background: var(--bg-card);
            border-radius: 12px;
            padding: 2rem;
            width: 90%;
            max-width: 380px;
            border: 1px solid var(--border-color);
        }
        
        .auth-modal h3 {
            margin-bottom: 1.5rem;
            text-align: center;
        }
        
        .auth-tabs {
            display: flex;
            margin-bottom: 1.5rem;
            border-radius: 8px;
            background: var(--bg-secondary);
            padding: 4px;
        }
        
        .auth-tab {
            flex: 1;
            padding: 0.5rem;
            border: none;
            background: transparent;
            color: var(--text-secondary);
            cursor: pointer;
            border-radius: 6px;
            transition: all 0.2s;
        }
        
        .auth-tab.active {
            background: var(--primary);
            color: white;
        }
        
        .auth-form {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        
        .auth-form input {
            padding: 0.75rem 1rem;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            background: var(--bg-secondary);
            color: var(--text-primary);
            font-size: 1rem;
        }
        
        .auth-form input:focus {
            outline: none;
            border-color: var(--primary);
        }
        
        .auth-form button[type="submit"] {
            padding: 0.75rem;
            border: none;
            border-radius: 8px;
            background: var(--primary);
            color: white;
            font-weight: 600;
            cursor: pointer;
            transition: opacity 0.2s;
        }
        
        .auth-form button[type="submit"]:hover {
            opacity: 0.9;
        }
        
        .auth-error {
            color: #ef4444;
            font-size: 0.875rem;
            text-align: center;
            display: none;
        }
        
        .auth-error.show {
            display: block;
        }
        
        /* Comment Popup */
        .comment-popup {
            position: absolute;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 1rem;
            width: 300px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.3);
            z-index: 100;
            display: none;
        }
        
        .comment-popup.open {
            display: block;
        }
        
        .comment-popup-selected {
            font-size: 0.85rem;
            color: var(--text-muted);
            margin-bottom: 0.5rem;
            padding: 0.5rem;
            background: var(--bg-secondary);
            border-radius: 4px;
            max-height: 60px;
            overflow: hidden;
            border-left: 3px solid var(--primary);
        }
        
        .comment-popup textarea {
            width: 100%;
            min-height: 80px;
            padding: 0.75rem;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            background: var(--bg-secondary);
            color: var(--text-primary);
            resize: vertical;
            font-family: inherit;
        }
        
        .comment-popup-actions {
            display: flex;
            gap: 0.5rem;
            margin-top: 0.5rem;
            justify-content: flex-end;
        }
        
        /* Comment Highlights */
        .comment-highlight {
            background: linear-gradient(to bottom, rgba(59, 130, 246, 0.15), rgba(59, 130, 246, 0.25));
            border-bottom: 2px solid var(--primary);
            cursor: pointer;
            position: relative;
        }
        
        .comment-highlight:hover {
            background: rgba(59, 130, 246, 0.35);
        }
        
        /* Comment Tooltip */
        .comment-tooltip {
            position: absolute;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 0.75rem;
            max-width: 280px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
            z-index: 50;
            font-size: 0.9rem;
        }
        
        .comment-tooltip-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.5rem;
            padding-bottom: 0.5rem;
            border-bottom: 1px solid var(--border-color);
        }
        
        .comment-tooltip-author {
            font-weight: 600;
            color: var(--primary);
        }
        
        .comment-tooltip-actions {
            display: flex;
            gap: 0.5rem;
        }
        
        .comment-tooltip-actions button {
            padding: 0.25rem 0.5rem;
            font-size: 0.75rem;
            border: none;
            border-radius: 4px;
            cursor: pointer;
        }
        
        .comment-tooltip-actions .edit-btn {
            background: var(--bg-secondary);
            color: var(--text-primary);
        }
        
        .comment-tooltip-actions .delete-btn {
            background: #ef4444;
            color: white;
        }
    </style>
</head>
<body class="<?= $isShareMode ? 'share-mode' : '' ?>">
    <header class="viewer-header">
        <?php if (!$isShareMode): ?>
        <?php 
            $backUrl = 'index.php?folder=' . ($fileResult['folder'] ?? 'data');
            if (isset($_GET['user_id'])) {
                $backUrl .= '&user_id=' . (int)$_GET['user_id'];
            }
        ?>
        <a href="<?= $backUrl ?>" class="back-btn">
            <span>←</span>
            <span>Quay lại</span>
        </a>
        <?php endif; ?>
        
        <h1 class="viewer-title"><?= e($fileInfo['name']) ?></h1>
        
        <div class="viewer-actions">
            <!-- User Info & Device ID -->
            <div class="user-info" id="userInfo">
                <?php if ($isLoggedInUser): ?>
                <span class="user-badge <?= $isAdminUser ? 'admin' : '' ?>">
                    <?= $isAdminUser ? '👑' : '👤' ?> <?= e($currentUser['username']) ?>
                </span>
                <button class="action-btn small" id="logoutBtn" title="Đăng xuất">↪</button>
                <?php else: ?>
                <span class="device-id" title="Device ID"><?= e(substr($deviceId, 0, 10)) ?>…</span>
                <button class="action-btn small" id="loginBtn" title="Đăng nhập">🔐</button>
                <?php endif; ?>
            </div>
            
            <!-- TOC Toggle -->
            <button class="action-btn" id="tocToggle" title="Mục lục">
                <span>☰</span>
            </button>
            
            <!-- Search Button -->
            <button class="action-btn" id="searchBtn" title="Tìm kiếm (Ctrl+F)">
                <span>🔍</span>
            </button>
            
            <?php if ($isPdf): ?>
            <button class="action-btn" id="zoomOut" title="Thu nhỏ">
                <span>−</span>
            </button>
            <button class="action-btn" id="zoomIn" title="Phóng to">
                <span>+</span>
            </button>
            <?php endif; ?>
            
            <!-- Share Button - Admin only -->
            <?php if ($isAdminUser): ?>
            <button class="action-btn" id="shareBtn" title="Chia sẻ">
                <span>🔗</span>
            </button>
            <?php endif; ?>
            
            <?php if ($allowDownload): ?>
            <a href="view.php?api=<?= $isPdf ? 'pdf' : 'content' ?>&file=<?= urlencode($fileInfo['basename']) ?>" 
               class="action-btn" 
               download="<?= e($fileInfo['basename']) ?>"
               title="Tải xuống">
                <span>⬇</span>
            </a>
            <?php endif; ?>
            
            <button class="action-btn" id="fullscreenBtn" title="Toàn màn hình">
                <span>⛶</span>
            </button>
        </div>
    </header>
    
    <!-- Share Modal -->
    <div class="share-modal" id="shareModal">
        <div class="share-modal-content">
            <h3>🔗 Chia sẻ tài liệu</h3>
            
            <div class="share-option">
                <span style="display: flex; align-items: center; gap: 0.5rem;">
                    <span>📥</span>
                    <span>Cho phép tải xuống</span>
                </span>
                <label class="toggle-switch">
                    <input type="checkbox" id="allowDownloadToggle" checked>
                    <span class="toggle-slider"></span>
                </label>
            </div>
            
            <div class="share-link-box" id="shareLinkPreview">
                Loading...
            </div>
            
            <div class="share-modal-actions">
                <button class="btn-secondary" id="shareModalClose">Đóng</button>
                <button class="btn-primary" id="copyShareLink">📋 Sao chép link</button>
            </div>
        </div>
    </div>
    
    <!-- Auth Modal -->
    <div class="auth-modal" id="authModal">
        <div class="auth-modal-content">
            <h3>🔐 Đăng nhập / Đăng ký</h3>
            
            <div class="auth-tabs">
                <button class="auth-tab active" data-tab="login">Đăng nhập</button>
                <button class="auth-tab" data-tab="register">Đăng ký</button>
            </div>
            
            <form class="auth-form" id="authForm">
                <input type="text" name="username" placeholder="Tên đăng nhập" required>
                <input type="password" name="password" placeholder="Mật khẩu" required>
                <div class="auth-error" id="authError"></div>
                <button type="submit" id="authSubmit">Đăng nhập</button>
            </form>
            
            <button class="btn-secondary" style="width: 100%; margin-top: 1rem;" id="authModalClose">Đóng</button>
        </div>
    </div>
    
    <!-- Comment Popup -->
    <div class="comment-popup" id="commentPopup">
        <div class="comment-popup-selected" id="commentSelectedText"></div>
        <textarea id="commentInput" placeholder="Nhập ghi chú của bạn..."></textarea>
        <div class="comment-popup-actions">
            <button class="btn-secondary" id="commentCancel">Hủy</button>
            <button class="btn-primary" id="commentSave">💾 Lưu</button>
        </div>
    </div>
    
    <div class="content-wrapper">
        <!-- Table of Contents Sidebar -->
        <aside class="toc-sidebar" id="tocSidebar">
            <div class="toc-header">
                <h3 class="toc-title">📑 Mục Lục</h3>
                <button class="toc-collapse-btn" id="tocCollapseBtn" title="Thu gọn">◀</button>
            </div>
            <div class="toc-content">
                <ul class="toc-list" id="tocList">
                    <!-- Generated by JavaScript -->
                </ul>
            </div>
        </aside>
        
        <main class="main-content" id="mainContent">
            <?php if ($isPdf): ?>
            <!-- PDF Viewer -->
            <div class="pdf-controls">
                <button id="prevPage" disabled>◀ Trước</button>
                <span id="pageInfo">Trang 0 / 0</span>
                <button id="nextPage" disabled>Sau ▶</button>
                <span style="margin-left: 1rem; color: var(--text-muted);" id="zoomLevel">100%</span>
            </div>
            <div id="pdf-canvas-container" class="pdf-viewer">
                <div class="loading">
                    <div class="spinner"></div>
                    <p>Đang tải PDF...</p>
                </div>
            </div>
            <?php else: ?>
            <!-- Markdown/Text Viewer -->
            <div class="viewer-content">
                <article class="markdown-body" id="markdownContent">
                    <div class="loading">
                        <div class="spinner"></div>
                        <p>Đang tải nội dung...</p>
                    </div>
                </article>
            </div>
            <?php endif; ?>
        </main>
        
        <!-- Search Panel - Inside flex container -->
        <div class="search-panel" id="searchPanel">
            <div class="search-panel-header">
                <input type="text" id="searchInput" placeholder="Tìm kiếm nội dung...">
                <button class="search-close-btn" id="searchClose">✕</button>
            </div>
            <div class="search-count" id="searchCount">Nhập từ khóa để tìm kiếm</div>
            <div class="search-results" id="searchResults"></div>
        </div>
    </div>
    
    <?php if ($isPdf): ?>
    <!-- PDF.js Library -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.0.379/pdf.min.mjs" type="module"></script>
    <script type="module">
        import * as pdfjsLib from 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.0.379/pdf.min.mjs';
        
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.0.379/pdf.worker.min.mjs';
        
        class PDFViewer {
            constructor(url, container) {
                this.url = url;
                this.container = container;
                this.pdf = null;
                this.currentPage = 1;
                this.totalPages = 0;
                this.scale = 1.2;
                this.pageTexts = []; // Store text content for search
                this.init();
            }
            
            async init() {
                try {
                    this.pdf = await pdfjsLib.getDocument(this.url).promise;
                    this.totalPages = this.pdf.numPages;
                    
                    this.container.innerHTML = '';
                    this.updatePageInfo();
                    this.enableControls();
                    
                    // Render all pages and extract text
                    await this.renderAllPages();
                    this.generateTOC();
                    
                } catch (error) {
                    console.error('PDF load error:', error);
                    this.container.innerHTML = `
                        <div class="error-state">
                            <div class="error-icon">⚠️</div>
                            <h2>Không thể tải PDF</h2>
                            <p>${error.message}</p>
                        </div>
                    `;
                }
            }
            
            async renderAllPages() {
                for (let pageNum = 1; pageNum <= this.totalPages; pageNum++) {
                    const page = await this.pdf.getPage(pageNum);
                    const viewport = page.getViewport({ scale: this.scale });
                    
                    // Create canvas wrapper
                    const wrapper = document.createElement('div');
                    wrapper.id = `pdf-page-${pageNum}`;
                    wrapper.className = 'pdf-page-wrapper';
                    
                    const canvas = document.createElement('canvas');
                    const context = canvas.getContext('2d');
                    canvas.height = viewport.height;
                    canvas.width = viewport.width;
                    
                    wrapper.appendChild(canvas);
                    this.container.appendChild(wrapper);
                    
                    await page.render({
                        canvasContext: context,
                        viewport: viewport
                    }).promise;
                    
                    // Extract text content for search
                    const textContent = await page.getTextContent();
                    const text = textContent.items.map(item => item.str).join(' ');
                    this.pageTexts.push({ page: pageNum, text });
                }
                
                // Expose for search
                window.pdfTexts = this.pageTexts;
            }
            
            generateTOC() {
                const tocList = document.getElementById('tocList');
                let tocHTML = '';
                
                for (let i = 1; i <= this.totalPages; i++) {
                    tocHTML += `
                        <li>
                            <a href="#pdf-page-${i}" class="toc-page" data-page="${i}">
                                Trang ${i}
                            </a>
                        </li>
                    `;
                }
                
                tocList.innerHTML = tocHTML;
                
                // Click handler
                tocList.addEventListener('click', (e) => {
                    if (e.target.classList.contains('toc-page')) {
                        e.preventDefault();
                        const page = e.target.dataset.page;
                        document.getElementById(`pdf-page-${page}`)?.scrollIntoView({ behavior: 'smooth' });
                    }
                });
            }
            
            updatePageInfo() {
                document.getElementById('pageInfo').textContent = 
                    `Trang ${this.currentPage} / ${this.totalPages}`;
            }
            
            enableControls() {
                document.getElementById('prevPage').disabled = false;
                document.getElementById('nextPage').disabled = false;
                
                document.getElementById('prevPage').addEventListener('click', () => {
                    if (this.currentPage > 1) {
                        this.currentPage--;
                        this.scrollToPage(this.currentPage);
                    }
                });
                
                document.getElementById('nextPage').addEventListener('click', () => {
                    if (this.currentPage < this.totalPages) {
                        this.currentPage++;
                        this.scrollToPage(this.currentPage);
                    }
                });
                
                document.getElementById('zoomIn')?.addEventListener('click', () => {
                    this.scale = Math.min(3, this.scale + 0.2);
                    this.updateZoom();
                });
                
                document.getElementById('zoomOut')?.addEventListener('click', () => {
                    this.scale = Math.max(0.5, this.scale - 0.2);
                    this.updateZoom();
                });
                
                // Track current page on scroll
                const mainContent = document.getElementById('mainContent');
                mainContent.addEventListener('scroll', () => {
                    for (let i = 1; i <= this.totalPages; i++) {
                        const el = document.getElementById(`pdf-page-${i}`);
                        if (el) {
                            const rect = el.getBoundingClientRect();
                            if (rect.top >= 0 && rect.top < window.innerHeight / 2) {
                                this.currentPage = i;
                                this.updatePageInfo();
                                break;
                            }
                        }
                    }
                });
            }
            
            scrollToPage(pageNum) {
                document.getElementById(`pdf-page-${pageNum}`)?.scrollIntoView({ behavior: 'smooth' });
                this.updatePageInfo();
            }
            
            async updateZoom() {
                document.getElementById('zoomLevel').textContent = Math.round(this.scale * 100) + '%';
                this.container.innerHTML = '<div class="loading"><div class="spinner"></div><p>Đang tải lại...</p></div>';
                await this.renderAllPages();
                this.generateTOC();
            }
        }
        
        const pdfUrl = `view.php?api=pdf&file=<?= rawurlencode($fileInfo['basename']) ?><?= isset($_GET['user_id']) ? '&user_id=' . (int)$_GET['user_id'] : '' ?>`;
        const container = document.getElementById('pdf-canvas-container');
        window.pdfViewer = new PDFViewer(pdfUrl, container);
    </script>
    <?php else: ?>
    <!-- Marked.js for Markdown rendering -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/marked/12.0.0/marked.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js"></script>
    <script>
    (function() {
        'use strict';
        
        marked.setOptions({
            gfm: true,
            breaks: true,
            highlight: function(code, lang) {
                if (lang && hljs.getLanguage(lang)) {
                    try {
                        return hljs.highlight(code, { language: lang }).value;
                    } catch (e) {}
                }
                return hljs.highlightAuto(code).value;
            }
        });
        
        const renderer = new marked.Renderer();
        const headings = [];
        
        renderer.heading = function(text, level) {
            const slug = text.toLowerCase()
                .replace(/<[^>]+>/g, '')
                .replace(/[^\w\s\u00C0-\u024F\u1E00-\u1EFF-]/g, '')
                .replace(/\s+/g, '-');
            
            headings.push({ text: text.replace(/<[^>]+>/g, ''), level, slug });
            
            return `<h${level} id="${slug}">${text}</h${level}>`;
        };
        
        marked.use({ renderer });
        
        let originalContent = '';
        
        async function loadContent() {
            const container = document.getElementById('markdownContent');
            
            try {
                const response = await fetch(`view.php?api=content&file=<?= rawurlencode($fileInfo['basename']) ?><?= isset($_GET['user_id']) ? '&user_id=' . (int)$_GET['user_id'] : '' ?>`);
                
                if (!response.ok) {
                    throw new Error('Không thể tải nội dung');
                }
                
                const data = await response.json();
                
                if (data.error) {
                    throw new Error(data.error);
                }
                
                originalContent = data.content;
                window.markdownContent = data.content; // For search
                
                container.innerHTML = marked.parse(data.content);
                
                generateTOC();
                
                document.querySelectorAll('pre code').forEach((block) => {
                    hljs.highlightElement(block);
                });
                
            } catch (error) {
                container.innerHTML = `
                    <div class="error-state">
                        <div class="error-icon">⚠️</div>
                        <h2>Lỗi tải nội dung</h2>
                        <p>${error.message}</p>
                    </div>
                `;
            }
        }
        
        function generateTOC() {
            const tocList = document.getElementById('tocList');
            const contentHeadings = document.querySelectorAll('.markdown-body h1, .markdown-body h2, .markdown-body h3');
            
            if (contentHeadings.length === 0) {
                tocList.innerHTML = '<li style="padding: 1rem; color: var(--text-muted);">Không có mục lục</li>';
                return;
            }
            
            let tocHTML = '';
            contentHeadings.forEach(heading => {
                const level = heading.tagName.toLowerCase();
                const text = heading.textContent;
                const id = heading.id;
                
                tocHTML += `
                    <li>
                        <a href="#${id}" class="toc-${level}">${text}</a>
                    </li>
                `;
            });
            
            tocList.innerHTML = tocHTML;
            
            // Highlight active section on scroll
            const mainContent = document.getElementById('mainContent');
            mainContent.addEventListener('scroll', () => {
                let current = '';
                contentHeadings.forEach(heading => {
                    const rect = heading.getBoundingClientRect();
                    if (rect.top < 150) {
                        current = heading.id;
                    }
                });
                
                document.querySelectorAll('.toc-list a').forEach(a => {
                    a.classList.remove('active');
                    if (a.getAttribute('href') === '#' + current) {
                        a.classList.add('active');
                    }
                });
            });
            
            // Smooth scroll
            tocList.addEventListener('click', (e) => {
                if (e.target.tagName === 'A') {
                    e.preventDefault();
                    const id = e.target.getAttribute('href').slice(1);
                    const el = document.getElementById(id);
                    if (el) {
                        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                }
            });
        }
        
        loadContent();
    })();
    </script>
    <?php endif; ?>
    
    <!-- Common Scripts -->
    <script>
    (function() {
        'use strict';
        
        // TOC Toggle
        const tocSidebar = document.getElementById('tocSidebar');
        const tocToggle = document.getElementById('tocToggle');
        const tocCollapseBtn = document.getElementById('tocCollapseBtn');
        
        // Show TOC by default on desktop
        if (window.innerWidth > 1024) {
            tocSidebar.classList.remove('collapsed');
        } else {
            tocSidebar.classList.add('collapsed');
        }
        
        tocToggle?.addEventListener('click', () => {
            if (window.innerWidth > 1024) {
                tocSidebar.classList.toggle('collapsed');
            } else {
                tocSidebar.classList.toggle('open');
            }
        });
        
        tocCollapseBtn?.addEventListener('click', () => {
            if (window.innerWidth > 1024) {
                tocSidebar.classList.add('collapsed');
            } else {
                tocSidebar.classList.remove('open');
            }
        });
        
        // Search Panel
        const searchPanel = document.getElementById('searchPanel');
        const searchBtn = document.getElementById('searchBtn');
        const searchClose = document.getElementById('searchClose');
        const searchInput = document.getElementById('searchInput');
        const searchResults = document.getElementById('searchResults');
        const searchCount = document.getElementById('searchCount');
        
        searchBtn?.addEventListener('click', () => {
            searchPanel.classList.add('open');
            searchInput.focus();
        });
        
        searchClose?.addEventListener('click', () => {
            searchPanel.classList.remove('open');
            clearHighlights();
        });
        
        // Keyboard shortcut
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'f') {
                e.preventDefault();
                searchPanel.classList.add('open');
                searchInput.focus();
            }
            if (e.key === 'Escape') {
                searchPanel.classList.remove('open');
                clearHighlights();
            }
        });
        
        function removeAccents(str) {
            return str.normalize('NFD')
                      .replace(/[\u0300-\u036f]/g, '')
                      .replace(/đ/g, 'd').replace(/Đ/g, 'D');
        }
        
        function e(str) {
            if (!str) return '';
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }
        
        // Search functionality
        let searchTimeout;
        searchInput?.addEventListener('input', () => {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => performSearch(), 300);
        });
        
        function performSearch() {
            const query = searchInput.value.trim().toLowerCase();
            
            if (query.length < 2) {
                searchResults.innerHTML = '';
                searchCount.textContent = 'Nhập ít nhất 2 ký tự';
                clearHighlights();
                return;
            }
            
            const results = [];
            
            // Search in markdown content
            if (window.markdownContent) {
                // Highlight in content and get results from actual rendered elements
                const mdResults = highlightInContent(query);
                results.push(...mdResults);
            }
            
            // Search in PDF text
            if (window.pdfTexts) {
                const normalizedQuery = removeAccents(query);
                window.pdfTexts.forEach(({ page, text }) => {
                    const normalizedText = removeAccents(text.toLowerCase());
                    let idx = normalizedText.indexOf(normalizedQuery);
                    
                    while (idx !== -1) {
                        const start = Math.max(0, idx - 80);
                        const end = Math.min(text.length, idx + query.length + 100);
                        results.push({
                            type: 'pdf',
                            page: page,
                            context: (start > 0 ? '...' : '') + text.substring(start, end) + (end < text.length ? '...' : '')
                        });
                        idx = normalizedText.indexOf(normalizedQuery, idx + 1);
                    }
                });
            }
            
            searchCount.textContent = `Tìm thấy ${results.length} kết quả`;
            
            if (results.length === 0) {
                searchResults.innerHTML = '<p style="color: var(--text-muted); text-align: center; padding: 2rem;">Không tìm thấy kết quả</p>';
                return;
            }
            
            let html = '';
            let mdIndex = 0; // Track markdown result index
            results.slice(0, 50).forEach((result, idx) => {
                const normalizedQuery = removeAccents(query);
                const contextVal = result.context;
                const normalizedContext = removeAccents(contextVal.toLowerCase());
                
                let highlightedContext = '';
                let lastIdx = 0;
                let cIdx = normalizedContext.indexOf(normalizedQuery);
                
                if (cIdx === -1) {
                    highlightedContext = e(contextVal); // Fallback to escaped
                } else {
                    while (cIdx !== -1) {
                        highlightedContext += e(contextVal.substring(lastIdx, cIdx));
                        highlightedContext += `<mark>${e(contextVal.substring(cIdx, cIdx + query.length))}</mark>`;
                        lastIdx = cIdx + query.length;
                        cIdx = normalizedContext.indexOf(normalizedQuery, lastIdx);
                    }
                    highlightedContext += e(contextVal.substring(lastIdx));
                }
                
                if (result.type === 'pdf') {
                    html += `
                        <div class="search-result-item" data-page="${result.page}">
                            <strong>📄 Trang ${result.page}</strong>
                            <div class="context">${highlightedContext}</div>
                        </div>
                    `;
                } else {
                    html += `
                        <div class="search-result-item" data-md-id="${result.id}">
                            <strong>📝 Kết quả ${idx + 1}</strong>
                            <div class="context">${highlightedContext}</div>
                        </div>
                    `;
                }
            });
            
            searchResults.innerHTML = html;
            
            // Click to navigate
            searchResults.querySelectorAll('.search-result-item').forEach(item => {
                item.addEventListener('click', () => {
                    if (item.dataset.page) {
                        // PDF: scroll to page center
                        const pageEl = document.getElementById(`pdf-page-${item.dataset.page}`);
                        if (pageEl) {
                            pageEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                    } else if (item.dataset.mdId) {
                        // Markdown: scroll to specific highlight by ID
                        const target = document.getElementById(item.dataset.mdId);
                        
                        if (target) {
                            // Remove active from all, add to current
                            document.querySelectorAll('.search-highlight').forEach(h => h.classList.remove('active'));
                            target.classList.add('active');
                            
                            // Use scrollIntoView with centering
                            target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            
                            setTimeout(() => target.classList.remove('active'), 3000);
                        }
                    }
                    
                    // Close search panel on mobile for better UX
                    if (window.innerWidth <= 768) {
                        searchPanel.classList.remove('open');
                    }
                });
            });
        }
        
        function highlightInContent(query) {
            clearHighlights();
            
            const content = document.getElementById('markdownContent');
            if (!content) return [];
            
            const walker = document.createTreeWalker(content, NodeFilter.SHOW_TEXT);
            const textNodes = [];
            const normalizedQuery = removeAccents(query.toLowerCase());
            
            while (walker.nextNode()) {
                const nodeText = removeAccents(walker.currentNode.textContent.toLowerCase());
                if (nodeText.includes(normalizedQuery)) {
                    textNodes.push(walker.currentNode);
                }
            }
            
            const results = [];
            let matchCount = 0;
            
            textNodes.forEach(node => {
                const text = node.textContent;
                const normalizedText = removeAccents(text.toLowerCase());
                
                const fragment = document.createDocumentFragment();
                let currentPos = 0;
                let matchIdx = normalizedText.indexOf(normalizedQuery);
                
                while (matchIdx !== -1) {
                    // Text before match
                    fragment.appendChild(document.createTextNode(text.substring(currentPos, matchIdx)));
                    
                    // The mark
                    const mark = document.createElement('mark');
                    mark.className = 'search-highlight';
                    mark.id = `search-highlight-${matchCount}`;
                    mark.textContent = text.substring(matchIdx, matchIdx + query.length);
                    fragment.appendChild(mark);
                    
                    // Add to results
                    const start = Math.max(0, matchIdx - 80);
                    const end = Math.min(text.length, matchIdx + query.length + 100);
                    results.push({
                        type: 'text',
                        id: mark.id,
                        context: (start > 0 ? '...' : '') + text.substring(start, end) + (end < text.length ? '...' : '')
                    });
                    
                    matchCount++;
                    currentPos = matchIdx + query.length; // Use fixed query.length for offset logic
                    matchIdx = normalizedText.indexOf(normalizedQuery, currentPos);
                }
                
                // Text after last match
                fragment.appendChild(document.createTextNode(text.substring(currentPos)));
                
                if (matchCount > 0) {
                    node.parentNode.replaceChild(fragment, node);
                }
            });
            
            return results;
        }
        
        function clearHighlights() {
            document.querySelectorAll('.search-highlight').forEach(el => {
                const text = el.textContent;
                el.replaceWith(text);
            });
        }
        
        function escapeRegex(str) {
            return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }
        
        // Share Modal
        const shareModal = document.getElementById('shareModal');
        const shareBtn = document.getElementById('shareBtn');
        const shareModalClose = document.getElementById('shareModalClose');
        const copyShareLink = document.getElementById('copyShareLink');
        const shareLinkPreview = document.getElementById('shareLinkPreview');
        const allowDownloadToggle = document.getElementById('allowDownloadToggle');
        
        function updateShareLink() {
            const url = new URL(window.location.href);
            url.searchParams.set('share', '1');
            
            if (!allowDownloadToggle.checked) {
                url.searchParams.set('nodownload', '1');
            } else {
                url.searchParams.delete('nodownload');
            }
            
            shareLinkPreview.textContent = url.toString();
            return url.toString();
        }
        
        shareBtn?.addEventListener('click', () => {
            shareModal.classList.add('open');
            updateShareLink();
        });
        
        shareModalClose?.addEventListener('click', () => {
            shareModal.classList.remove('open');
        });
        
        shareModal?.addEventListener('click', (e) => {
            if (e.target === shareModal) {
                shareModal.classList.remove('open');
            }
        });
        
        allowDownloadToggle?.addEventListener('change', updateShareLink);
        
        copyShareLink?.addEventListener('click', async () => {
            const link = updateShareLink();
            
            try {
                await navigator.clipboard.writeText(link);
                copyShareLink.innerHTML = '✓ Đã sao chép!';
                copyShareLink.style.background = '#22c55e';
                
                setTimeout(() => {
                    copyShareLink.innerHTML = '📋 Sao chép link';
                    copyShareLink.style.background = '';
                }, 2000);
            } catch (err) {
                // Fallback
                const textarea = document.createElement('textarea');
                textarea.value = link;
                textarea.style.cssText = 'position:fixed;opacity:0';
                document.body.appendChild(textarea);
                textarea.select();
                document.execCommand('copy');
                document.body.removeChild(textarea);
                
                copyShareLink.innerHTML = '✓ Đã sao chép!';
                setTimeout(() => {
                    copyShareLink.innerHTML = '📋 Sao chép link';
                }, 2000);
            }
        });
        
        // Fullscreen Toggle
        document.getElementById('fullscreenBtn')?.addEventListener('click', () => {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen();
            } else {
                document.exitFullscreen();
            }
        });
    })();
    </script>
    
    <script>
    // ========================================
    // Authentication & Comments System
    // ========================================
    (function() {
        const CURRENT_FILE = '<?= e($fileInfo['basename']) ?>';
        let currentAuthMode = 'login';
        let selectedTextData = null;
        
        // Elements
        const authModal = document.getElementById('authModal');
        const authForm = document.getElementById('authForm');
        const authError = document.getElementById('authError');
        const authSubmit = document.getElementById('authSubmit');
        const authTabs = document.querySelectorAll('.auth-tab');
        const loginBtn = document.getElementById('loginBtn');
        const logoutBtn = document.getElementById('logoutBtn');
        
        const commentPopup = document.getElementById('commentPopup');
        const commentSelectedText = document.getElementById('commentSelectedText');
        const commentInput = document.getElementById('commentInput');
        const markdownContent = document.getElementById('markdownContent');
        
        // Auth Tab Switching
        authTabs.forEach(tab => {
            tab.addEventListener('click', () => {
                authTabs.forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                currentAuthMode = tab.dataset.tab;
                authSubmit.textContent = currentAuthMode === 'login' ? 'Đăng nhập' : 'Đăng ký';
                authError.classList.remove('show');
            });
        });
        
        // Open Auth Modal
        loginBtn?.addEventListener('click', () => {
            authModal.classList.add('open');
            authForm.reset();
            authError.classList.remove('show');
        });
        
        // Close Auth Modal
        document.getElementById('authModalClose')?.addEventListener('click', () => {
            authModal.classList.remove('open');
        });
        
        authModal?.addEventListener('click', (e) => {
            if (e.target === authModal) authModal.classList.remove('open');
        });
        
        // Auth Form Submit
        authForm?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const formData = new FormData(authForm);
            formData.append('action', currentAuthMode);
            
            authSubmit.disabled = true;
            authSubmit.textContent = 'Đang xử lý...';
            
            try {
                const response = await fetch('auth.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.json();
                
                if (result.success) {
                    // Reload to update UI
                    window.location.reload();
                } else {
                    authError.textContent = result.error;
                    authError.classList.add('show');
                }
            } catch (err) {
                authError.textContent = 'Lỗi kết nối';
                authError.classList.add('show');
            } finally {
                authSubmit.disabled = false;
                authSubmit.textContent = currentAuthMode === 'login' ? 'Đăng nhập' : 'Đăng ký';
            }
        });
        
        // Logout
        logoutBtn?.addEventListener('click', async () => {
            try {
                await fetch('auth.php?action=logout', { method: 'POST' });
                window.location.reload();
            } catch (err) {
                console.error('Logout failed:', err);
            }
        });
        
        // ========================================
        // Text Selection → Comment System
        // ========================================
        
        // Only enable comments for Markdown content
        if (markdownContent) {
            let selectionTimeout = null;
            
            document.addEventListener('mouseup', (e) => {
                // Don't trigger if clicking inside popup
                if (commentPopup.contains(e.target)) return;
                
                clearTimeout(selectionTimeout);
                selectionTimeout = setTimeout(() => {
                    const selection = window.getSelection();
                    const selectedText = selection.toString().trim();
                    
                    if (selectedText.length > 3 && markdownContent.contains(selection.anchorNode)) {
                        // Calculate position
                        const range = selection.getRangeAt(0);
                        const rect = range.getBoundingClientRect();
                        
                        // Store selection data
                        const textContent = markdownContent.textContent;
                        const startOffset = findTextOffset(markdownContent, range.startContainer, range.startOffset);
                        const endOffset = startOffset + selectedText.length;
                        
                        selectedTextData = {
                            text: selectedText,
                            startOffset,
                            endOffset
                        };
                        
                        // Show popup
                        commentSelectedText.textContent = selectedText.substring(0, 100) + (selectedText.length > 100 ? '...' : '');
                        commentInput.value = '';
                        
                        // Position popup
                        const scrollTop = window.scrollY || document.documentElement.scrollTop;
                        commentPopup.style.top = (rect.bottom + scrollTop + 10) + 'px';
                        commentPopup.style.left = Math.max(10, rect.left - 50) + 'px';
                        commentPopup.classList.add('open');
                        commentInput.focus();
                    } else {
                        // Hide popup if clicking elsewhere
                        if (!commentPopup.contains(e.target)) {
                            commentPopup.classList.remove('open');
                        }
                    }
                }, 200);
            });
            
            // Cancel Comment
            document.getElementById('commentCancel')?.addEventListener('click', () => {
                commentPopup.classList.remove('open');
                selectedTextData = null;
            });
            
            // Save Comment
            document.getElementById('commentSave')?.addEventListener('click', async () => {
                if (!selectedTextData || !commentInput.value.trim()) return;
                
                const formData = new FormData();
                formData.append('action', 'add');
                formData.append('file', CURRENT_FILE);
                formData.append('selected_text', selectedTextData.text);
                formData.append('comment', commentInput.value.trim());
                formData.append('start_offset', selectedTextData.startOffset);
                formData.append('end_offset', selectedTextData.endOffset);
                
                try {
                    const response = await fetch('comments.php', {
                        method: 'POST',
                        body: formData
                    });
                    const result = await response.json();
                    
                    if (result.success) {
                        commentPopup.classList.remove('open');
                        selectedTextData = null;
                        loadComments(); // Reload comments
                    } else {
                        alert('Lỗi: ' + result.error);
                    }
                } catch (err) {
                    alert('Lỗi kết nối');
                }
            });
            
            // Load existing comments
            loadComments();
        }
        
        // Helper: Find text offset in container
        function findTextOffset(container, targetNode, offset) {
            let totalOffset = 0;
            const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
            
            while (walker.nextNode()) {
                if (walker.currentNode === targetNode) {
                    return totalOffset + offset;
                }
                totalOffset += walker.currentNode.textContent.length;
            }
            return 0;
        }
        
        // Load and display comments
        async function loadComments() {
            if (!markdownContent) return;
            
            try {
                const response = await fetch(`comments.php?action=list&file=${encodeURIComponent(CURRENT_FILE)}`);
                const result = await response.json();
                
                if (result.success && result.comments.length > 0) {
                    displayCommentHighlights(result.comments);
                }
            } catch (err) {
                console.error('Failed to load comments:', err);
            }
        }
        
        // Display comment highlights in content
        function displayCommentHighlights(comments) {
            // Remove existing highlights
            document.querySelectorAll('.comment-highlight').forEach(el => {
                const text = el.textContent;
                el.replaceWith(document.createTextNode(text));
            });
            
            // Add highlights for each comment
            comments.forEach(comment => {
                highlightComment(comment);
            });
        }
        
        function highlightComment(comment) {
            // Simple text-based highlighting
            const content = markdownContent.innerHTML;
            const escapedText = escapeHtml(comment.selected_text);
            
            if (content.includes(escapedText)) {
                const highlighted = `<span class="comment-highlight" data-comment-id="${comment.id}" 
                    data-comment="${escapeHtml(comment.comment)}"
                    data-author="${comment.username || 'Guest'}"
                    data-can-edit="${comment.device_id === getDeviceId() || <?= $isAdminUser ? 'true' : 'false' ?>}"
                    title="Click để xem ghi chú">${escapedText}</span>`;
                
                // Only replace first occurrence
                markdownContent.innerHTML = content.replace(escapedText, highlighted);
            }
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        function getDeviceId() {
            return '<?= e($deviceId) ?>';
        }
        
        // Click on comment highlight to view/edit
        document.addEventListener('click', async (e) => {
            const highlight = e.target.closest('.comment-highlight');
            if (!highlight) {
                // Remove any open tooltips
                document.querySelectorAll('.comment-tooltip').forEach(t => t.remove());
                return;
            }
            
            // Remove existing tooltips
            document.querySelectorAll('.comment-tooltip').forEach(t => t.remove());
            
            const commentId = highlight.dataset.commentId;
            const commentText = highlight.dataset.comment;
            const author = highlight.dataset.author;
            const canEdit = highlight.dataset.canEdit === 'true';
            
            // Create tooltip
            const tooltip = document.createElement('div');
            tooltip.className = 'comment-tooltip';
            tooltip.innerHTML = `
                <div class="comment-tooltip-header">
                    <span class="comment-tooltip-author">${author}</span>
                    ${canEdit ? `
                    <div class="comment-tooltip-actions">
                        <button class="delete-btn" data-id="${commentId}">🗑️</button>
                    </div>
                    ` : ''}
                </div>
                <div class="comment-tooltip-text">${escapeHtml(commentText)}</div>
            `;
            
            // Position tooltip
            const rect = highlight.getBoundingClientRect();
            const scrollTop = window.scrollY || document.documentElement.scrollTop;
            tooltip.style.top = (rect.bottom + scrollTop + 5) + 'px';
            tooltip.style.left = rect.left + 'px';
            
            document.body.appendChild(tooltip);
            
            // Delete button handler
            tooltip.querySelector('.delete-btn')?.addEventListener('click', async () => {
                if (!confirm('Xóa ghi chú này?')) return;
                
                try {
                    const response = await fetch(`comments.php?action=delete&id=${commentId}`, {
                        method: 'POST'
                    });
                    const result = await response.json();
                    
                    if (result.success) {
                        tooltip.remove();
                        loadComments();
                    } else {
                        alert('Lỗi: ' + result.error);
                    }
                } catch (err) {
                    alert('Lỗi kết nối');
                }
            });
        });
    })();
    </script>
</body>
</html>
