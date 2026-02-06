<?php
/**
 * Book Browser - Main Index Page
 * 
 * A modern, performant book browser with support for PDF, Markdown, and text files.
 * Features: Grid/List view, real-time search, file type detection, responsive design.
 * Now with folder tabs (data/public, useronly/restricted) and user authentication.
 * 
 * @author Senior Developer
 * @version 2.0.0
 */

declare(strict_types=1);

// Load database and config
require_once __DIR__ . '/database.php';

// User context
$currentUser = getCurrentUser();
$deviceId = getDeviceId();
$isAdminUser = isAdmin();
$isLoggedInUser = isLoggedIn();

// Current folder tab
$currentFolder = $_GET['folder'] ?? 'data';
if (!in_array($currentFolder, ['data', 'useronly', 'personal', 'users'])) {
    $currentFolder = 'data';
}

// Security: only admin can access 'users' folder
if ($currentFolder === 'users' && !$isAdminUser) {
    $currentFolder = 'data';
}

// Check access for useronly folder
$canAccessUserOnly = $isAdminUser || ($isLoggedInUser && PermissionModel::hasAccess((int)$currentUser['id'], 'useronly/*'));

// Determine data directory based on folder
if ($currentFolder === 'useronly') {
    $activeDataDir = USERONLY_DIR;
} elseif ($currentFolder === 'personal') {
    $targetUserId = isset($_GET['user_id']) && $isAdminUser ? (int)$_GET['user_id'] : (int)$currentUser['id'];
    $targetUser = UserModel::getById($targetUserId);
    $activeDataDir = USERS_DIR . '/' . $targetUserId;
    if (!is_dir($activeDataDir)) mkdir($activeDataDir, 0777, true);
} else {
    $activeDataDir = DATA_DIR;
}

define('ITEMS_PER_PAGE', 50);

/**
 * Book entity representing a single book file
 */
class Book {
    public string $name;
    public string $path;
    public string $extension;
    public int $size;
    public int $modified;
    
    public function __construct(string $path) {
        $this->path = $path;
        $this->name = pathinfo($path, PATHINFO_FILENAME);
        $this->extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $this->size = filesize($path) ?: 0;
        $this->modified = filemtime($path) ?: 0;
    }
    
    /**
     * Get human-readable file size
     */
    public function getFormattedSize(): string {
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = $this->size;
        $unit = 0;
        
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }
        
        return round($size, 1) . ' ' . $units[$unit];
    }
    
    /**
     * Get relative time since modification
     */
    public function getRelativeTime(): string {
        $diff = time() - $this->modified;
        
        $intervals = [
            31536000 => 'năm',
            2592000 => 'tháng',
            604800 => 'tuần',
            86400 => 'ngày',
            3600 => 'giờ',
            60 => 'phút',
            1 => 'giây'
        ];
        
        foreach ($intervals as $seconds => $label) {
            $count = floor($diff / $seconds);
            if ($count > 0) {
                return $count . ' ' . $label . ' trước';
            }
        }
        
        return 'Vừa xong';
    }
    
    /**
     * Get file type icon (emoji)
     */
    public function getIcon(): string {
        return match($this->extension) {
            'pdf' => '📕',
            'md', 'markdown' => '📘',
            'txt' => '📄',
            default => '📁'
        };
    }
    
    /**
     * Get file type for CSS class
     */
    public function getTypeClass(): string {
        return match($this->extension) {
            'md', 'markdown' => 'md',
            default => $this->extension
        };
    }
    
    /**
     * Get encoded filename for URL
     */
    public function getEncodedName(): string {
        return rawurlencode(basename($this->path));
    }
}

/**
 * Book Repository - handles data access
 */
class BookRepository {
    private string $dataDir;
    
    public function __construct(string $dataDir) {
        $this->dataDir = $dataDir;
    }
    
