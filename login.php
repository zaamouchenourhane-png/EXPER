<?php
require_once __DIR__ . '/_bootstrap.php';

if (current_admin()) {
    redirect('index.php');
}

const MAX_FAILED_LOGINS = 5;     // per 15 minutes, per IP and per username

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_verify();

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ipHash   = exp_ip_hash();

    // Brute-force protection
    $count = $pdo->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE attempted_at > (NOW() - INTERVAL 15 MINUTE) AND (ip_hash = ? OR username = ?)'
    );
    $count->execute([$ipHash, mb_substr($username, 0, 50)]);

    if ((int) $count->fetchColumn() >= MAX_FAILED_LOGINS) {

        $error = 'Trop de tentatives. Réessayez dans 15 minutes.';

    } else {

        $stmt = $pdo->prepare('SELECT id, password_hash FROM admin_users WHERE username = ? AND is_active = 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        // Always run password_verify (same timing whether or not the user exists)
        $hash  = $row['password_hash'] ?? '$2y$10$usesomesillystringforsaltandthenhashyoursecretpasswordtext';
        $valid = password_verify($password, $hash) && $row;

        if ($valid) {

            session_regenerate_id(true);

            $_SESSION['admin_id']      = (int) $row['id'];
            $_SESSION['last_activity'] = time();
            $_SESSION['ua']            = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
            unset($_SESSION['csrf']);

            if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                $pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
            }

            $pdo->prepare('UPDATE admin_users SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);
            $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = ? OR username = ?')->execute([$ipHash, $username]);

            log_action((int) $row['id'], 'login');

            redirect('index.php');
        }

        $pdo->prepare('INSERT INTO login_attempts (ip_hash, username) VALUES (?, ?)')
            ->execute([$ipHash, mb_substr($username, 0, 50)]);

        $error = 'Identifiant ou mot de passe incorrect.';
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Connexion administrateur - Experlunte</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="admin.css">
</head>
<body class="login-page">
    <form class="login-card" method="post" autocomplete="off">
        <img src="../logo.png" alt="" class="login-logo">
        <h1>Espace administrateur</h1>
        <p class="muted">Accès réservé à l'administration d'Experlunte.</p>

        <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

        <?= csrf_field() ?>

        <label for="username">Identifiant</label>
        <input type="text" id="username" name="username" required maxlength="50" autofocus autocomplete="username">

        <label for="password">Mot de passe</label>
        <input type="password" id="password" name="password" required autocomplete="current-password">

        <button type="submit" class="btn btn-primary btn-block">Se connecter</button>
    </form>
</body>
</html>
