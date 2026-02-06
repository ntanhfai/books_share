<?php
// Debug what view.php receives
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/database.php';

echo "<h1>Debug View.php Parameters</h1>";
echo "<h2>Raw GET parameters:</h2>";
echo "<pre>" . print_r($_GET, true) . "</pre>";

$filename = $_GET['file'] ?? 'NOT SET';
echo "<h2>Filename received: </h2>";
echo "<p>Raw: " . $filename . "</p>";
echo "<p>Decoded: " . urldecode($filename) . "</p>";

// Check if file exists
$filepath = DATA_DIR . DIRECTORY_SEPARATOR . $filename;
echo "<h2>File check:</h2>";
echo "<p>Full path: " . $filepath . "</p>";
echo "<p>Exists: " . (file_exists($filepath) ? 'YES' : 'NO') . "</p>";

// Check with decoded
$filepath2 = DATA_DIR . DIRECTORY_SEPARATOR . urldecode($filename);
echo "<p>Decoded path: " . $filepath2 . "</p>";
echo "<p>Decoded exists: " . (file_exists($filepath2) ? 'YES' : 'NO') . "</p>";

// Test rawurlencode output
echo "<h2>For JavaScript fetch:</h2>";
echo "<p>rawurlencode: " . rawurlencode($filename) . "</p>";