    /**
     * Get all books from data directory
     * @return Book[]
     */
    public function getAll(string $sortBy = 'name', string $order = 'asc'): array {
        if (!is_dir($this->dataDir)) {
            return [];
        }
        
        $books = [];
        $files = scandir($this->dataDir);
        
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') continue;
            
            $path = $this->dataDir . DIRECTORY_SEPARATOR . $file;
            
            if (!is_file($path)) continue;
            
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($ext, SUPPORTED_EXTENSIONS)) continue;
            
            $books[] = new Book($path);
        }
        
        // Sort books
        usort($books, function(Book $a, Book $b) use ($sortBy, $order) {
            $result = match($sortBy) {
                'size' => $a->size <=> $b->size,
                'date' => $a->modified <=> $b->modified,
                default => strcasecmp($a->name, $b->name)
            };
            return $order === 'desc' ? -$result : $result;
        });
        
        return $books;
    }
    
    /**
     * Get statistics
     */
    public function getStats(array $books): array {
        $totalSize = array_sum(array_map(fn($b) => $b->size, $books));
        $pdfCount = count(array_filter($books, fn($b) => $b->extension === 'pdf'));
        $mdCount = count(array_filter($books, fn($b) => in_array($b->extension, ['md', 'markdown'])));
        
        return [
            'total' => count($books),
            'pdf' => $pdfCount,
            'md' => $mdCount,
            'size' => $this->formatSize($totalSize)
        ];
    }
    
    private function formatSize(int $bytes): string {
        $units = ['B', 'KB', 'MB', 'GB'];
        $unit = 0;
        $size = $bytes;
        
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }
        
        return round($size, 1) . ' ' . $units[$unit];
    }
}

// Initialize with active folder
$repository = new BookRepository($activeDataDir);
$sortBy = $_GET['sort'] ?? 'name';
$order = $_GET['order'] ?? 'asc';

