<?php
/**
 * Database helper for SQLite
 */

require_once __DIR__ . '/config.php';

class Database {
    private static ?PDO $pdo = null;
    
    public static function getConnection(): PDO {
        if (self::$pdo === null) {
            self::$pdo = new PDO('sqlite:' . DB_PATH);
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            self::initSchema();
        }
        return self::$pdo;
    }
    
    private static function initSchema(): void {
        $pdo = self::$pdo;
        
        // Users table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT UNIQUE NOT NULL,
                password_hash TEXT NOT NULL,
                is_admin INTEGER DEFAULT 0,
                device_id TEXT,
                ip_address TEXT,
                user_agent TEXT,
                last_login DATETIME,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // Add columns if they don't exist (for existing DB)
        $cols = $pdo->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('device_id', $cols)) $pdo->exec("ALTER TABLE users ADD COLUMN device_id TEXT");
        if (!in_array('ip_address', $cols)) $pdo->exec("ALTER TABLE users ADD COLUMN ip_address TEXT");
        if (!in_array('user_agent', $cols)) $pdo->exec("ALTER TABLE users ADD COLUMN user_agent TEXT");
        if (!in_array('last_login', $cols)) $pdo->exec("ALTER TABLE users ADD COLUMN last_login DATETIME");
        
        // Comments table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS comments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_path TEXT NOT NULL,
                device_id TEXT,
                user_id INTEGER,
                selected_text TEXT NOT NULL,
                comment TEXT NOT NULL,
                start_offset INTEGER,
                end_offset INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
        
        // Permissions table (for useronly folder access)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS permissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                file_pattern TEXT NOT NULL,
                granted_by INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id, file_pattern)
            )
        ");
        
        // Create admin user if not exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->execute([ADMIN_USERNAME]);
        if (!$stmt->fetch()) {
            $hash = password_hash(ADMIN_PASSWORD, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, 1)");
            $stmt->execute([ADMIN_USERNAME, $hash]);
        }
        
        // Create indexes
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_comments_file ON comments(file_path)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_comments_device ON comments(device_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_comments_user ON comments(user_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_permissions_user ON permissions(user_id)");
    }
}

