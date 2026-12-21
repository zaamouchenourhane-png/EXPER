<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'db.php';

try {
    $opportunities = $pdo->query("SELECT * FROM opportunities ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $volunteers = $pdo->query("SELECT * FROM volunteers ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $events = $pdo->query("SELECT * FROM events ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

    // Internships: if the table does not exist yet, the rest of the site keeps working
    try {
        $internships = $pdo->query("SELECT * FROM internships ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $internships = [];
    }

    // Platform counters stored in the database
    $total  = count($opportunities) + count($volunteers) + count($events) + count($internships);

    try {
        $rows = $pdo->query("SELECT stat_key, stat_value FROM site_stats")->fetchAll(PDO::FETCH_KEY_PAIR);

        if (isset($rows['people_total'])) {
            $total = max((int) $rows['people_total'], $total);
        }
    } catch (Exception $e) {
        // site_stats table not created yet: use the number of posts
    }

    echo json_encode([
        'status' => 'success',
        'opportunities' => $opportunities,
        'volunteers' => $volunteers,
        'events' => $events,
        'internships' => $internships,
        'stats' => ['total' => $total]
    ]);
} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
?>