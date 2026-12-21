<?php
/* =========================================
   Experlunte admin - session, security, helpers
   ========================================= */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../lib.php';

/* ---- Security headers ---- */
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:; script-src 'self'; frame-ancestors 'none'; form-action 'self'");

/* ---- Secure session ---- */
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

session_name('EXPADMINSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

const ADMIN_IDLE_SECONDS = 1800;   // 30 minutes of inactivity logs the admin out

/* ---- Output / labels ---- */
function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

const STATUS_LABELS = [
    'pending'   => 'En attente',
    'approved'  => 'Approuvée',
    'rejected'  => 'Rejetée',
    'expired'   => 'Expirée',
    'suspended' => 'Suspendue',
];

const SECTION_LABELS = [
    'opportunity' => 'Bénévolat',
    'volunteer'   => 'Bénévole',
    'event'       => 'Événement',
    'internship'  => 'Stage',
];

const REASON_LABELS = [
    'false_info'    => 'Information fausse ou trompeuse',
    'fraud'         => 'Annonce suspecte ou frauduleuse',
    'expired'       => 'Opportunité expirée',
    'inappropriate' => 'Contenu inapproprié',
    'other'         => 'Autre',
];

/* ---- CSRF ---- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $sent = $_POST['csrf'] ?? '';

    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);
        exit('Invalid security token. Reload the page and try again.');
    }
}

/* ---- Flash messages ---- */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/* ---- Authentication ---- */
function current_admin(): ?array
{
    static $cache = false;

    if ($cache !== false) {
        return $cache;
    }

    global $pdo;

    $cache = null;

    if (empty($_SESSION['admin_id'])) {
        return null;
    }

    // idle timeout + session bound to the browser it was created in
    $ua = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');

    if ((time() - ($_SESSION['last_activity'] ?? 0)) > ADMIN_IDLE_SECONDS
        || !hash_equals($_SESSION['ua'] ?? '', $ua)) {
        $_SESSION = [];
        session_destroy();
        return null;
    }

    $stmt = $pdo->prepare('SELECT id, username, email FROM admin_users WHERE id = ? AND is_active = 1');
    $stmt->execute([(int) $_SESSION['admin_id']]);
    $admin = $stmt->fetch();

    if (!$admin) {
        $_SESSION = [];
        session_destroy();
        return null;
    }

    $_SESSION['last_activity'] = time();
    $cache = $admin;

    return $cache;
}

/* Backend authorization: every admin page and action starts with this */
function require_admin(): array
{
    $admin = current_admin();

    if (!$admin) {
        redirect('login.php');
    }

    return $admin;
}

/* ---- Activity log ---- */
function log_action(?int $adminId, string $action, ?string $targetType = null, ?int $targetId = null, ?string $details = null): void
{
    global $pdo;

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_logs (admin_id, action, target_type, target_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $adminId, $action, $targetType, $targetId,
            $details !== null ? mb_substr($details, 0, 500) : null,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('Experlunte admin log error: ' . $e->getMessage());
    }
}
