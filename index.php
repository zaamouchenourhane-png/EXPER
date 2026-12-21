<?php
require_once __DIR__ . '/_bootstrap.php';

$admin   = require_admin();
$adminId = (int) $admin['id'];

exp_expire_announcements($pdo);   // keeps statuses up to date whenever the admin works
$today = exp_today();

/* =========================================
   Helpers
   ========================================= */

function ann_union(): string
{
    $parts = [];
    foreach (EXP_SECTIONS as $section => $table) {
        $event = $section === 'event' ? 'p.event_date' : 'NULL';
        $parts[] = "SELECT '$section' AS section, p.id, p.title, p.wilaya, p.field, p.description, p.contact,
                           p.image, p.status, p.expires_at, p.created_at, $event AS event_date, p.organization_id
                    FROM `$table` p";
    }
    return implode(' UNION ALL ', $parts);
}

function find_post(PDO $pdo, string $section, int $id): ?array
{
    if (!isset(EXP_SECTIONS[$section])) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM `' . EXP_SECTIONS[$section] . '` WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function delete_post(PDO $pdo, string $section, int $id): bool
{
    $post = find_post($pdo, $section, $id);
    if (!$post) {
        return false;
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM reports WHERE section = ? AND post_id = ?')->execute([$section, $id]);
        $pdo->prepare('DELETE FROM `' . EXP_SECTIONS[$section] . '` WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    if (!empty($post['image'])) {
        $file = __DIR__ . '/../uploads/' . basename($post['image']);
        if (is_file($file)) {
            @unlink($file);
        }
    }
    return true;
}

function status_pill(string $status): string
{
    return '<span class="pill pill-' . h($status) . '">' . h(STATUS_LABELS[$status] ?? $status) . '</span>';
}

function org_pill(string $status): string
{
    $labels = ['pending' => 'En attente', 'verified' => 'Vérifié', 'rejected' => 'Rejeté'];
    return '<span class="pill pill-org-' . h($status) . '">' . h($labels[$status] ?? $status) . '</span>';
}

function fmt_date(?string $value): string
{
    return $value ? date('d/m/Y', strtotime($value)) : '—';
}

function fmt_datetime(?string $value): string
{
    return $value ? date('d/m/Y H:i', strtotime($value)) : '—';
}

function days_left(?string $expires): ?int
{
    if (!$expires) {
        return null;
    }
    return (int) floor((strtotime($expires) - strtotime(exp_today())) / 86400);
}

function self_url(): string
{
    $page  = $_GET['page'] ?? 'dashboard';
    $query = $_GET;
    unset($query['page']);
    return 'index.php?' . http_build_query(['page' => $page] + $query);
}

function safe_back(?string $url): string
{
    return ($url !== null && preg_match('/^index\.php(\?[A-Za-z0-9_=&%.:+-]*)?$/', $url)) ? $url : 'index.php';
}

function post_form(string $action, array $fields, string $label, string $class = 'btn btn-sm', string $confirm = ''): string
{
    $html = '<form method="post" class="inline-form"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>'
        . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="back" value="' . h(self_url()) . '">';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . h($name) . '" value="' . h($value) . '">';
    }
    return $html . '<button type="submit" class="' . h($class) . '">' . h($label) . '</button></form>';
}

/* =========================================
   POST actions (all protected by CSRF + admin session)
   ========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_verify();

    $action  = $_POST['action'] ?? '';
    $back    = safe_back($_POST['back'] ?? null);
    $section = (string) ($_POST['section'] ?? '');
    $postId  = (int) ($_POST['id'] ?? 0);
    $label   = (SECTION_LABELS[$section] ?? '') . ' #' . $postId;

    try {
        switch ($action) {

            /* ---- announcements ---- */
            case 'ann_status':
                $status = (string) ($_POST['status'] ?? '');
                $post   = find_post($pdo, $section, $postId);

                if (!$post || !in_array($status, EXP_STATUSES, true)) {
                    flash('error', 'Annonce ou statut invalide.');
                    break;
                }
                if ($status === 'approved' && !empty($post['expires_at']) && $post['expires_at'] < $today) {
                    flash('error', "Impossible d'approuver : la date d'expiration est dépassée. Modifiez-la d'abord.");
                    break;
                }

                $pdo->prepare('UPDATE `' . EXP_SECTIONS[$section] . '` SET status = ?, reviewed_at = NOW(), reviewed_by = ? WHERE id = ?')
                    ->execute([$status, $adminId, $postId]);
                log_action($adminId, 'status_' . $status, $section, $postId, $post['title']);
                flash('success', "Statut mis à jour : « " . STATUS_LABELS[$status] . " ».");
                break;

            case 'ann_delete':
                $post = find_post($pdo, $section, $postId);
                if ($post && delete_post($pdo, $section, $postId)) {
                    log_action($adminId, 'delete', $section, $postId, $post['title']);
                    flash('success', 'Annonce supprimée.');
                } else {
                    flash('error', 'Annonce introuvable.');
                }
                $back = 'index.php?page=announcements';
                break;

            case 'ann_save':
                $post = find_post($pdo, $section, $postId);
                if (!$post) {
                    flash('error', 'Annonce introuvable.');
                    break;
                }

                $title   = trim((string) ($_POST['title'] ?? ''));
                $wilaya  = trim((string) ($_POST['wilaya'] ?? ''));
                $field   = trim((string) ($_POST['field'] ?? ''));
                $desc    = trim((string) ($_POST['description'] ?? ''));
                $contact = trim((string) ($_POST['contact'] ?? ''));
                $expires = trim((string) ($_POST['expires_at'] ?? ''));
                $status  = (string) ($_POST['status'] ?? $post['status']);
                $orgId   = (int) ($_POST['organization_id'] ?? 0);
                $evDate  = trim((string) ($_POST['event_date'] ?? ''));

                $errors = [];
                if ($title === '' || mb_strlen($title) > 255)  { $errors[] = 'Titre invalide.'; }
                if ($wilaya === '' || mb_strlen($wilaya) > 100) { $errors[] = 'Wilaya invalide.'; }
                if ($field === '' || mb_strlen($field) > 150)   { $errors[] = 'Domaine invalide.'; }
                if ($desc === '' || mb_strlen($desc) > 5000)    { $errors[] = 'Description invalide.'; }
                if ($contact === '' || mb_strlen($contact) > 150) { $errors[] = 'Contact invalide.'; }
                if (!exp_valid_date($expires))                  { $errors[] = "Date d'expiration invalide."; }
                if (!in_array($status, EXP_STATUSES, true))     { $errors[] = 'Statut invalide.'; }
                if ($section === 'event' && !exp_valid_date($evDate)) { $errors[] = "Date de l'événement invalide."; }
                if ($status === 'approved' && exp_valid_date($expires) && $expires < $today) {
                    $errors[] = "Une annonce approuvée doit avoir une date d'expiration future.";
                }
                if ($orgId > 0) {
                    $o = $pdo->prepare('SELECT id FROM organizations WHERE id = ?');
                    $o->execute([$orgId]);
                    if (!$o->fetch()) { $errors[] = 'Organisation introuvable.'; }
                }

                if ($errors) {
                    flash('error', implode(' ', $errors));
                    break;
                }

                $textChanged = $title !== $post['title'] || $field !== $post['field'] || $desc !== $post['description'];

                $sets   = ['title = ?', 'wilaya = ?', 'field = ?', 'description = ?', 'contact = ?', 'expires_at = ?',
                           'status = ?', 'organization_id = ?', 'reviewed_at = NOW()', 'reviewed_by = ?'];
                $params = [$title, $wilaya, $field, $desc, $contact, $expires, $status, $orgId > 0 ? $orgId : null, $adminId];

                if ($section === 'event') {
                    $sets[]   = 'event_date = ?';
                    $params[] = $evDate;
                }
                if ($textChanged) {
                    $sets[] = 'translations = NULL';   // stored translations are outdated: the site re-translates live
                }
                $params[] = $postId;

                $pdo->prepare('UPDATE `' . EXP_SECTIONS[$section] . '` SET ' . implode(', ', $sets) . ' WHERE id = ?')
                    ->execute($params);
                log_action($adminId, 'edit', $section, $postId, $title);
                flash('success', 'Annonce modifiée.');
                $back = 'index.php?page=announcements';
                break;

            /* ---- organisations ---- */
            case 'org_verify':
            case 'org_reject':
            case 'org_pending':
                $orgId  = (int) ($_POST['id'] ?? 0);
                $note   = mb_substr(trim((string) ($_POST['admin_note'] ?? '')), 0, 500);
                $map    = ['org_verify' => 'verified', 'org_reject' => 'rejected', 'org_pending' => 'pending'];
                $status = $map[$action];

                $exists = $pdo->prepare('SELECT name FROM organizations WHERE id = ?');
                $exists->execute([$orgId]);
                $org = $exists->fetch();

                if (!$org) {
                    flash('error', 'Organisation introuvable.');
                    break;
                }

                $pdo->prepare(
                    'UPDATE organizations SET status = ?, admin_note = ?, reviewed_by = ?, verified_at = ' .
                    ($status === 'verified' ? 'NOW()' : 'NULL') . ' WHERE id = ?'
                )->execute([$status, $note !== '' ? $note : null, $adminId, $orgId]);

                log_action($adminId, 'org_' . $status, 'organization', $orgId, $org['name']);
                flash('success', "Organisation « {$org['name']} » : " . ['verified' => 'vérifiée', 'rejected' => 'rejetée', 'pending' => 'remise en attente'][$status] . '.');
                break;

            /* ---- reports ---- */
            case 'rep_reviewed':
            case 'rep_dismiss':
                $repId  = (int) ($_POST['id'] ?? 0);
                $status = $action === 'rep_reviewed' ? 'reviewed' : 'dismissed';
                $upd = $pdo->prepare('UPDATE reports SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?');
                $upd->execute([$status, $adminId, $repId]);
                log_action($adminId, 'report_' . $status, 'report', $repId);
                flash('success', $status === 'reviewed' ? 'Signalement marqué comme traité.' : 'Signalement rejeté.');
                break;

            case 'rep_suspend':
            case 'rep_delete_post':
                $repId = (int) ($_POST['id'] ?? 0);
                $rep   = $pdo->prepare('SELECT section, post_id FROM reports WHERE id = ?');
                $rep->execute([$repId]);
                $r = $rep->fetch();

                if (!$r) {
                    flash('error', 'Signalement introuvable.');
                    break;
                }
                $post = find_post($pdo, $r['section'], (int) $r['post_id']);

                if ($action === 'rep_suspend' && $post) {
                    $pdo->prepare('UPDATE `' . EXP_SECTIONS[$r['section']] . "` SET status = 'suspended', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                        ->execute([$adminId, $r['post_id']]);
                    $pdo->prepare("UPDATE reports SET status = 'reviewed', reviewed_by = ?, reviewed_at = NOW() WHERE section = ? AND post_id = ? AND status = 'new'")
                        ->execute([$adminId, $r['section'], $r['post_id']]);
                    log_action($adminId, 'status_suspended', $r['section'], (int) $r['post_id'], $post['title']);
                    flash('success', 'Annonce suspendue et signalements traités.');
                } elseif ($action === 'rep_delete_post' && $post) {
                    delete_post($pdo, $r['section'], (int) $r['post_id']);
                    log_action($adminId, 'delete', $r['section'], (int) $r['post_id'], $post['title']);
                    flash('success', 'Annonce supprimée (ses signalements aussi).');
                } else {
                    flash('error', 'Annonce introuvable.');
                }
                break;

            default:
                flash('error', 'Action inconnue.');
        }
    } catch (Throwable $e) {
        error_log('Experlunte admin action error: ' . $e->getMessage());
        flash('error', 'Erreur serveur : action non effectuée.');
    }

    redirect($back);
}

