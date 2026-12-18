<?php
declare(strict_types=1);

require_once __DIR__ . '/mfa.php';
require_once __DIR__ . '/security.php';

function av_customer_mfa_csrf_token(): string
{
    if (empty($_SESSION['customer_mfa_csrf'])) {
        $_SESSION['customer_mfa_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['customer_mfa_csrf'];
}

function av_customer_mfa_csrf_valid(): bool
{
    $submitted = (string) ($_POST['csrf_token'] ?? '');
    $stored = (string) ($_SESSION['customer_mfa_csrf'] ?? '');

    return $submitted !== ''
        && $stored !== ''
        && hash_equals($stored, $submitted);
}

function av_customer_mfa_state(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare(
        "SELECT email_verified_at, totp_secret_encrypted,
                totp_enabled_at, last_totp_counter
         FROM account_mfa
         WHERE account_type = 'customer' AND account_id = ?
         LIMIT 1"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $result = $stmt->get_result();
    $state = $result->fetch_assoc() ?: null;
    $stmt->close();

    return $state;
}

function av_customer_mfa_ensure_row(mysqli $conn, int $userId): void
{
    $stmt = $conn->prepare(
        "INSERT INTO account_mfa (account_type, account_id)
         VALUES ('customer', ?)
         ON DUPLICATE KEY UPDATE account_id = VALUES(account_id)"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

function av_customer_mfa_financially_ready(mysqli $conn, int $userId): bool
{
    $state = av_customer_mfa_state($conn, $userId);

    return $state !== null
        && !empty($state['email_verified_at'])
        && !empty($state['totp_enabled_at'])
        && !empty($state['totp_secret_encrypted']);
}
