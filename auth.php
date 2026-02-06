<?php
/**
 * Authentication API
 */

require_once __DIR__ . '/database.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'register':
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        
        $result = UserModel::register($username, $password);
        
        if ($result['success']) {
            $_SESSION['user'] = $result['user'];
        }
        
        jsonResponse($result);
        break;
        
    case 'login':
        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';
        
        $result = UserModel::login($username, $password);
        
        if ($result['success']) {
            $_SESSION['user'] = $result['user'];
        }
        
        jsonResponse($result);
        break;
        
    case 'logout':
        unset($_SESSION['user']);
        session_destroy();
        jsonResponse(['success' => true]);
        break;
        
    case 'status':
        $user = getCurrentUser();
        $deviceId = getDeviceId();
        
        jsonResponse([
            'loggedIn' => $user !== null,
            'user' => $user,
            'deviceId' => $deviceId,
            'isAdmin' => isAdmin()
        ]);
        break;
        
    case 'users':
        // Admin only - list all users
        if (!isAdmin()) {
            jsonResponse(['success' => false, 'error' => 'Không có quyền'], 403);
        }
        $users = UserModel::getAll();
        foreach ($users as &$user) {
            $user['has_access'] = PermissionModel::hasAccess((int)$user['id'], 'useronly/*');
        }
        jsonResponse(['success' => true, 'users' => $users]);
        break;
        
    case 'grant_permission':
        // Admin only - grant permission to user
        if (!isAdmin()) {
            jsonResponse(['success' => false, 'error' => 'Không có quyền'], 403);
        }
        
        $userId = (int)($_POST['user_id'] ?? 0);
        $filePattern = $_POST['file_pattern'] ?? '';
        
        if (!$userId || !$filePattern) {
            jsonResponse(['success' => false, 'error' => 'Thiếu thông tin'], 400);
        }
        
        $success = PermissionModel::grant($userId, $filePattern, getCurrentUser()['id']);
        jsonResponse(['success' => $success]);
        break;
        
    case 'revoke_permission':
        // Admin only - revoke permission from user
        if (!isAdmin()) {
            jsonResponse(['success' => false, 'error' => 'Không có quyền'], 403);
        }
        
        $userId = (int)($_POST['user_id'] ?? 0);
        $filePattern = $_POST['file_pattern'] ?? '';
        
        $success = PermissionModel::revoke($userId, $filePattern);
        jsonResponse(['success' => $success]);
        break;
        
    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}
