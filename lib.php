<?php
/* =========================================
   Experlunte - shared helpers (public + admin)
   ========================================= */

date_default_timezone_set('Africa/Algiers');

const EXP_SECTIONS = [
    'opportunity' => 'opportunities',
    'volunteer'   => 'volunteers',
    'event'       => 'events',
    'internship'  => 'internships',
];

const EXP_STATUSES = ['pending', 'approved', 'rejected', 'expired', 'suspended'];

function exp_today(): string
{
    return date('Y-m-d');
}

/*
 * EXPIRATION (backend + database).
 * Every approved announcement whose expiration date is before today becomes
 * "expired" in the database. Called on every public listing and every admin
 * page load; sql/002_optional_expiry_event.sql can also run it hourly inside
 * MySQL. The public queries ALSO filter on expires_at, so an expired
 * announcement can never be shown even if this UPDATE has not run yet.
 */
function exp_expire_announcements(PDO $pdo): int
{
    $total = 0;

    foreach (EXP_SECTIONS as $table) {
        $stmt = $pdo->prepare(
            "UPDATE `$table` SET status = 'expired'
             WHERE status = 'approved' AND expires_at IS NOT NULL AND expires_at < ?"
        );
        $stmt->execute([exp_today()]);
        $total += $stmt->rowCount();
    }

    return $total;
}

/* WHERE fragment: what a public visitor is allowed to see */
function exp_public_condition(string $alias = 'p'): string
{
    return "$alias.status = 'approved' AND ($alias.expires_at IS NULL OR $alias.expires_at >= :today)";
}

/* Anonymous but stable identifier used only for rate limiting */
function exp_ip_hash(): string
{
    $salt = getenv('IP_HASH_SALT') ?: 'experlunte-default-salt-change-me';
    return hash('sha256', $salt . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
}

function exp_json(string $status, string $message, array $extra = [], int $httpCode = 200): void
{
    http_response_code($httpCode);
    echo json_encode(array_merge(['status' => $status, 'message' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function exp_valid_date(string $value): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value;
}
