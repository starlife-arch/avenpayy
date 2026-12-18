<?php
/**
 * AvenPay centralized customer access checks.
 *
 * This library does not modify balances, transactions or callbacks.
 * It only evaluates customer account and authentication eligibility.
 */

require_once __DIR__ . '/customer_mfa.php';

/**
 * Check account status and MFA readiness.
 *
 * Set $requireSessionMfa=false for server-to-server API credentials.
 * API credentials still require an active account and completed MFA setup.
 */
function av_customer_access_check(
    mysqli $conn,
    int $userId,
    bool $requireSessionMfa = true
): array {
    if ($userId < 1) {
        return ['ok' => false, 'reason' => 'invalid_account'];
    }

    try {
        $stmt = $conn->prepare(
            "SELECT status FROM users WHERE id = ? LIMIT 1"
        );

        if (!$stmt) {
            return ['ok' => false, 'reason' => 'database_error'];
        }

        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result ? $result->fetch_assoc() : null;
        $stmt->close();

        if (!$user) {
            return ['ok' => false, 'reason' => 'account_not_found'];
        }

        if (strtolower((string)$user['status']) !== 'active') {
            return ['ok' => false, 'reason' => 'account_suspended'];
        }

        if (!av_customer_mfa_financially_ready($conn, $userId)) {
            return ['ok' => false, 'reason' => 'mfa_setup_required'];
        }

        if ($requireSessionMfa) {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }

            $sessionUserId = (int)($_SESSION['user_id'] ?? 0);
            $mfaUserId = (int)(
                $_SESSION['customer_mfa_authenticated_user_id'] ?? 0
            );
            $authenticatedAt = (int)(
                $_SESSION['customer_mfa_authenticated_at'] ?? 0
            );

            if (
                $sessionUserId !== $userId ||
                $mfaUserId !== $userId ||
                $authenticatedAt < time() - 43200 ||
                $authenticatedAt > time() ||
                $authenticatedAt < 1 ||
                !empty($_SESSION['is_impersonating'])
            ) {
                return ['ok' => false, 'reason' => 'mfa_session_required'];
            }
        }

        return ['ok' => true, 'reason' => 'authorized'];

    } catch (Throwable $e) {
        error_log(
            'AvenPay customer access check failed for account '
            . $userId . ': ' . get_class($e)
        );

        return ['ok' => false, 'reason' => 'access_check_error'];
    }
}
