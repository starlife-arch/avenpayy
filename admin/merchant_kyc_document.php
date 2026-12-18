<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/require_admin.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['admin_id'])) { header('Location: /admin/'); exit; }
require_once __DIR__ . '/../database_config/db.php';

$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$documentId) { http_response_code(400); exit('Invalid document reference.'); }

$stmt = $conn->prepare(
    "SELECT d.storage_key, d.detected_mime, d.original_filename, k.user_id
     FROM merchant_kyc_documents d
     JOIN merchant_kyc_submissions k ON k.id = d.submission_id
     WHERE d.id = ? LIMIT 1"
);
$stmt->bind_param('i', $documentId);
$stmt->execute();
$document = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$document) { http_response_code(404); exit('Document not found.'); }

$root = dirname(rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/')) . '/avenpay_private/kyc';
$base = realpath($root);
$path = realpath($root . '/' . (int) $document['user_id'] . '/' . (string) $document['storage_key']);
if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit('Document unavailable.');
}
$mime = (string) $document['detected_mime'];
if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
    http_response_code(415);
    exit('Unsupported document type.');
}
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, private');
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: attachment; filename="kyc-document-' . $documentId . '.' . ($mime === 'application/pdf' ? 'pdf' : ($mime === 'image/png' ? 'png' : 'jpg')) . '"');
readfile($path);
exit;
