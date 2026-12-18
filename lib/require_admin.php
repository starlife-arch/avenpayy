<?php
declare(strict_types=1);

/**
 * Central administrator access gate.
 * Every protected admin page must include this before processing requests.
 */

if (PHP_SAPI === 'cli') {
    return;
}

require_once __DIR__ . '/admin_auth.php';

av_admin_session_start();

if (!av_admin_session_is_mfa_authenticated(28800)) {
    http_response_code(401);

    $isAjax = (
        strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains(
            strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')),
            'application/json'
        )
    );

    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'status' => 'error',
            'message' => 'Administrator authentication expired. Please sign in again.'
        ]);
        exit;
    }

    header('Location: /admin/');
    exit;
}