/* =========================================
   Page routing + sidebar counters
   ========================================= */

$page  = $_GET['page'] ?? 'dashboard';
$pages = ['dashboard' => 'Tableau de bord', 'announcements' => 'Annonces', 'organizations' => 'Organisations',
          'reports' => 'Signalements', 'logs' => "Journal d'activité"];

if (!isset($pages[$page])) {
    $page = 'dashboard';
}

$union = ann_union();

$navCounts = [
    'announcements' => (int) $pdo->query("SELECT COUNT(*) FROM ($union) x WHERE status = 'pending'")->fetchColumn(),
    'organizations' => (int) $pdo->query("SELECT COUNT(*) FROM organizations WHERE status = 'pending'")->fetchColumn(),
    'reports'       => (int) $pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'new'")->fetchColumn(),
];

$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);

$perPage = 20;
$pageNum = max(1, (int) ($_GET['p'] ?? 1));

function pager(int $total, int $perPage, int $pageNum): string
{
    $pages = (int) ceil($total / $perPage);
    if ($pages <= 1) {
        return '';
    }
    $q = $_GET;
    $html = '<nav class="pager">';
    if ($pageNum > 1) {
        $html .= '<a class="btn btn-sm" href="index.php?' . h(http_build_query(['p' => $pageNum - 1] + $q)) . '">← Précédent</a>';
    }
    $html .= '<span class="muted">Page ' . $pageNum . ' / ' . $pages . ' (' . $total . ' résultats)</span>';
    if ($pageNum < $pages) {
        $html .= '<a class="btn btn-sm" href="index.php?' . h(http_build_query(['p' => $pageNum + 1] + $q)) . '">Suivant →</a>';
    }
    return $html . '</nav>';
}

