<?php
require_once __DIR__ . '/database.php';
try {
    $pdo = Database::getConnection();
    $users = $pdo->query("SELECT id, username, is_admin FROM users")->fetchAll();
    echo "Users found: " . count($users) . "\n";
    foreach ($users as $u) {
        echo "ID: {$u['id']}, Username: {$u['username']}, Admin: {$u['is_admin']}\n";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
