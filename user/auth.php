<?php
declare(strict_types=1);

/*
 * Central customer session and account-access enforcement.
 * Incoming provider callbacks must not include this browser-session guard.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* Load the database before evaluating account status. */
require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/customer_access.php';

$userId = (int)($_SESSION['user_id'] ?? 0);

if ($userId < 1) {
    header('Location: /login');
    exit;
}

$access = av_customer_access_check($conn, $userId, true);

if (!$access['ok']) {
    if ($access['reason'] === 'account_suspended') {
        http_response_code(403);
        exit('This account is currently suspended. Contact AvenPay support.');
    }

    if (
        $access['reason'] === 'database_error' ||
        $access['reason'] === 'access_check_error'
    ) {
        http_response_code(503);
        exit('Account security verification is temporarily unavailable.');
    }

    unset(
        $_SESSION['user_id'],
        $_SESSION['email'],
        $_SESSION['customer_mfa_authenticated_user_id'],
        $_SESSION['customer_mfa_authenticated_at']
    );

    header('Location: /login');
    exit;
}

$current_user_id = $userId;
