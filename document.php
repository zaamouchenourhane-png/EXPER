<?php
/* Streams a private organisation document - admins only. */
require_once __DIR__ . '/_bootstrap.php';
require_admin();

$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT);

$stmt = $pdo->prepare('SELECT file_path, original_name, mime_type FROM organization_documents WHERE id = ?');
$stmt->execute([$id ?: 0]);
$doc = $stmt->fetch();

$path = $doc ? realpath(__DIR__ . '/../private_uploads/' . basename($doc['file_path'])) : false;
$base = realpath(__DIR__ . '/../private_uploads');

if (!$doc || !$path || !$base || strpos($path, $base) !== 0 || !is_file($path)) {
    http_response_code(404);
    exit('Document not found.');
}

header('Content-Type: ' . $doc['mime_type']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="document-' . (int) $id . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
readfile($path);
