<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

try {
    $pdo->exec("
        INSERT INTO site_stats (stat_key, stat_value)
        VALUES ('visits_total', 1)
        ON DUPLICATE KEY UPDATE stat_value = stat_value + 1
    ");

    $visits = (int) $pdo->query("SELECT stat_value FROM site_stats WHERE stat_key = 'visits_total'")->fetchColumn();

    echo json_encode(['status' => 'success', 'visits' => $visits]);

} catch (Throwable $e) {
    error_log('Experlunte visit error: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'Could not save the visit.']);
}
?>