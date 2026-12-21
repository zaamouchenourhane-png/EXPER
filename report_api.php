<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'db.php';
require_once 'lib.php';

/*
 * Public "Signaler cette annonce" endpoint. No account needed.
 * Anti-abuse: honeypot field, minimum fill time, per-IP rate limits,
 * one report per announcement per IP per 24 h, length limits, and only
 * publicly visible announcements can be reported.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    exp_json('error', 'Invalid request method.', ['code' => 'method'], 405);
}

const REPORT_REASONS = ['false_info', 'fraud', 'expired', 'inappropriate', 'other'];

$section     = $_POST['section'] ?? '';
$postId      = filter_var($_POST['post_id'] ?? '', FILTER_VALIDATE_INT);
$reason      = $_POST['reason'] ?? '';
$description = trim((string) ($_POST['description'] ?? ''));
$email       = trim((string) ($_POST['email'] ?? ''));

// 1. Bots: the hidden "website" field must stay empty
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    exp_json('success', 'OK', ['code' => 'ok']);   // pretend success, save nothing
}

// 2. Bots: a human needs more than 3 seconds to fill the form
$openedAt = (int) ($_POST['opened_at'] ?? 0);
if ($openedAt > 0 && (time() - intdiv($openedAt, 1000)) < 3) {
    exp_json('error', 'Too fast.', ['code' => 'too_fast'], 429);
}

// 3. Validation
if (!isset(EXP_SECTIONS[$section]) || !$postId || $postId < 1) {
    exp_json('error', 'Unknown announcement.', ['code' => 'invalid'], 422);
}
if (!in_array($reason, REPORT_REASONS, true)) {
    exp_json('error', 'Invalid reason.', ['code' => 'invalid_reason'], 422);
}
$length = mb_strlen($description);
if ($length < 10 || $length > 1000) {
    exp_json('error', 'Description must contain 10 to 1000 characters.', ['code' => 'invalid_description'], 422);
}
if ($email !== '' && (strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
    exp_json('error', 'Invalid email.', ['code' => 'invalid_email'], 422);
}

try {
    $table = EXP_SECTIONS[$section];

    // 4. The announcement must exist and be public
    $check = $pdo->prepare("SELECT p.id FROM `$table` p WHERE p.id = :id AND " . exp_public_condition('p'));
    $check->execute([':id' => $postId, ':today' => exp_today()]);

    if (!$check->fetch()) {
        exp_json('error', 'This announcement is not available.', ['code' => 'not_found'], 404);
    }

    // 5. Rate limiting (per anonymous IP hash)
    $ip = exp_ip_hash();

    $same = $pdo->prepare(
        "SELECT COUNT(*) FROM reports
         WHERE ip_hash = ? AND section = ? AND post_id = ? AND created_at > (NOW() - INTERVAL 24 HOUR)"
    );
    $same->execute([$ip, $section, $postId]);

    if ((int) $same->fetchColumn() > 0) {
        exp_json('error', 'Already reported.', ['code' => 'duplicate'], 429);
    }

    $hour = $pdo->prepare("SELECT COUNT(*) FROM reports WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 1 HOUR)");
    $hour->execute([$ip]);

    $day = $pdo->prepare("SELECT COUNT(*) FROM reports WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 24 HOUR)");
    $day->execute([$ip]);

    if ((int) $hour->fetchColumn() >= 5 || (int) $day->fetchColumn() >= 15) {
        exp_json('error', 'Too many reports.', ['code' => 'rate_limited'], 429);
    }

    // 6. Save
    $insert = $pdo->prepare(
        "INSERT INTO reports (section, post_id, reason, description, reporter_email, ip_hash)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $insert->execute([$section, $postId, $reason, $description, $email !== '' ? $email : null, $ip]);

    exp_json('success', 'Report saved.', ['code' => 'ok', 'id' => (int) $pdo->lastInsertId()]);

} catch (Throwable $e) {
    error_log('Experlunte report error: ' . $e->getMessage());
    exp_json('error', 'Could not save the report.', ['code' => 'server'], 500);
}
