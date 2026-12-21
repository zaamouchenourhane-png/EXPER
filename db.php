<?php
/*
 * Database connection.
 * Settings come from environment variables; the defaults below are the
 * original local XAMPP values so the site keeps working without any setup.
 *   DB_HOST, DB_NAME, DB_USER, DB_PASS
 * An optional config.local.php (not shared / not committed) may also define
 * them with putenv() - see README_ADMIN.md.
 */
if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

$host     = getenv('DB_HOST') ?: 'localhost';
$dbname   = getenv('DB_NAME') ?: 'experlunte_db';
$username = getenv('DB_USER') !== false ? getenv('DB_USER') : 'root';
$password = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,   // real prepared statements (SQL injection protection)
    ]);
} catch (PDOException $e) {
    error_log('Experlunte DB connection error: ' . $e->getMessage());
    if (php_sapi_name() !== 'cli') {
        http_response_code(500);
    }
    echo json_encode(['status' => 'error', 'message' => 'Database connection error']);
    exit;
}