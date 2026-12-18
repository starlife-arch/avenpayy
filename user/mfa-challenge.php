<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/customer_mfa.php';
require_once __DIR__ . '/../lib/login_monitor.php';

$userId = (int) ($_SESSION['mfa_pending_user_id'] ?? 0);
$pendingAt = (int) ($_SESSION['mfa_pending_at'] ?? 0);

if (
    $userId < 1 ||
    $pendingAt < time() - 300 ||
    $pendingAt > time()
) {
    unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_at']);
    header('Location: /login');
    exit;
}

$state = av_customer_mfa_state($conn, $userId);

if (
    !$state ||
    empty($state['email_verified_at']) ||
    empty($state['totp_enabled_at']) ||
    empty($state['totp_secret_encrypted'])
) {
    unset($_SESSION['mfa_pending_user_id'], $_SESSION['mfa_pending_at']);
    header('Location: /login');
    exit;
}

$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    av_rate_limit_or_die('customer_mfa_challenge', 8, 300);

    if (!av_customer_mfa_csrf_valid()) {
        http_response_code(400);
        exit('Security check failed. Refresh and try again.');
    }

    $code = trim((string) ($_POST['code'] ?? ''));

    try {
        $secret = av_mfa_decrypt_secret(
            (string) $state['totp_secret_encrypted']
        );

        $counter = null;
        $recoveryId = null;

        if (preg_match('/^[0-9]{6}$/', $code)) {
            $counter = av_mfa_verify_totp($secret, $code);

            if (
                $counter !== null &&
                $state['last_totp_counter'] !== null &&
                $counter <= (int) $state['last_totp_counter']
            ) {
                $counter = null;
            }
        } else {
            $normalized = strtoupper(
                preg_replace('/[^A-Fa-f0-9]/', '', $code)
            );

            if (strlen($normalized) === 16) {
                $submittedHash = av_mfa_recovery_code_hash($normalized);

                $find = $conn->prepare(
                    "SELECT id, code_hash
                     FROM mfa_recovery_codes
                     WHERE account_type = 'customer'
                       AND account_id = ?
                       AND used_at IS NULL"
                );
                $find->bind_param('i', $userId);
                $find->execute();
                $codes = $find->get_result();

                while ($row = $codes->fetch_assoc()) {
                    if (hash_equals((string) $row['code_hash'], $submittedHash)) {
                        $recoveryId = (int) $row['id'];
                        break;
                    }
                }
                $find->close();
            }
        }

        if ($counter === null && $recoveryId === null) {
            throw new RuntimeException('Invalid or previously used authenticator/recovery code.');
        }

        $conn->begin_transaction();

        if ($counter !== null) {
            $update = $conn->prepare(
                "UPDATE account_mfa
                 SET last_totp_counter = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE account_type = 'customer'
                   AND account_id = ?
                   AND (last_totp_counter IS NULL OR last_totp_counter < ?)"
            );
            $update->bind_param('iii', $counter, $userId, $counter);
            $update->execute();
            $changed = $update->affected_rows;
            $update->close();

            if ($changed !== 1) {
                throw new RuntimeException('That authenticator code has already been used. Wait for a new code.');
            }
        } else {
            $consume = $conn->prepare(
                "UPDATE mfa_recovery_codes
                 SET used_at = CURRENT_TIMESTAMP
                 WHERE id = ?
                   AND account_type = 'customer'
                   AND account_id = ?
                   AND used_at IS NULL"
            );
            $consume->bind_param('ii', $recoveryId, $userId);
            $consume->execute();
            $changed = $consume->affected_rows;
            $consume->close();

            if ($changed !== 1) {
                throw new RuntimeException('That recovery code has already been used.');
            }
        }

        $conn->commit();

        session_regenerate_id(true);

        unset(
            $_SESSION['mfa_pending_user_id'],
            $_SESSION['mfa_pending_at'],
            $_SESSION['mfa_setup_user_id'],
            $_SESSION['mfa_setup_started_at']
        );

        $_SESSION['user_id'] = $userId;
        $_SESSION['customer_mfa_authenticated_at'] = time();
        $_SESSION['customer_mfa_authenticated_user_id'] = $userId;

        av_record_successful_login($conn, 'customer', $userId);

        header('Location: /dashboard');
        exit;

    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        if ($e instanceof RuntimeException) {
            $error = $e->getMessage();
        } else {
            error_log('AvenPay MFA challenge error: ' . $e->getMessage());
            $error = 'Verification could not be completed. Please try again.';
        }
    }
}

$csrf = av_customer_mfa_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Authenticator verification | AvenPay</title>
<style>
body{font-family:Arial,sans-serif;background:#f5f7fa;color:#172033;padding:24px}
main{max-width:440px;margin:60px auto;background:#fff;padding:28px;border-radius:12px}
input{box-sizing:border-box;width:100%;padding:12px;margin:12px 0;border:1px solid #cbd5e1;border-radius:6px}
button{background:#111827;color:white;border:0;padding:12px 18px;border-radius:7px;cursor:pointer}
.error{background:#fef2f2;color:#991b1b;padding:12px;border-radius:7px}
</style>
</head>
<body>
<main>
<h1>Verify your identity</h1>
<p>Enter your six-digit authenticator code or an unused recovery code to finish signing in.</p>
<?php if ($error !== ''): ?>
<p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
<label for="code">Authenticator or recovery code</label>
<input id="code" name="code" autocomplete="one-time-code" required autofocus>
<button type="submit">Verify and sign in</button>
</form>
<p><small>This verification expires after five minutes. If you did not initiate this sign-in, close this page.</small></p>
</main>
</body>
</html>