$actionLabels = [
    'login' => 'Connexion', 'logout' => 'Déconnexion', 'edit' => 'Annonce modifiée', 'delete' => 'Annonce supprimée',
    'status_approved' => 'Annonce approuvée', 'status_rejected' => 'Annonce rejetée', 'status_pending' => 'Annonce remise en attente',
    'status_expired' => 'Annonce marquée expirée', 'status_suspended' => 'Annonce suspendue',
    'org_verified' => 'Organisation vérifiée', 'org_rejected' => 'Organisation rejetée', 'org_pending' => 'Organisation remise en attente',
    'report_reviewed' => 'Signalement traité', 'report_dismissed' => 'Signalement rejeté',
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($pages[$page]) ?> - Admin Experlunte</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="admin.css">
    <script src="admin.js" defer></script>
</head>
<body>

<aside class="sidebar" id="sidebar">
    <a class="brand" href="index.php"><img src="../logo.png" alt=""><span>Exper<b>lunte</b> <small>Admin</small></span></a>
    <nav>
        <?php foreach ($pages as $key => $label): ?>
            <a href="index.php?page=<?= h($key) ?>" class="<?= $page === $key ? 'active' : '' ?>">
                <?= h($label) ?>
                <?php if (!empty($navCounts[$key])): ?><span class="count"><?= (int) $navCounts[$key] ?></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <a class="back-site" href="../index.html" target="_blank" rel="noopener">← Voir le site public</a>
</aside>

<div class="main">
    <header class="topbar">
        <button type="button" class="menu-btn" id="menuBtn" aria-label="Menu">☰</button>
        <h1><?= h($pages[$page]) ?></h1>
        <div class="who">
            <span><?= h($admin['username']) ?></span>
            <form method="post" action="logout.php"><?= csrf_field() ?><button class="btn btn-sm" type="submit">Déconnexion</button></form>
        </div>
    </header>

    <main class="content">
    <?php foreach ($flashes as $f): ?>
        <div class="alert alert-<?= h($f['type']) ?>"><?= h($f['message']) ?></div>
    <?php endforeach; ?>

<?php
/* =========================================================
   DASHBOARD
   ========================================================= */
if ($page === 'dashboard'):

    $byStatus = $pdo->query("SELECT status, COUNT(*) c FROM ($union) x GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    $total    = array_sum($byStatus);

    $reported = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT DISTINCT section, post_id FROM reports WHERE status = 'new') x")->fetchColumn();
    $verified = (int) $pdo->query("SELECT COUNT(*) FROM organizations WHERE status = 'verified'")->fetchColumn();

    $soonStmt = $pdo->prepare("SELECT COUNT(*) FROM ($union) x WHERE status = 'approved' AND expires_at BETWEEN ? AND ?");
    $soonStmt->execute([$today, date('Y-m-d', strtotime('+7 days'))]);
    $soon = (int) $soonStmt->fetchColumn();

    $stats = $pdo->query("SELECT stat_key, stat_value FROM site_stats")->fetchAll(PDO::FETCH_KEY_PAIR);

    $weekAnn = $pdo->prepare("SELECT COUNT(*) FROM ($union) x WHERE created_at >= (NOW() - INTERVAL 7 DAY)");
    $weekAnn->execute();
    $weekRep = (int) $pdo->query("SELECT COUNT(*) FROM reports WHERE created_at >= (NOW() - INTERVAL 7 DAY)")->fetchColumn();

    $matrix = [];
    foreach ($pdo->query("SELECT section, status, COUNT(*) c FROM ($union) x GROUP BY section, status") as $r) {
        $matrix[$r['section']][$r['status']] = (int) $r['c'];
    }

    $recent = $pdo->query(
        "SELECT l.*, a.username FROM admin_logs l LEFT JOIN admin_users a ON a.id = l.admin_id ORDER BY l.id DESC LIMIT 10"
    )->fetchAll();
    ?>
    <section class="cards">
        <a class="stat" href="index.php?page=announcements"><span>Total des annonces</span><strong><?= $total ?></strong></a>
        <a class="stat stat-ok" href="index.php?page=announcements&status=approved"><span>Publiées</span><strong><?= (int) ($byStatus['approved'] ?? 0) ?></strong></a>
        <a class="stat stat-warn" href="index.php?page=announcements&status=pending"><span>En attente</span><strong><?= (int) ($byStatus['pending'] ?? 0) ?></strong></a>
        <a class="stat stat-bad" href="index.php?page=announcements&status=rejected"><span>Rejetées</span><strong><?= (int) ($byStatus['rejected'] ?? 0) ?></strong></a>
        <a class="stat" href="index.php?page=announcements&status=expired"><span>Expirées</span><strong><?= (int) ($byStatus['expired'] ?? 0) ?></strong></a>
        <a class="stat stat-bad" href="index.php?page=reports"><span>Signalées (à traiter)</span><strong><?= $reported ?></strong></a>
        <a class="stat stat-ok" href="index.php?page=organizations&status=verified"><span>Organismes vérifiés</span><strong><?= $verified ?></strong></a>
        <a class="stat stat-warn" href="index.php?page=announcements&soon=1"><span>Expirent sous 7 jours</span><strong><?= $soon ?></strong></a>
    </section>

    <div class="grid-2">
        <section class="panel">
            <h2>Activité de la plateforme</h2>
            <table class="table">
                <tr><td>Visites du site</td><td class="num"><?= (int) ($stats['visits_total'] ?? 0) ?></td></tr>
                <tr><td>Annonces soumises (total)</td><td class="num"><?= (int) ($stats['people_total'] ?? 0) ?></td></tr>
                <tr><td>Nouvelles annonces (7 jours)</td><td class="num"><?= (int) $weekAnn->fetchColumn() ?></td></tr>
                <tr><td>Nouveaux signalements (7 jours)</td><td class="num"><?= $weekRep ?></td></tr>
                <tr><td>Organisations en attente de vérification</td><td class="num"><?= (int) $navCounts['organizations'] ?></td></tr>
            </table>
        </section>

        <section class="panel">
            <h2>Annonces par rubrique</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Rubrique</th><?php foreach (EXP_STATUSES as $s): ?><th class="num"><?= h(STATUS_LABELS[$s]) ?></th><?php endforeach; ?></tr></thead>
                <?php foreach (SECTION_LABELS as $sec => $lab): ?>
                    <tr><td><?= h($lab) ?></td><?php foreach (EXP_STATUSES as $s): ?><td class="num"><?= (int) ($matrix[$sec][$s] ?? 0) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
            </table></div>
        </section>
    </div>

    <section class="panel">
        <h2>Dernières actions de l'administrateur</h2>
        <?php if (!$recent): ?><p class="muted">Aucune action pour le moment.</p><?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Date</th><th>Admin</th><th>Action</th><th>Détail</th></tr></thead>
            <?php foreach ($recent as $l): ?>
                <tr><td><?= h(fmt_datetime($l['created_at'])) ?></td><td><?= h($l['username'] ?? '—') ?></td>
                    <td><?= h($actionLabels[$l['action']] ?? $l['action']) ?></td><td><?= h($l['details'] ?? '') ?></td></tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>
    </section>

<?php
/* =========================================================
   ANNOUNCEMENTS - edit form
   ========================================================= */
elseif ($page === 'announcements' && isset($_GET['edit'])):

    [$eSection, $eId] = array_pad(explode(':', (string) $_GET['edit'], 2), 2, '');
    $post = find_post($pdo, $eSection, (int) $eId);

    if (!$post): ?>
        <div class="alert alert-error">Annonce introuvable.</div>
    <?php else:
        $orgs = $pdo->query('SELECT id, name, status FROM organizations ORDER BY name')->fetchAll();
        $reportsFor = $pdo->prepare('SELECT * FROM reports WHERE section = ? AND post_id = ? ORDER BY id DESC');
        $reportsFor->execute([$eSection, $post['id']]);
        ?>
        <section class="panel">
            <h2>Modifier l'annonce — <?= h(SECTION_LABELS[$eSection]) ?> #<?= (int) $post['id'] ?> <?= status_pill($post['status']) ?></h2>
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ann_save">
                <input type="hidden" name="section" value="<?= h($eSection) ?>">
                <input type="hidden" name="id" value="<?= (int) $post['id'] ?>">
                <input type="hidden" name="back" value="index.php?page=announcements">

                <label>Titre <input type="text" name="title" required maxlength="255" value="<?= h($post['title']) ?>"></label>
                <label>Wilaya <input type="text" name="wilaya" required maxlength="100" value="<?= h($post['wilaya']) ?>"></label>
                <label>Domaine <input type="text" name="field" required maxlength="150" value="<?= h($post['field']) ?>"></label>
                <label>Contact <input type="text" name="contact" required maxlength="150" value="<?= h($post['contact']) ?>"></label>
                <?php if ($eSection === 'event'): ?>
                    <label>Date de l'événement <input type="date" name="event_date" required value="<?= h($post['event_date']) ?>"></label>
                <?php endif; ?>
                <label>Date d'expiration <input type="date" name="expires_at" required value="<?= h($post['expires_at']) ?>"></label>
                <label>Statut
                    <select name="status">
                        <?php foreach (EXP_STATUSES as $s): ?>
                            <option value="<?= h($s) ?>" <?= $post['status'] === $s ? 'selected' : '' ?>><?= h(STATUS_LABELS[$s]) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Organisation liée
                    <select name="organization_id">
                        <option value="0">— Aucune —</option>
                        <?php foreach ($orgs as $o): ?>
                            <option value="<?= (int) $o['id'] ?>" <?= (int) $post['organization_id'] === (int) $o['id'] ? 'selected' : '' ?>>
                                <?= h($o['name']) ?> (<?= h($o['status']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="full">Description <textarea name="description" rows="7" required maxlength="5000"><?= h($post['description']) ?></textarea></label>

                <?php if (!empty($post['image'])): ?>
                    <div class="full"><span class="muted">Image :</span><br><img class="thumb" src="../<?= h($post['image']) ?>" alt=""></div>
                <?php endif; ?>

                <div class="full actions">
                    <button class="btn btn-primary" type="submit">Enregistrer</button>
                    <a class="btn" href="index.php?page=announcements">Annuler</a>
                </div>
            </form>
        </section>

        <?php $rows = $reportsFor->fetchAll(); if ($rows): ?>
        <section class="panel">
            <h2>Signalements de cette annonce</h2>
            <?php foreach ($rows as $r): ?>
                <p><strong><?= h(REASON_LABELS[$r['reason']]) ?></strong> — <?= h(fmt_datetime($r['created_at'])) ?> — <?= h($r['status']) ?><br><?= nl2br(h($r['description'])) ?></p>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
    <?php endif; ?>

<?php
/* =========================================================
   ANNOUNCEMENTS - list
   ========================================================= */
elseif ($page === 'announcements'):

    $q       = trim((string) ($_GET['q'] ?? ''));
    $fStatus = (string) ($_GET['status'] ?? '');
    $fSect   = (string) ($_GET['section'] ?? '');
    $soonOn  = !empty($_GET['soon']);

    $where  = [];
    $params = [];

    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $cols = ['a.title', 'a.description', 'a.contact', 'a.wilaya', 'a.field'];
        $or   = [];
        foreach ($cols as $i => $col) {
            $or[] = "$col LIKE :q$i";
            $params[":q$i"] = $like;
        }
        $where[] = '(' . implode(' OR ', $or) . ')';
    }
    if (in_array($fStatus, EXP_STATUSES, true)) {
        $where[] = 'a.status = :status';
        $params[':status'] = $fStatus;
    }
    if (isset(EXP_SECTIONS[$fSect])) {
        $where[] = 'a.section = :section';
        $params[':section'] = $fSect;
    }
    if ($soonOn) {
        $where[] = "a.status = 'approved' AND a.expires_at BETWEEN :d1 AND :d2";
        $params[':d1'] = $today;
        $params[':d2'] = date('Y-m-d', strtotime('+7 days'));
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM ($union) a $whereSql");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT a.*, o.name AS org_name, o.status AS org_status,
                (SELECT COUNT(*) FROM reports r WHERE r.section = a.section AND r.post_id = a.id AND r.status = 'new') AS new_reports
         FROM ($union) a LEFT JOIN organizations o ON o.id = a.organization_id
         $whereSql ORDER BY a.created_at DESC, a.id DESC LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', ($pageNum - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    ?>
    <form method="get" class="filters">
        <input type="hidden" name="page" value="announcements">
        <input type="search" name="q" placeholder="Rechercher (titre, description, contact, wilaya…)" value="<?= h($q) ?>">
        <select name="status">
            <option value="">Tous les statuts</option>
            <?php foreach (EXP_STATUSES as $s): ?><option value="<?= h($s) ?>" <?= $fStatus === $s ? 'selected' : '' ?>><?= h(STATUS_LABELS[$s]) ?></option><?php endforeach; ?>
        </select>
        <select name="section">
            <option value="">Toutes les rubriques</option>
            <?php foreach (SECTION_LABELS as $k => $l): ?><option value="<?= h($k) ?>" <?= $fSect === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
        </select>
        <label class="check"><input type="checkbox" name="soon" value="1" <?= $soonOn ? 'checked' : '' ?>> Expirent sous 7 jours</label>
        <button class="btn btn-primary" type="submit">Filtrer</button>
        <a class="btn" href="index.php?page=announcements">Réinitialiser</a>
    </form>

    <section class="panel">
    <?php if (!$rows): ?><p class="muted">Aucune annonce ne correspond.</p><?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Annonce</th><th>Rubrique</th><th>Statut</th><th>Expiration</th><th>Publiée le</th><th>Actions</th></tr></thead>
        <?php foreach ($rows as $a):
            $left = days_left($a['expires_at']);
            $key  = $a['section'] . ':' . $a['id'];
            $ref  = ['section' => $a['section'], 'id' => $a['id']];
            ?>
            <tr>
                <td class="wide">
                    <strong dir="auto"><?= h($a['title']) ?></strong><br>
                    <span class="muted" dir="auto"><?= h($a['wilaya']) ?> · <?= h($a['field']) ?> · <span dir="ltr"><?= h($a['contact']) ?></span></span>
                    <details><summary>Voir le détail</summary>
                        <p dir="auto"><?= nl2br(h($a['description'])) ?></p>
                        <?php if ($a['event_date']): ?><p class="muted">Date de l'événement : <?= h(fmt_date($a['event_date'])) ?></p><?php endif; ?>
                        <?php if (!empty($a['image'])): ?><img class="thumb" src="../<?= h($a['image']) ?>" alt=""><?php endif; ?>
                    </details>
                    <?php if ($a['org_name']): ?><br><span class="muted">Organisation : <?= h($a['org_name']) ?></span> <?= org_pill($a['org_status']) ?><?php endif; ?>
                    <?php if ((int) $a['new_reports'] > 0): ?><br><a class="flag" href="index.php?page=reports">⚑ <?= (int) $a['new_reports'] ?> signalement(s)</a><?php endif; ?>
                </td>
                <td><?= h(SECTION_LABELS[$a['section']]) ?></td>
                <td><?= status_pill($a['status']) ?></td>
                <td>
                    <?= h(fmt_date($a['expires_at'])) ?>
                    <?php if ($a['expires_at'] && $a['status'] === 'approved' && $left !== null && $left <= 7): ?>
                        <br><span class="soon">⏳ dans <?= (int) $left ?> j</span>
                    <?php endif; ?>
                </td>
                <td><?= h(fmt_date($a['created_at'])) ?></td>
                <td class="row-actions">
                    <?php if ($a['status'] !== 'approved'): ?><?= post_form('ann_status', $ref + ['status' => 'approved'], 'Approuver', 'btn btn-sm btn-ok') ?><?php endif; ?>
                    <?php if ($a['status'] !== 'rejected'): ?><?= post_form('ann_status', $ref + ['status' => 'rejected'], 'Rejeter', 'btn btn-sm btn-bad') ?><?php endif; ?>
                    <?php if ($a['status'] === 'approved'): ?><?= post_form('ann_status', $ref + ['status' => 'suspended'], 'Suspendre', 'btn btn-sm') ?><?php endif; ?>
                    <a class="btn btn-sm" href="index.php?page=announcements&edit=<?= h($key) ?>">Modifier</a>
                    <?= post_form('ann_delete', $ref, 'Supprimer', 'btn btn-sm btn-bad', 'Supprimer définitivement cette annonce et ses signalements ?') ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?= pager($total, $perPage, $pageNum) ?>
    <?php endif; ?>
    </section>

<?php
/* =========================================================
   ORGANISATIONS - detail
   ========================================================= */
elseif ($page === 'organizations' && isset($_GET['view'])):

    $oid  = (int) $_GET['view'];
    $stmt = $pdo->prepare('SELECT o.*, a.username AS reviewer FROM organizations o LEFT JOIN admin_users a ON a.id = o.reviewed_by WHERE o.id = ?');
    $stmt->execute([$oid]);
    $org = $stmt->fetch();

    if (!$org): ?><div class="alert alert-error">Organisation introuvable.</div><?php else:
        $docs = $pdo->prepare('SELECT * FROM organization_documents WHERE organization_id = ? ORDER BY id');
        $docs->execute([$oid]);
        $docs = $docs->fetchAll();

        $linked = $pdo->prepare("SELECT section, id, title, status FROM ($union) x WHERE organization_id = ?");
        $linked->execute([$oid]);
        $linked = $linked->fetchAll();
        ?>
        <section class="panel">
            <h2><?= h($org['name']) ?> <?= org_pill($org['status']) ?></h2>
            <table class="table">
                <tr><td>Contact</td><td dir="ltr"><?= h($org['contact']) ?></td></tr>
                <tr><td>Wilaya</td><td><?= h($org['wilaya'] ?? '—') ?></td></tr>
                <tr><td>Demande reçue le</td><td><?= h(fmt_datetime($org['created_at'])) ?></td></tr>
                <tr><td>Dernière décision</td><td><?= $org['reviewer'] ? h($org['reviewer']) . ' · ' . h(fmt_datetime($org['verified_at'])) : '—' ?></td></tr>
                <tr><td>Note de l'administrateur</td><td><?= h($org['admin_note'] ?? '—') ?></td></tr>
            </table>
        </section>

        <section class="panel">
            <h2>Documents soumis</h2>
            <?php if (!$docs): ?><p class="muted">Aucun document n'a été fourni avec cette demande.</p><?php endif; ?>
            <ul>
                <?php foreach ($docs as $d): ?>
                    <li><a href="document.php?id=<?= (int) $d['id'] ?>" target="_blank" rel="noopener"><?= h($d['original_name']) ?></a>
                        <span class="muted">(<?= h($d['mime_type']) ?>, <?= h(fmt_datetime($d['uploaded_at'])) ?>)</span></li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section class="panel">
            <h2>Annonces liées</h2>
            <?php if (!$linked): ?><p class="muted">Aucune.</p><?php endif; ?>
            <ul><?php foreach ($linked as $l): ?>
                <li><a href="index.php?page=announcements&edit=<?= h($l['section'] . ':' . $l['id']) ?>"><?= h($l['title']) ?></a> <?= status_pill($l['status']) ?></li>
            <?php endforeach; ?></ul>
        </section>

        <section class="panel">
            <h2>Décision</h2>
            <p class="muted">La vérification n'est jamais automatique : le badge « Organisme vérifié » n'apparaît qu'après votre approbation.</p>
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $org['id'] ?>">
                <input type="hidden" name="back" value="index.php?page=organizations&view=<?= (int) $org['id'] ?>">
                <label class="full">Note interne (optionnelle)
                    <textarea name="admin_note" rows="3" maxlength="500"><?= h($org['admin_note'] ?? '') ?></textarea></label>
                <div class="full actions">
                    <button class="btn btn-ok" name="action" value="org_verify" type="submit">Vérifier l'organisation</button>
                    <button class="btn btn-bad" name="action" value="org_reject" type="submit">Rejeter</button>
                    <button class="btn" name="action" value="org_pending" type="submit">Remettre en attente</button>
                    <a class="btn" href="index.php?page=organizations">Retour</a>
                </div>
            </form>
        </section>
    <?php endif; ?>

<?php
/* =========================================================
   ORGANISATIONS - list
   ========================================================= */
elseif ($page === 'organizations'):

    $fStatus = (string) ($_GET['status'] ?? '');
    $q       = trim((string) ($_GET['q'] ?? ''));
    $where   = [];
    $params  = [];

    if (in_array($fStatus, ['pending', 'verified', 'rejected'], true)) {
        $where[] = 'o.status = :status';
        $params[':status'] = $fStatus;
    }
    if ($q !== '') {
        $where[] = '(o.name LIKE :q1 OR o.contact LIKE :q2)';
        $params[':q1'] = $params[':q2'] = '%' . addcslashes($q, '%_\\') . '%';
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM organizations o $whereSql");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT o.*, (SELECT COUNT(*) FROM organization_documents d WHERE d.organization_id = o.id) AS docs
         FROM organizations o $whereSql ORDER BY (o.status = 'pending') DESC, o.created_at DESC LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', ($pageNum - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    ?>
    <form method="get" class="filters">
        <input type="hidden" name="page" value="organizations">
        <input type="search" name="q" placeholder="Rechercher une organisation…" value="<?= h($q) ?>">
        <select name="status">
            <option value="">Tous les statuts</option>
            <option value="pending" <?= $fStatus === 'pending' ? 'selected' : '' ?>>En attente</option>
            <option value="verified" <?= $fStatus === 'verified' ? 'selected' : '' ?>>Vérifiées</option>
            <option value="rejected" <?= $fStatus === 'rejected' ? 'selected' : '' ?>>Rejetées</option>
        </select>
        <button class="btn btn-primary" type="submit">Filtrer</button>
        <a class="btn" href="index.php?page=organizations">Réinitialiser</a>
    </form>

    <section class="panel">
    <?php if (!$rows): ?><p class="muted">Aucune organisation. Les demandes arrivent lorsqu'un visiteur renseigne le champ « Organisation » en publiant une annonce.</p><?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Organisation</th><th>Contact</th><th>Statut</th><th>Documents</th><th>Demande</th><th></th></tr></thead>
        <?php foreach ($rows as $o): ?>
            <tr>
                <td dir="auto"><strong><?= h($o['name']) ?></strong></td>
                <td dir="ltr"><?= h($o['contact']) ?></td>
                <td><?= org_pill($o['status']) ?></td>
                <td><?= (int) $o['docs'] ?></td>
                <td><?= h(fmt_date($o['created_at'])) ?></td>
                <td><a class="btn btn-sm btn-primary" href="index.php?page=organizations&view=<?= (int) $o['id'] ?>">Examiner</a></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?= pager($total, $perPage, $pageNum) ?>
    <?php endif; ?>
    </section>

<?php
/* =========================================================
   REPORTS (Signalements)
   ========================================================= */
elseif ($page === 'reports'):

    $fStatus = (string) ($_GET['status'] ?? 'new');
    $where   = '';
    $params  = [];

    if (in_array($fStatus, ['new', 'reviewed', 'dismissed'], true)) {
        $where = 'WHERE r.status = :status';
        $params[':status'] = $fStatus;
    } else {
        $fStatus = 'all';
    }

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM reports r $where");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT r.*, a.title, a.status AS post_status, a.wilaya,
                (SELECT COUNT(*) FROM reports r2 WHERE r2.section = r.section AND r2.post_id = r.post_id) AS same_post
         FROM reports r LEFT JOIN ($union) a ON a.section = r.section AND a.id = r.post_id
         $where ORDER BY (r.status = 'new') DESC, r.created_at DESC LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', ($pageNum - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    ?>
    <div class="tabs">
        <?php foreach (['new' => 'Nouveaux', 'reviewed' => 'Traités', 'dismissed' => 'Rejetés', 'all' => 'Tous'] as $k => $l): ?>
            <a class="<?= $fStatus === $k ? 'active' : '' ?>" href="index.php?page=reports&status=<?= h($k) ?>"><?= h($l) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (!$rows): ?><section class="panel"><p class="muted">Aucun signalement dans cette catégorie.</p></section><?php endif; ?>

    <?php foreach ($rows as $r): ?>
        <section class="panel report">
            <div class="report-head">
                <div>
                    <strong><?= h(REASON_LABELS[$r['reason']]) ?></strong>
                    <span class="pill pill-rep-<?= h($r['status']) ?>"><?= h(['new' => 'Nouveau', 'reviewed' => 'Traité', 'dismissed' => 'Rejeté'][$r['status']]) ?></span>
                </div>
                <span class="muted"><?= h(fmt_datetime($r['created_at'])) ?></span>
            </div>
            <p class="report-desc" dir="auto"><?= nl2br(h($r['description'])) ?></p>
            <p class="muted">
                E-mail du visiteur : <?= $r['reporter_email'] ? '<a href="mailto:' . h($r['reporter_email']) . '">' . h($r['reporter_email']) . '</a>' : 'non fourni' ?>
                · <?= (int) $r['same_post'] ?> signalement(s) pour cette annonce
            </p>
            <p>Annonce signalée :
                <?php if ($r['title'] !== null): ?>
                    <a href="index.php?page=announcements&edit=<?= h($r['section'] . ':' . $r['post_id']) ?>" dir="auto"><strong><?= h($r['title']) ?></strong></a>
                    (<?= h(SECTION_LABELS[$r['section']]) ?> #<?= (int) $r['post_id'] ?>) <?= status_pill($r['post_status']) ?>
                <?php else: ?><span class="muted">supprimée</span><?php endif; ?>
            </p>
            <div class="row-actions">
                <?php if ($r['status'] === 'new'): ?>
                    <?= post_form('rep_reviewed', ['id' => $r['id']], 'Marquer comme traité', 'btn btn-sm btn-ok') ?>
                    <?= post_form('rep_dismiss', ['id' => $r['id']], 'Rejeter (signalement invalide)', 'btn btn-sm') ?>
                <?php endif; ?>
                <?php if ($r['title'] !== null): ?>
                    <?php if ($r['post_status'] !== 'suspended'): ?><?= post_form('rep_suspend', ['id' => $r['id']], "Suspendre l'annonce", 'btn btn-sm btn-bad', "Suspendre cette annonce ? Elle disparaîtra du site public.") ?><?php endif; ?>
                    <?= post_form('rep_delete_post', ['id' => $r['id']], "Supprimer l'annonce", 'btn btn-sm btn-bad', 'Supprimer définitivement cette annonce ?') ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endforeach; ?>
    <?= pager($total, $perPage, $pageNum) ?>

<?php
/* =========================================================
   ACTIVITY LOG
   ========================================================= */
elseif ($page === 'logs'):

    $total = (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn();
    $stmt  = $pdo->prepare(
        'SELECT l.*, a.username FROM admin_logs l LEFT JOIN admin_users a ON a.id = l.admin_id ORDER BY l.id DESC LIMIT :lim OFFSET :off'
    );
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', ($pageNum - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    ?>
    <section class="panel">
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Date</th><th>Admin</th><th>Action</th><th>Cible</th><th>Détail</th><th>IP</th></tr></thead>
            <?php foreach ($stmt as $l): ?>
                <tr><td><?= h(fmt_datetime($l['created_at'])) ?></td><td><?= h($l['username'] ?? '—') ?></td>
                    <td><?= h($actionLabels[$l['action']] ?? $l['action']) ?></td>
                    <td><?= h(trim(($l['target_type'] ?? '') . ' ' . ($l['target_id'] ? '#' . $l['target_id'] : ''))) ?></td>
                    <td><?= h($l['details'] ?? '') ?></td><td><?= h($l['ip_address'] ?? '') ?></td></tr>
            <?php endforeach; ?>
        </table></div>
        <?= pager($total, $perPage, $pageNum) ?>
    </section>
<?php endif; ?>

    </main>
</div>
</body>
</html>
