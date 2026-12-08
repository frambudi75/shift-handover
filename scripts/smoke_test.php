<?php
// scripts/smoke_test.php - Environment & Hosting Compatibility Check (Docker, cPanel, aaPanel, DirectAdmin)
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$root = dirname(__DIR__);
echo "=== OMIT Shift Handover — Environment & Smoke Check ===\n";
echo "PHP Version : " . PHP_VERSION . (version_compare(PHP_VERSION, '8.1.0', '>=') ? " [OK]\n" : " [FAIL: butuh PHP >= 8.1]\n");

$requiredExts = ['pdo_mysql', 'gd', 'zip', 'mbstring', 'openssl', 'fileinfo'];
$optionalExts = ['redis', 'ldap', 'curl', 'exif'];

foreach ($requiredExts as $ext) {
    echo sprintf("Ext %-10s: %s\n", $ext, extension_loaded($ext) ? 'OK' : 'MISSING (REQUIRED)');
}
foreach ($optionalExts as $ext) {
    echo sprintf("Opt %-10s: %s\n", $ext, extension_loaded($ext) ? 'OK' : 'Not installed (optional)');
}

$writableDirs = [
    $root . '/uploads',
    $root . '/storage/backups',
];
foreach ($writableDirs as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $ok = is_dir($dir) && is_writable($dir);
    echo sprintf("Dir %-18s: %s\n", str_replace($root . '/', '', $dir), $ok ? 'WRITABLE' : 'NOT WRITABLE');
}

require_once $root . '/config/app.php';
require_once $root . '/config/database.php';

try {
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "Database    : OK (" . count($tables) . " tables)\n";
} catch (Throwable $e) {
    echo "Database    : FAIL (" . $e->getMessage() . ")\n";
    exit(1);
}

echo "Redis Cache : " . (OmitCache::isRedisActive() ? "ACTIVE\n" : "FALLBACK (In-Memory / No Redis)\n");
echo "Session Hdl : " . ini_get('session.save_handler') . "\n";
echo "========================================================\n";