// Only show books if user has access to this folder
$books = [];
$allUsersForAdmin = [];
if ($currentFolder === 'users') {
    $allUsersForAdmin = UserModel::getAll();
} elseif ($currentFolder === 'data' || $canAccessUserOnly || $currentFolder === 'personal') {
    $books = $repository->getAll($sortBy, $order);
}
$stats = $repository->getStats($books);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Thư viện sách điện tử - Đọc PDF và Markdown online">
    <title>📚 Thư Viện Sách</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <style>
        .folder-tabs { display: flex; gap: 0.5rem; margin-bottom: 1rem; }
        .folder-tab { padding: 0.5rem 1rem; border-radius: 8px; text-decoration: none; 
            background: var(--bg-secondary); color: var(--text-secondary); transition: all 0.2s; }
        .folder-tab:hover { background: var(--bg-tertiary); }
        .folder-tab.active { background: var(--primary); color: white; }
        .folder-tab.locked { opacity: 0.6; }
        .user-bar { display: flex; align-items: center; gap: 0.5rem; }
        .user-badge { font-size: 0.85rem; padding: 0.25rem 0.75rem; 
            background: var(--bg-secondary); border-radius: 6px; color: var(--text-secondary); }
        .user-badge.admin { background: linear-gradient(135deg, #f59e0b, #d97706); color: white; }
        .device-id { font-family: monospace; font-size: 0.75rem; color: var(--text-muted); 
            background: var(--bg-tertiary); padding: 0.25rem 0.5rem; border-radius: 4px; }
        .auth-btn { padding: 0.4rem 0.8rem; border: none; border-radius: 6px; cursor: pointer; 
            background: var(--primary); color: white; font-size: 0.85rem; }
        .auth-btn.secondary { background: var(--bg-secondary); color: var(--text-primary); }
        .access-denied { text-align: center; padding: 3rem; color: var(--text-muted); }
        .access-denied h2 { margin-bottom: 1rem; }
        
        .delete-btn-small { 
            padding: 2px 6px; border: none; border-radius: 4px; background: rgba(239, 68, 68, 0.1); 
            color: #ef4444; cursor: pointer; transition: all 0.2s; margin-left: 0.5rem;
            font-size: 0.8rem; display: inline-flex; align-items: center; justify-content: center;
        }
        .delete-btn-small:hover { background: #ef4444; color: white; transform: scale(1.1); }
        
        .book-meta { position: relative; }
    </style>
</head>
<body>
    <header class="header">
        <div class="header-content">
            <div class="logo">
                <div class="logo-icon">📚</div>
                <div class="logo-text">
                    <h1>Thư Viện Sách</h1>
                    <p>Đọc PDF & Markdown Online</p>
                </div>
            </div>
            
            <div class="search-box">
                <span class="search-icon">🔍</span>
                <input type="text" id="searchInput" placeholder="Tìm kiếm sách..." autocomplete="off">
            </div>
            
            <div class="user-bar">
                <?php if ($isLoggedInUser): ?>
                <span class="user-badge <?= $isAdminUser ? 'admin' : '' ?>">
                    <?= $isAdminUser ? '👑' : '👤' ?> <?= e($currentUser['username']) ?>
                </span>
                <?php if ($isAdminUser): ?>
                <button class="auth-btn secondary" onclick="showAdminPanel()" title="Quản lý người dùng">⚙️ Quản trị</button>
                <?php endif; ?>
                <button class="auth-btn secondary" onclick="logout()">Đăng xuất</button>
                <?php else: ?>
                <span class="device-id"><?= e(substr($deviceId, 0, 10)) ?>…</span>
                <button class="auth-btn" onclick="showLogin()">🔐 Đăng nhập</button>
                <?php endif; ?>
            </div>
            
            <div class="view-toggle">
                <button class="view-btn active" data-view="grid" title="Dạng lưới">⊞</button>
                <button class="view-btn" data-view="list" title="Dạng danh sách">☰</button>
            </div>
        </div>
    </header>
    
    <main class="container">
        <!-- Folder Tabs -->
        <div class="folder-tabs">
            <a href="?folder=data" class="folder-tab <?= $currentFolder === 'data' ? 'active' : '' ?>">
                📖 Sách công khai
            </a>
            <?php if ($isLoggedInUser): ?>
            <a href="?folder=useronly" class="folder-tab <?= $currentFolder === 'useronly' ? 'active' : '' ?> <?= !$canAccessUserOnly ? 'locked' : '' ?>">
                🔒 Sách riêng tư <?= !$canAccessUserOnly ? '(Chưa có quyền)' : '' ?>
            </a>
            <a href="?folder=personal" class="folder-tab <?= ($currentFolder === 'personal' && !isset($_GET['user_id'])) ? 'active' : '' ?>">
                🏠 Của tôi
            </a>
            <?php if ($isAdminUser): ?>
            <a href="?folder=users" class="folder-tab <?= ($currentFolder === 'users' || ($currentFolder === 'personal' && isset($_GET['user_id']))) ? 'active' : '' ?>">
                👥 Người dùng
            </a>
            <?php endif; ?>
            <?php else: ?>
            <span class="folder-tab locked" title="Đăng nhập để truy cập">
                🔒 Sách riêng tư
            </span>
            <?php endif; ?>
        </div>
        
        <?php if ($isLoggedInUser): ?>
        <input type="file" id="fileInput" style="display: none;" accept=".pdf,.md,.txt,.markdown">
        <?php endif; ?>
        <div class="stats-bar" style="display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; gap: 1rem; align-items: center;">
                <div class="stat-item">
                    <div class="stat-icon">📚</div>
                    <div class="stat-info">
                        <span class="stat-value"><?= $stats['total'] ?></span>
                        <span class="stat-label">Tổng sách</span>
                    </div>
                </div>
                <div class="stat-item">
                    <div class="stat-icon">📕</div>
                    <div class="stat-info">
                        <span class="stat-value"><?= $stats['pdf'] ?></span>
                        <span class="stat-label">PDF</span>
                    </div>
                </div>
                <div class="stat-item">
                    <div class="stat-icon">📘</div>
                    <div class="stat-info">
                        <span class="stat-value"><?= $stats['md'] ?></span>
                        <span class="stat-label">Markdown</span>
                    </div>
                </div>
                <div class="stat-item">
                    <div class="stat-icon">💾</div>
                    <div class="stat-info">
                        <span class="stat-value"><?= $stats['size'] ?></span>
                        <span class="stat-label">Dung lượng</span>
                    </div>
                </div>

                <?php if ($currentFolder === 'personal' && isset($_GET['user_id']) && $targetUser): ?>
                <div class="stat-item breadcrumb" style="border-left: 2px solid var(--border-color); padding-left: 1rem; margin-left: 0.5rem;">
                    <div class="stat-icon" style="background: var(--primary); color: white;">�</div>
                    <div class="stat-info">
                        <span class="stat-value" style="color: var(--primary-light); font-weight: 700; display: flex; align-items: center; gap: 0.5rem;">
                            Người dùng <span style="opacity: 0.6; font-weight: 400;">&gt;</span> <?= e($targetUser['username']) ?>
                        </span>
                        <span class="stat-label">Đang xem kho dữ liệu</span>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($isLoggedInUser): ?>
            <button class="auth-btn" id="uploadBtn" onclick="document.getElementById('fileInput').click()" style="display: flex; align-items: center; gap: 0.5rem; background: linear-gradient(135deg, #6366f1, #4f46e5); box-shadow: 0 4px 12px rgba(79, 70, 229, 0.3); padding: 0.5rem 1rem; height: fit-content;">
                📤 Tải lên
            </button>
            <?php endif; ?>
        </div>
        
        <?php if ($currentFolder === 'users'): ?>
        <div class="books-grid" id="booksGrid">
            <?php foreach ($allUsersForAdmin as $user): ?>
            <a href="?folder=personal&user_id=<?= $user['id'] ?>" class="book-card" data-name="<?= e($user['username']) ?>">
                <div class="book-cover" style="background: linear-gradient(135deg, #3b82f6, #1d4ed8);">
                    <span class="file-icon" style="font-size: 3rem;">👤</span>
                </div>
                <div class="book-info">
                    <h3 class="book-title"><?= e($user['username']) ?></h3>
                    <div class="book-meta">
                        <span class="book-size">ID: <?= $user['id'] ?></span>
                        <span class="book-date"><?= date('d/m/Y', strtotime($user['created_at'])) ?></span>
                    </div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php elseif (empty($books)): ?>
        <div class="empty-state">
            <div class="empty-icon">📭</div>
            <h2>Chưa có sách</h2>
            <p>Thêm file PDF hoặc Markdown vào thư mục <code>data/</code> để bắt đầu.</p>
        </div>
        <?php else: ?>
        <div class="books-grid" id="booksGrid">
            <?php foreach ($books as $book): ?>
            <?php 
                $viewUrl = "view.php?file=" . $book->getEncodedName();
                if ($currentFolder === 'personal') {
                    $viewUrl .= "&user_id=" . $targetUserId;
                }
            ?>
            <a href="<?= $viewUrl ?>" class="book-card" data-name="<?= e($book->name) ?>">
                <div class="book-cover">
                    <span class="file-icon"><?= $book->getIcon() ?></span>
                    <span class="file-type-badge <?= $book->getTypeClass() ?>">
                        <?= strtoupper($book->extension) ?>
                    </span>
                </div>
                <div class="book-info">
                    <h3 class="book-title"><?= e($book->name) ?></h3>
                    <div class="book-meta">
                        <span class="book-size">💾 <?= $book->getFormattedSize() ?></span>
                        <span class="book-date">
                            🕐 <?= $book->getRelativeTime() ?>
                            <?php if ($currentFolder === 'personal' && (!$targetUserId || $targetUserId === (int)$currentUser['id'] || $isAdminUser)): ?>
                            <button class="delete-btn-small" onclick="event.preventDefault(); deleteBook('<?= e($book->name . '.' . $book->extension) ?>', '<?= $targetUserId ?>')" title="Xóa tài liệu">🗑️</button>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </main>
    
    <script>
    (function() {
        'use strict';
        
        // DOM Elements
        const searchInput = document.getElementById('searchInput');
        const booksGrid = document.getElementById('booksGrid');
        const viewBtns = document.querySelectorAll('.view-btn');
        const bookCards = document.querySelectorAll('.book-card');
        
        // Search functionality with debounce
        let searchTimeout;
        searchInput?.addEventListener('input', (e) => {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                const query = e.target.value.toLowerCase().trim();
                filterBooks(query);
            }, 200);
        });
        
        function filterBooks(query) {
            bookCards.forEach(card => {
                const name = card.dataset.name?.toLowerCase() || '';
                const matches = name.includes(query);
                card.style.display = matches ? '' : 'none';
            });
        }
        
        // View toggle
        viewBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                viewBtns.forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                
                const view = btn.dataset.view;
                if (view === 'list') {
                    booksGrid?.classList.add('list-view');
                } else {
                    booksGrid?.classList.remove('list-view');
                }
                
                // Save preference
                localStorage.setItem('bookViewMode', view);
            });
        });
        
        // Restore view preference
        const savedView = localStorage.getItem('bookViewMode');
        if (savedView === 'list') {
            document.querySelector('[data-view="list"]')?.click();
        }
        
        // Keyboard shortcuts
        document.addEventListener('keydown', (e) => {
            // Ctrl+K or / to focus search
            if ((e.ctrlKey && e.key === 'k') || (e.key === '/' && document.activeElement !== searchInput)) {
                e.preventDefault();
                searchInput?.focus();
            }
            
            // Escape to clear search
            if (e.key === 'Escape' && document.activeElement === searchInput) {
                searchInput.value = '';
                filterBooks('');
                searchInput.blur();
            }
        });
    })();
    
    // Auth Functions
    function showLogin() {
        document.getElementById('authModal').classList.add('open');
    }
    
    async function logout() {
        await fetch('auth.php?action=logout', { method: 'POST' });
        window.location.reload();
    }

    async function deleteBook(filename, userId) {
        if (!confirm(`Bạn có chắc chắn muốn xóa tài liệu "${filename}"?`)) return;
        
        const formData = new FormData();
        formData.append('file', filename);
        formData.append('folder', 'personal');
        if (userId) formData.append('user_id', userId);
        
        try {
            const res = await fetch('delete.php', { method: 'POST', body: formData });
            const result = await res.json();
            
            if (result.success) {
                window.location.reload();
            } else {
                alert('Lỗi: ' + result.error);
            }
        } catch (error) {
            alert('Lỗi kết nối khi xóa file');
        }
    }
    </script>
    
    <!-- Auth Modal -->
    <div class="auth-modal" id="authModal" style="position:fixed;inset:0;background:rgba(0,0,0,0.7);display:none;align-items:center;justify-content:center;z-index:1000">
        <div style="background:var(--bg-card);padding:2rem;border-radius:12px;width:90%;max-width:380px;border:1px solid var(--border-color)">
            <h3 style="text-align:center;margin-bottom:1rem">🔐 Đăng nhập / Đăng ký</h3>
            <div style="display:flex;margin-bottom:1rem;background:var(--bg-secondary);padding:4px;border-radius:8px">
                <button onclick="setAuthTab('login')" class="auth-tab-btn active" data-tab="login" style="flex:1;padding:0.5rem;border:none;border-radius:6px;cursor:pointer">Đăng nhập</button>
                <button onclick="setAuthTab('register')" class="auth-tab-btn" data-tab="register" style="flex:1;padding:0.5rem;border:none;border-radius:6px;cursor:pointer">Đăng ký</button>
            </div>
            <form id="authForm" style="display:flex;flex-direction:column;gap:1rem">
                <input type="text" name="username" placeholder="Tên đăng nhập" required style="padding:0.75rem;border:1px solid var(--border-color);border-radius:8px;background:var(--bg-secondary);color:var(--text-primary)">
                <input type="password" name="password" placeholder="Mật khẩu" required style="padding:0.75rem;border:1px solid var(--border-color);border-radius:8px;background:var(--bg-secondary);color:var(--text-primary)">
                <div id="authError" style="color:#ef4444;font-size:0.875rem;text-align:center;display:none"></div>
                <button type="submit" id="authSubmit" style="padding:0.75rem;border:none;border-radius:8px;background:var(--primary);color:white;font-weight:600;cursor:pointer">Đăng nhập</button>
            </form>
            <button onclick="document.getElementById('authModal').classList.remove('open');document.getElementById('authModal').style.display='none'" style="width:100%;margin-top:1rem;padding:0.5rem;border:1px solid var(--border-color);border-radius:8px;background:var(--bg-secondary);color:var(--text-primary);cursor:pointer">Đóng</button>
        </div>
    </div>
    
    <!-- Admin Modal -->
    <div class="auth-modal" id="adminModal" style="position:fixed;inset:0;background:rgba(0,0,0,0.7);display:none;align-items:center;justify-content:center;z-index:1001">
        <div style="background:var(--bg-card);padding:2rem;border-radius:12px;width:95%;max-width:600px;border:1px solid var(--border-color);max-height:85vh;display:flex;flex-direction:column">
            <h3 style="text-align:center;margin-bottom:1rem">👥 Quản lý Người dùng & Quyền hạn</h3>
            
            <div style="flex:1;overflow-y:auto;margin-bottom:1rem">
                <table style="width:100%;border-collapse:collapse;font-size:0.9rem">
                    <thead>
                        <tr style="text-align:left;border-bottom:2px solid var(--border-color)">
                            <th style="padding:0.75rem">Người dùng</th>
                            <th style="padding:0.75rem">IP / Đăng nhập</th>
                            <th style="padding:0.75rem">Vai trò</th>
                            <th style="padding:0.75rem;text-align:center">Truy cập UserOnly</th>
                        </tr>
                    </thead>
                    <tbody id="userListTable">
                        <tr><td colspan="3" style="text-align:center;padding:2rem">Đang tải...</td></tr>
                    </tbody>
                </table>
            </div>
            
            <button onclick="document.getElementById('adminModal').style.display='none'" style="width:100%;padding:0.75rem;border:none;border-radius:8px;background:var(--bg-secondary);color:var(--text-primary);cursor:pointer;font-weight:600">Đóng</button>
        </div>
    </div>
    
    <script>
    let currentAuthMode = 'login';
    
    function setAuthTab(mode) {
        currentAuthMode = mode;
        document.querySelectorAll('.auth-tab-btn').forEach(b => {
            b.classList.toggle('active', b.dataset.tab === mode);
            b.style.background = b.dataset.tab === mode ? 'var(--primary)' : 'transparent';
            b.style.color = b.dataset.tab === mode ? 'white' : 'var(--text-secondary)';
        });
        document.getElementById('authSubmit').textContent = mode === 'login' ? 'Đăng nhập' : 'Đăng ký';
    }
    
    // Show modal when open class added
    const authModal = document.getElementById('authModal');
    const observer = new MutationObserver(() => {
        if (authModal.classList.contains('open')) authModal.style.display = 'flex';
    });
    observer.observe(authModal, { attributes: true, attributeFilter: ['class'] });
    
    document.getElementById('authForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.target;
        const formData = new FormData(form);
        formData.append('action', currentAuthMode);
        
        const btn = document.getElementById('authSubmit');
        btn.disabled = true;
        btn.textContent = 'Đang xử lý...';
        
        try {
            const res = await fetch('auth.php', { method: 'POST', body: formData });
            const result = await res.json();
            if (result.success) {
                window.location.reload();
            } else {
                const err = document.getElementById('authError');
                err.textContent = result.error;
                err.style.display = 'block';
            }
        } catch (er) {
            document.getElementById('authError').textContent = 'Lỗi kết nối';
            document.getElementById('authError').style.display = 'block';
        } finally {
            btn.disabled = false;
            btn.textContent = currentAuthMode === 'login' ? 'Đăng nhập' : 'Đăng ký';
        }
    });
    
    // Admin Functions
    async function showAdminPanel() {
        const modal = document.getElementById('adminModal');
        modal.style.display = 'flex';
        
        const tbody = document.getElementById('userListTable');
        tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;padding:2rem">Đang tải...</td></tr>';
        
        try {
            const res = await fetch('auth.php?action=users');
            const data = await res.json();
            
            if (data.success) {
                tbody.innerHTML = '';
                data.users.forEach(user => {
                    const tr = document.createElement('tr');
                    tr.style.borderBottom = '1px solid var(--border-color)';
                    
                    const canToggle = parseInt(user.is_admin) !== 1;
                    const lastLogin = user.last_login ? new Date(user.last_login).toLocaleString('vi-VN') : 'N/A';
                    
                    tr.innerHTML = `
                        <td style="padding:0.75rem">
                            <div style="font-weight:600">${e_js(user.username)}</div>
                            <div style="font-size:0.75rem;color:var(--text-muted)">ID: ${user.id}</div>
                            <a href="users/${user.id}/.user_info.json" target="_blank" style="font-size:0.7rem;color:var(--primary);text-decoration:none">🔍 Xem JSON Info</a>
                        </td>
                        <td style="padding:0.75rem;font-size:0.85rem">
                            <div title="IP: ${user.ip_address || 'Unknown'}">${user.ip_address || '---'}</div>
                            <div style="font-size:0.75rem;color:var(--text-muted)">${lastLogin}</div>
                        </td>
                        <td style="padding:0.75rem">
                            <span style="font-size:0.8rem;padding:0.2rem 0.5rem;border-radius:4px;background:${user.is_admin == 1 ? 'linear-gradient(135deg, #f59e0b, #d97706)' : 'var(--bg-secondary)'};color:${user.is_admin == 1 ? 'white' : 'var(--text-secondary)'}">
                                ${user.is_admin == 1 ? 'Admin' : 'User'}
                            </span>
                        </td>
                        <td style="padding:0.75rem;text-align:center">
                            ${canToggle ? `
                                <input type="checkbox" ${user.has_access ? 'checked' : ''} 
                                       onchange="togglePermission(${user.id}, 'useronly/*', this.checked)"
                                       style="width:1.2rem;height:1.2rem;cursor:pointer">
                            ` : 'Full Access'}
                        </td>
                    `;
                    tbody.appendChild(tr);
                });
            }
        } catch (er) {
            tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;padding:2rem;color:#ef4444">Lỗi tải danh sách</td></tr>';
        }
    }
    
    async function togglePermission(userId, pattern, grant) {
        const formData = new FormData();
        formData.append('action', grant ? 'grant_permission' : 'revoke_permission');
        formData.append('user_id', userId);
        formData.append('file_pattern', pattern);
        
        try {
            const res = await fetch('auth.php', { method: 'POST', body: formData });
            const result = await res.json();
            if (!result.success) alert('Lỗi: ' + (result.error || 'Không thể cập nhật quyền'));
        } catch (er) {
            alert('Lỗi kết nối');
        }
    }
    
    function e_js(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    
    // Upload Handling
    const fileInput = document.getElementById('fileInput');
    const uploadBtn = document.getElementById('uploadBtn');
    
    fileInput?.addEventListener('change', async () => {
        if (!fileInput.files.length) return;
        
        const file = fileInput.files[0];
        const formData = new FormData();
        formData.append('file', file);
        formData.append('folder', '<?= $currentFolder ?>');
        
        uploadBtn.disabled = true;
        uploadBtn.innerHTML = '⏳ Đang tải...';
        
        try {
            const res = await fetch('upload.php', { method: 'POST', body: formData });
            const result = await res.json();
            
            if (result.success) {
                window.location.reload();
            } else {
                alert('Lỗi: ' + result.error);
                uploadBtn.disabled = false;
                uploadBtn.innerHTML = '📤 Tải lên tài liệu';
            }
        } catch (error) {
            alert('Lỗi kết nối');
            uploadBtn.disabled = false;
            uploadBtn.innerHTML = '📤 Tải lên tài liệu';
        }
    });
    </script>
</body>
</html>
