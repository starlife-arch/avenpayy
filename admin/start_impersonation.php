<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/require_admin.php';
require_once __DIR__ . '/../database_config/db.php';

header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!av_admin_session_is_mfa_authenticated(28800)) {
    http_response_code(401);
    exit('Administrator authentication has expired.');
}

if (!av_admin_csrf_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid security token. Refresh the admin page.');
}

if (!empty($_SESSION['is_impersonating'])) {
    http_response_code(409);
    exit('An impersonation session is already active.');
}

$userId = (int)($_POST['user_id'] ?? 0);
if ($userId < 1) {
    http_response_code(400);
    exit('Invalid customer account.');
}

$stmt = $conn->prepare(
    "SELECT id, username, email, status FROM users WHERE id = ? LIMIT 1"
);
if (!$stmt) {
    http_response_code(503);
    exit('Could not verify customer account.');
}

$stmt->bind_param("i", $userId);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(503);
    exit('Could not verify customer account.');
}

$customer = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$customer || strtolower((string)$customer['status']) !== 'active') {
    http_response_code(403);
    exit('Only active customer accounts may be impersonated.');
}

try {
    $stopToken = bin2hex(random_bytes(32));
} catch (Throwable $e) {
    http_response_code(500);
    exit('Could not create a secure session token.');
}

if (!session_regenerate_id(true)) {
    http_response_code(500);
    exit('Could not secure the session transition.');
}

unset(
    $_SESSION['customer_mfa_authenticated_user_id'],
    $_SESSION['customer_mfa_authenticated_at']
);

$_SESSION['is_impersonating'] = true;
$_SESSION['impersonation_admin_id'] = (int)$_SESSION['admin_id'];
$_SESSION['impersonation_target_user_id'] = (int)$customer['id'];
$_SESSION['impersonation_return_to'] = (
    ($_SERVER['HTTP_REFERER'] ?? '') !== ''
    && strpos($_SERVER['HTTP_REFERER'], '/admin/users_list.php') !== false
) ? '/admin/users_list.php' : '/admin/users_delete.php';
$_SESSION['impersonation_csrf_token'] = $stopToken;

$_SESSION['user_id'] = (int)$customer['id'];
$_SESSION['username'] = (string)$customer['username'];
$_SESSION['email'] = (string)$customer['email'];
$_SESSION['logged_in'] = true;

header('Location: /dashboard.php', true, 303);
exit;
