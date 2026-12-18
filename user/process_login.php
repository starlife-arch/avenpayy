<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/security.php';
require_once __DIR__ . '/../lib/notifications.php';
require_once __DIR__ . '/../lib/customer_mfa.php';
require_once __DIR__ . '/../lib/turnstile.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /login');
    exit;
}

av_rate_limit_or_die('login', 10, 300);

/* Require the existing customer MFA CSRF token before password processing. */
if (!av_customer_mfa_csrf_valid()) {
    $_SESSION['error'] = 'Your sign-in session expired. Please try again.';
    header('Location: /login', true, 303);
    exit;
}

/* Require a fresh Turnstile token for every login attempt. */
$loginTurnstileToken = $_POST['cf-turnstile-response'] ?? '';

if (!is_string($loginTurnstileToken)
    || !av_turnstile_verify(
        $loginTurnstileToken,
        (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        'login'
    )) {
    $_SESSION['error'] = 'Security verification failed. Please complete the check and try again.';
    header('Location: /login', true, 303);
    exit;
}

$email = filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL);
$password = (string) ($_POST['password'] ?? '');

$stmt = $conn->prepare(
    "SELECT id, username, email, password FROM users WHERE email = ? LIMIT 1"
);
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user || !password_verify($password, (string) $user['password'])) {
    $_SESSION['error'] = 'The email address or password is incorrect.';
    header('Location: /login');
    exit;
}

$userId = (int) $user['id'];

try {
    av_customer_mfa_ensure_row($conn, $userId);
    $state = av_customer_mfa_state($conn, $userId);

    session_regenerate_id(true);

    // Remove any previous customer authentication or MFA state.
    unset(
        $_SESSION['user_id'],
        $_SESSION['customer_mfa_authenticated_at'],
        $_SESSION['customer_mfa_authenticated_user_id'],
        $_SESSION['customer_mfa_reauth_at'],
        $_SESSION['customer_mfa_reauth_user_id'],
        $_SESSION['mfa_setup_user_id'],
        $_SESSION['mfa_pending_user_id'],
        $_SESSION['mfa_pending_at']
    );

    if (!$state || empty($state['email_verified_at']) || empty($state['totp_enabled_at'])) {
        // Restricted setup session: deliberately NO user_id.
        $_SESSION['mfa_setup_user_id'] = $userId;
        $_SESSION['mfa_setup_started_at'] = time();

        header('Location: /user/security');
        exit;
    }

    // Password is only the first factor. Do not create user_id yet.
    $_SESSION['mfa_pending_user_id'] = $userId;
    $_SESSION['mfa_pending_at'] = time();

    av_notify_lifecycle(
        (string) $user['email'],
        (string) $user['username'],
        'New sign-in attempt to your AvenPay account',
        'Authenticator verification required',
        'A password was accepted for your AvenPay account. Complete authenticator verification to finish signing in. If this was not you, secure your account.',
        [
            'Time' => date('d M Y H:i:s T'),
            'IP address' => (string) ($_SERVER['REMOTE_ADDR'] ?? 'Unavailable')
        ],
        'security',
        'Open AvenPay',
        'https://avenpay.co.ke/login'
    );

    header('Location: /user/mfa-challenge');
    exit;

} catch (Throwable $e) {
    error_log('AvenPay customer login MFA error: ' . $e->getMessage());
    http_response_code(503);
    exit('Secure sign-in is temporarily unavailable. Please try again later.');
}
