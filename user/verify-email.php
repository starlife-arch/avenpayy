<?php
declare(strict_types=1);

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/mfa.php';

$resultMessage = 'This verification link is invalid, expired, or has already been used.';
$token = (string) ($_GET['token'] ?? '');

if (preg_match('/^[a-f0-9]{64}$/i', $token)) {
    try {
        $tokenHash = hash('sha256', $token);

        $conn->begin_transaction();

        $stmt = $conn->prepare(
            "SELECT id, account_id, email
             FROM mfa_email_verification_tokens
             WHERE account_type = 'customer'
               AND token_hash = ?
               AND used_at IS NULL
               AND expires_at > NOW()
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->bind_param('s', $tokenHash);
        $stmt->execute();
        $record = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$record) {
            $conn->rollback();
        } else {
            $userId = (int) $record['account_id'];

            $userStmt = $conn->prepare(
                "SELECT email FROM users WHERE id = ? LIMIT 1"
            );
            $userStmt->bind_param('i', $userId);
            $userStmt->execute();
            $user = $userStmt->get_result()->fetch_assoc();
            $userStmt->close();

            if (
                !$user
                || !hash_equals(
                    strtolower((string) $user['email']),
                    strtolower((string) $record['email'])
                )
            ) {
                $conn->rollback();
            } else {
                $consume = $conn->prepare(
                    "UPDATE mfa_email_verification_tokens
                     SET used_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND used_at IS NULL"
                );
                $tokenId = (int) $record['id'];
                $consume->bind_param('i', $tokenId);
                $consume->execute();

                if ($consume->affected_rows !== 1) {
                    $consume->close();
                    $conn->rollback();
                } else {
                    $consume->close();

                    $verify = $conn->prepare(
                        "INSERT INTO account_mfa
                         (account_type, account_id, email_verified_at)
                         VALUES ('customer', ?, CURRENT_TIMESTAMP)
                         ON DUPLICATE KEY UPDATE
                         email_verified_at = COALESCE(email_verified_at, CURRENT_TIMESTAMP),
                         updated_at = CURRENT_TIMESTAMP"
                    );
                    $verify->bind_param('i', $userId);
                    $verify->execute();
                    $verify->close();

                    $conn->commit();
                    $resultMessage = 'Your email address has been verified. You can now return to AvenPay and complete authenticator enrollment.';
                }
            }
        }
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        error_log('AvenPay customer email verification error: ' . $e->getMessage());
        $resultMessage = 'We could not complete email verification. Please try again or contact support.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Email verification | AvenPay</title>
<style>
body{font-family:Arial,sans-serif;background:#f5f7fa;color:#172033;margin:0;padding:24px}
main{max-width:560px;margin:60px auto;background:#fff;padding:28px;border-radius:12px;box-shadow:0 3px 18px #0000000d}
a{color:#111827}
</style>
</head>
<body>
<main>
<h1>AvenPay email verification</h1>
<p><?= htmlspecialchars($resultMessage, ENT_QUOTES, 'UTF-8') ?></p>
<p><a href="/user/security">Return to account security</a></p>
</main>
</body>
</html>