// User operations
class UserModel {
    public static function register(string $username, string $password): array {
        $username = trim($username);
        
        if (strlen($username) < 3) {
            return ['success' => false, 'error' => 'Tên đăng nhập phải có ít nhất 3 ký tự'];
        }
        
        if (strlen($password) < 4) {
            return ['success' => false, 'error' => 'Mật khẩu phải có ít nhất 4 ký tự'];
        }
        
        $pdo = Database::getConnection();
        
        // Check if username exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->execute([$username]);
        if ($stmt->fetch()) {
            return ['success' => false, 'error' => 'Tên đăng nhập đã tồn tại'];
        }
        
        // Create user
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $deviceId = getDeviceId();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

        $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, device_id, ip_address, user_agent, last_login) VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)");
        $stmt->execute([$username, $hash, $deviceId, $ip, $ua]);
        
        $userId = (int)$pdo->lastInsertId();

        // Create personal folder and info file
        $userDir = USERS_DIR . '/' . $userId;
        if (!is_dir($userDir)) mkdir($userDir, 0777, true);
        
        self::syncUserInfo($userId);
        
        return [
            'success' => true,
            'user' => [
                'id' => $userId,
                'username' => $username,
                'is_admin' => 0
            ]
        ];
    }
    
    public static function login(string $username, string $password): array {
        $pdo = Database::getConnection();
        
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        
        if (!$user || !password_verify($password, $user['password_hash'])) {
            return ['success' => false, 'error' => 'Sai tên đăng nhập hoặc mật khẩu'];
        }

        // Update identity
        $userId = (int)$user['id'];
        $deviceId = getDeviceId();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        
        $stmt = $pdo->prepare("UPDATE users SET device_id = ?, ip_address = ?, user_agent = ?, last_login = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->execute([$deviceId, $ip, $ua, $userId]);
        
        self::syncUserInfo($userId);

        unset($user['password_hash']);
        $user['device_id'] = $deviceId;
        $user['ip_address'] = $ip;
        $user['user_agent'] = $ua;
        
        return ['success' => true, 'user' => $user];
    }

    /**
     * Sync user metadata to a file in their personal directory for easy admin viewing
     */
    public static function syncUserInfo(int $userId): void {
        $user = self::getById($userId);
        if (!$user) return;
        
        $userDir = USERS_DIR . '/' . $userId;
        if (!is_dir($userDir)) mkdir($userDir, 0777, true);
        
        $infoPath = $userDir . '/.user_info.json';
        file_put_contents($infoPath, json_encode($user, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
    
    public static function getById(int $id): ?array {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, username, is_admin, device_id, ip_address, user_agent, last_login, created_at FROM users WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }
    
    public static function getAll(): array {
        $pdo = Database::getConnection();
        return $pdo->query("SELECT id, username, is_admin, created_at FROM users ORDER BY created_at DESC")->fetchAll();
    }
}

// Permission operations
class PermissionModel {
    public static function grant(int $userId, string $filePattern, int $grantedBy): bool {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("INSERT OR REPLACE INTO permissions (user_id, file_pattern, granted_by) VALUES (?, ?, ?)");
        return $stmt->execute([$userId, $filePattern, $grantedBy]);
    }
    
    public static function revoke(int $userId, string $filePattern): bool {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("DELETE FROM permissions WHERE user_id = ? AND file_pattern = ?");
        return $stmt->execute([$userId, $filePattern]);
    }
    
    public static function hasAccess(int $userId, string $filePath): bool {
        // Admin has access to everything
        $user = UserModel::getById($userId);
        if ($user && $user['is_admin']) {
            return true;
        }
        
        $pdo = Database::getConnection();
        
        // Check exact match
        $stmt = $pdo->prepare("SELECT 1 FROM permissions WHERE user_id = ? AND file_pattern = ?");
        $stmt->execute([$userId, $filePath]);
        if ($stmt->fetch()) return true;
        
        // Check wildcard (e.g., "useronly/*")
        $stmt = $pdo->prepare("SELECT file_pattern FROM permissions WHERE user_id = ?");
        $stmt->execute([$userId]);
        while ($row = $stmt->fetch()) {
            $pattern = str_replace('*', '.*', preg_quote($row['file_pattern'], '/'));
            if (preg_match('/^' . $pattern . '$/', $filePath)) {
                return true;
            }
        }
        
        return false;
    }
    
    public static function getUserPermissions(int $userId): array {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM permissions WHERE user_id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }
}

// Comment operations
class CommentModel {
    public static function add(string $filePath, ?string $deviceId, ?int $userId, string $selectedText, string $comment, int $startOffset, int $endOffset): array {
        $pdo = Database::getConnection();
        
        $stmt = $pdo->prepare("
            INSERT INTO comments (file_path, device_id, user_id, selected_text, comment, start_offset, end_offset)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$filePath, $deviceId, $userId, $selectedText, $comment, $startOffset, $endOffset]);
        
        return [
            'success' => true,
            'id' => $pdo->lastInsertId()
        ];
    }
    
    public static function getByFile(string $filePath, ?string $deviceId = null, ?int $userId = null, bool $isAdmin = false): array {
        $pdo = Database::getConnection();
        
        if ($isAdmin) {
            // Admin sees all comments
            $stmt = $pdo->prepare("
                SELECT c.*, u.username 
                FROM comments c 
                LEFT JOIN users u ON c.user_id = u.id 
                WHERE c.file_path = ?
                ORDER BY c.start_offset
            ");
            $stmt->execute([$filePath]);
        } else {
            // User sees only their own comments (by userId or deviceId)
            $stmt = $pdo->prepare("
                SELECT c.*, u.username 
                FROM comments c 
                LEFT JOIN users u ON c.user_id = u.id 
                WHERE c.file_path = ? AND (c.user_id = ? OR c.device_id = ?)
                ORDER BY c.start_offset
            ");
            $stmt->execute([$filePath, $userId, $deviceId]);
        }
        
        return $stmt->fetchAll();
    }
    
    public static function update(int $id, string $comment, ?string $deviceId, ?int $userId, bool $isAdmin): array {
        $pdo = Database::getConnection();
        
        // Check ownership
        $stmt = $pdo->prepare("SELECT * FROM comments WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        
        if (!$existing) {
            return ['success' => false, 'error' => 'Comment không tồn tại'];
        }
        
        if (!$isAdmin && $existing['user_id'] !== $userId && $existing['device_id'] !== $deviceId) {
            return ['success' => false, 'error' => 'Không có quyền sửa comment này'];
        }
        
        $stmt = $pdo->prepare("UPDATE comments SET comment = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->execute([$comment, $id]);
        
        return ['success' => true];
    }
    
    public static function delete(int $id, ?string $deviceId, ?int $userId, bool $isAdmin): array {
        $pdo = Database::getConnection();
        
        // Check ownership
        $stmt = $pdo->prepare("SELECT * FROM comments WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        
        if (!$existing) {
            return ['success' => false, 'error' => 'Comment không tồn tại'];
        }
        
        if (!$isAdmin && $existing['user_id'] !== $userId && $existing['device_id'] !== $deviceId) {
            return ['success' => false, 'error' => 'Không có quyền xóa comment này'];
        }
        
        $stmt = $pdo->prepare("DELETE FROM comments WHERE id = ?");
        $stmt->execute([$id]);
        
        return ['success' => true];
    }
}
