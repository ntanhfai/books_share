<?php
// Test file to diagnose issues
error_reporting(E_ALL);
ini_set('display_errors', 1);

echo "Step 1: Starting\n";

try {
    require_once __DIR__ . '/database.php';
    echo "Step 2: Database loaded OK\n";
    
    $pdo = Database::getConnection();
    echo "Step 3: PDO connected OK\n";
    
    // Test file path
    $filepath = DATA_DIR . '/báo cáo 01.md';
    echo "Step 4: File path: $filepath\n";
    echo "Step 5: File exists: " . (file_exists($filepath) ? 'YES' : 'NO') . "\n";
    
    if (file_exists($filepath)) {
        $content = file_get_contents($filepath);
        echo "Step 6: Content length: " . strlen($content) . "\n";
    }
    
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    echo "TRACE: " . $e->getTraceAsString() . "\n";
}
