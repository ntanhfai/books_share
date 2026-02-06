<?php
/**
 * Comments API
 */

require_once __DIR__ . '/database.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$deviceId = getDeviceId();
$user = getCurrentUser();
$userId = $user['id'] ?? null;
$isAdmin = isAdmin();

switch ($action) {
    case 'list':
        $filePath = $_GET['file'] ?? '';
        
        if (!$filePath) {
            jsonResponse(['success' => false, 'error' => 'Thiếu tên file'], 400);
        }
        
        $comments = CommentModel::getByFile($filePath, $deviceId, $userId, $isAdmin);
        jsonResponse(['success' => true, 'comments' => $comments]);
        break;
        
    case 'add':
        $filePath = $_POST['file'] ?? '';
        $selectedText = $_POST['selected_text'] ?? '';
        $comment = $_POST['comment'] ?? '';
        $startOffset = (int)($_POST['start_offset'] ?? 0);
        $endOffset = (int)($_POST['end_offset'] ?? 0);
        
        if (!$filePath || !$selectedText || !$comment) {
            jsonResponse(['success' => false, 'error' => 'Thiếu thông tin'], 400);
        }
        
        $result = CommentModel::add($filePath, $deviceId, $userId, $selectedText, $comment, $startOffset, $endOffset);
        jsonResponse($result);
        break;
        
    case 'edit':
        $id = (int)($_POST['id'] ?? 0);
        $comment = $_POST['comment'] ?? '';
        
        if (!$id || !$comment) {
            jsonResponse(['success' => false, 'error' => 'Thiếu thông tin'], 400);
        }
        
        $result = CommentModel::update($id, $comment, $deviceId, $userId, $isAdmin);
        jsonResponse($result);
        break;
        
    case 'delete':
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        
        if (!$id) {
            jsonResponse(['success' => false, 'error' => 'Thiếu ID'], 400);
        }
        
        $result = CommentModel::delete($id, $deviceId, $userId, $isAdmin);
        jsonResponse($result);
        break;
        
    default:
        jsonResponse(['error' => 'Invalid action'], 400);
}
