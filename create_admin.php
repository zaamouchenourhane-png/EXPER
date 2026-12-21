<?php
/*
 * Creates (or resets the password of) an administrator account.
 * Command line ONLY - it cannot be run from a browser.
 *
 *   php admin/create_admin.php <username> <email>
 *   (the password is asked interactively, or read from ADMIN_PASSWORD)
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../db.php';

$username = $argv[1] ?? '';
$email    = $argv[2] ?? '';

if ($username === '' || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Usage: php admin/create_admin.php <username (3-50 chars)> <email>\n");
    exit(1);
}

$password = getenv('ADMIN_PASSWORD');

if ($password === false || $password === '') {
    fwrite(STDOUT, 'Password (min 12 characters): ');
    @system('stty -echo 2>/dev/null');
    $password = trim((string) fgets(STDIN));
    @system('stty echo 2>/dev/null');
    fwrite(STDOUT, "\n");
}

if (mb_strlen($password) < 12) {
    fwrite(STDERR, "The password must contain at least 12 characters.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);

$exists = $pdo->prepare('SELECT id FROM admin_users WHERE username = ?');
$exists->execute([$username]);

if ($exists->fetch()) {
    $pdo->prepare('UPDATE admin_users SET password_hash = ?, email = ?, is_active = 1 WHERE username = ?')
        ->execute([$hash, $email, $username]);
    echo "Administrator '$username' updated.\n";
} else {
    $pdo->prepare('INSERT INTO admin_users (username, email, password_hash) VALUES (?, ?, ?)')
        ->execute([$username, $email, $hash]);
    echo "Administrator '$username' created.\n";
}
