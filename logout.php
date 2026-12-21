<?php
require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $admin = current_admin();
    if ($admin) {
        log_action((int) $admin['id'], 'logout');
    }
    $_SESSION = [];
    session_destroy();
}

redirect('login.php');
