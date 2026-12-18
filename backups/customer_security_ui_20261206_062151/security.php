<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/customer_mfa.php';
require_once __DIR__ . '/../lib/mailer.php';


header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

$userId = (int) (
    $_SESSION['mfa_setup_user_id']
    ?? $_SESSION['user_id']
    ?? 0
);

if ($userId < 1) {
    header('Location: /login');
    exit;
}

av_customer_mfa_ensure_row($conn, $userId);

$stmt = $conn->prepare(
    "SELECT username, email, password FROM users WHERE id = ? LIMIT 1"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    http_response_code(403);
    exit('Customer account not found.');
}

function av_customer_security_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function av_customer_mfa_reauthenticated(int $userId): bool
{
    return isset(
        $_SESSION['customer_mfa_reauth_at'],
        $_SESSION['customer_mfa_reauth_user_id']
    )
        && (int) $_SESSION['customer_mfa_reauth_user_id'] === $userId
        && (int) $_SESSION['customer_mfa_reauth_at'] >= time() - 300
        && (int) $_SESSION['customer_mfa_reauth_at'] <= time();
}

$message = '';
$error = '';

$recoveryCodes = $_SESSION['mfa_recovery_codes_once'] ?? null;
unset($_SESSION['mfa_recovery_codes_once']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!av_customer_mfa_csrf_valid()) {
        http_response_code(400);
        exit('Security check failed. Refresh the page and try again.');
    }

    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'reauthenticate') {
            av_rate_limit_or_die('mfa_reauth', 5, 300);

            $password = (string) ($_POST['current_password'] ?? '');

            if ($password === '' || !password_verify($password, (string) $user['password'])) {
                throw new RuntimeException('The password you entered is incorrect.');
            }

            session_regenerate_id(true);

            $_SESSION['customer_mfa_reauth_at'] = time();
            $_SESSION['customer_mfa_reauth_user_id'] = $userId;

            header('Location: /user/security');
            exit;

        } elseif ($action === 'send_email') {
            av_rate_limit_or_die('mfa_email_send', 3, 3600);

            $state = av_customer_mfa_state($conn, $userId);

            if ($state && !empty($state['email_verified_at'])) {
                throw new RuntimeException('Your email address is already verified.');
            }

            $tokenData = av_mfa_generate_email_token();
            $email = (string) $user['email'];
            $name = (string) $user['username'];

            $conn->begin_transaction();

            $delete = $conn->prepare(
                "DELETE FROM mfa_email_verification_tokens
                 WHERE account_type = 'customer'
                   AND account_id = ?
                   AND used_at IS NULL"
            );
            $delete->bind_param('i', $userId);
            $delete->execute();
            $delete->close();

            $insert = $conn->prepare(
                "INSERT INTO mfa_email_verification_tokens
                 (account_type, account_id, email, token_hash, expires_at)
                 VALUES ('customer', ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))"
            );
            $insert->bind_param(
                'iss',
                $userId,
                $email,
                $tokenData['hash']
            );
            $insert->execute();
            $insert->close();

            $conn->commit();

            $baseUrl = rtrim(
                (string) av_env('APP_URL', 'https://avenpay.co.ke'),
                '/'
            );

            $verifyUrl = $baseUrl . '/user/verify-email?token='
                . rawurlencode($tokenData['token']);

            $html = '<p>Hello '
                . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
                . ',</p>'
                . '<p>Verify your email address for your AvenPay account using this link:</p>'
                . '<p><a href="'
                . htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8')
                . '">Verify email address</a></p>'
                . '<p>This link expires in 30 minutes. If you did not request it, you can ignore this email.</p>';

            $mailError = null;

            $sent = av_send_mail(
                $email,
                $name,
                'Verify your AvenPay email address',
                $html,
                $mailError,
                'security'
            );

            if (!$sent) {
                error_log(
                    'AvenPay MFA verification email failed: '
                    . (string) $mailError
                );

                $error = 'The verification email could not be sent. Please try again later.';
            } else {
                $message = 'A verification link has been sent to your registered email address.';
            }

        } elseif ($action === 'start_totp') {
            if (!av_customer_mfa_reauthenticated($userId)) {
                throw new RuntimeException('Confirm your password before setting up an authenticator.');
            }

            $state = av_customer_mfa_state($conn, $userId);

            if ($state && !empty($state['totp_enabled_at'])) {
                throw new RuntimeException('Authenticator enrollment is already complete.');
            }

            if (!$state || empty($state['totp_secret_encrypted'])) {
                $secret = av_mfa_generate_secret();
                $encrypted = av_mfa_encrypt_secret($secret);

                $stmt = $conn->prepare(
                    "UPDATE account_mfa
                     SET totp_secret_encrypted = ?,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE account_type = 'customer'
                       AND account_id = ?
                       AND totp_enabled_at IS NULL"
                );
                $stmt->bind_param('si', $encrypted, $userId);
                $stmt->execute();
                $stmt->close();
            }

            $message = 'Your authenticator setup is ready. Add the account to your authenticator app, then enter its current six-digit code below.';

        } elseif ($action === 'confirm_totp') {
            if (!av_customer_mfa_reauthenticated($userId)) {
                throw new RuntimeException('Confirm your password again before enabling your authenticator.');
            }

            $state = av_customer_mfa_state($conn, $userId);

            if (!$state || empty($state['email_verified_at'])) {
                throw new RuntimeException('Verify your email address before enabling your authenticator.');
            }

            if (!empty($state['totp_enabled_at'])) {
                throw new RuntimeException('Authenticator enrollment is already complete.');
            }

            if (empty($state['totp_secret_encrypted'])) {
                throw new RuntimeException('Start authenticator setup first.');
            }

            $secret = av_mfa_decrypt_secret(
                $state['totp_secret_encrypted']
            );

            $counter = av_mfa_verify_totp(
                $secret,
                (string) ($_POST['totp_code'] ?? '')
            );

            if ($counter === null) {
                throw new RuntimeException('That authenticator code is invalid or expired. Check your device clock and try again.');
            }

            $generated = av_mfa_generate_recovery_codes(10);

            $conn->begin_transaction();

            $update = $conn->prepare(
                "UPDATE account_mfa
                 SET totp_enabled_at = CURRENT_TIMESTAMP,
                     last_totp_counter = ?,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE account_type = 'customer'
                   AND account_id = ?
                   AND email_verified_at IS NOT NULL
                   AND totp_enabled_at IS NULL"
            );
            $update->bind_param('ii', $counter, $userId);
            $update->execute();

            if ($update->affected_rows !== 1) {
                $update->close();
                throw new RuntimeException('The account security state changed. Refresh the page and try again.');
            }
            $update->close();

            $deleteCodes = $conn->prepare(
                "DELETE FROM mfa_recovery_codes
                 WHERE account_type = 'customer' AND account_id = ?"
            );
            $deleteCodes->bind_param('i', $userId);
            $deleteCodes->execute();
            $deleteCodes->close();

            $insertCode = $conn->prepare(
                "INSERT INTO mfa_recovery_codes
                 (account_type, account_id, code_hash)
                 VALUES ('customer', ?, ?)"
            );

            foreach ($generated['hashes'] as $hash) {
                $insertCode->bind_param('is', $userId, $hash);
                $insertCode->execute();
            }

            $insertCode->close();
            $conn->commit();

            $_SESSION['mfa_recovery_codes_once'] = $generated['codes'];

            header('Location: /user/security?enrolled=1');
            exit;

        } elseif ($action === 'regenerate_recovery') {
            av_rate_limit_or_die('mfa_recovery_regenerate', 5, 3600);

            if (
                (int) ($_SESSION['user_id'] ?? 0) !== $userId ||
                (int) ($_SESSION['customer_mfa_authenticated_user_id'] ?? 0) !== $userId
            ) {
                throw new RuntimeException('Sign in fully before regenerating recovery codes.');
            }

            if (!av_customer_mfa_reauthenticated($userId)) {
                throw new RuntimeException('Confirm your password before regenerating recovery codes.');
            }

            $generated = av_mfa_generate_recovery_codes(10);
            $submittedCode = trim((string) ($_POST['totp_code'] ?? ''));

            $conn->begin_transaction();

            $lock = $conn->prepare(
                "SELECT totp_secret_encrypted, last_totp_counter
                 FROM account_mfa
                 WHERE account_type = 'customer'
                   AND account_id = ?
                   AND totp_enabled_at IS NOT NULL
                 LIMIT 1
                 FOR UPDATE"
            );
            $lock->bind_param('i', $userId);
            $lock->execute();
            $lockedState = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$lockedState || empty($lockedState['totp_secret_encrypted'])) {
                throw new RuntimeException('An enrolled authenticator is required.');
            }

            $secret = av_mfa_decrypt_secret(
                (string) $lockedState['totp_secret_encrypted']
            );

            $counter = av_mfa_verify_totp($secret, $submittedCode);

            if (
                $counter === null ||
                (
                    $lockedState['last_totp_counter'] !== null &&
                    $counter <= (int) $lockedState['last_totp_counter']
                )
            ) {
                throw new RuntimeException('Invalid or previously used authenticator code. Wait for a fresh code and try again.');
            }

            $updateCounter = $conn->prepare(
                "UPDATE account_mfa
                 SET last_totp_counter = ?,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE account_type = 'customer'
                   AND account_id = ?
                   AND (last_totp_counter IS NULL OR last_totp_counter < ?)"
            );
            $updateCounter->bind_param('iii', $counter, $userId, $counter);
            $updateCounter->execute();
            $counterChanged = $updateCounter->affected_rows;
            $updateCounter->close();

            if ($counterChanged !== 1) {
                throw new RuntimeException('That authenticator code has already been used. Wait for a fresh code.');
            }

            $deleteOld = $conn->prepare(
                "DELETE FROM mfa_recovery_codes
                 WHERE account_type = 'customer' AND account_id = ?"
            );
            $deleteOld->bind_param('i', $userId);
            $deleteOld->execute();
            $deleteOld->close();

            $insertNew = $conn->prepare(
                "INSERT INTO mfa_recovery_codes
                 (account_type, account_id, code_hash)
                 VALUES ('customer', ?, ?)"
            );

            foreach ($generated['hashes'] as $hash) {
                $insertNew->bind_param('is', $userId, $hash);
                $insertNew->execute();
            }

            $insertNew->close();
            $conn->commit();

            $_SESSION['mfa_recovery_codes_once'] = $generated['codes'];

            header('Location: /user/security?recovery=1');
            exit;

        } elseif ($action === 'continue_mfa') {
            // Only the restricted setup session may enter the MFA challenge.
            if (
                isset($_SESSION['user_id']) ||
                (int) ($_SESSION['mfa_setup_user_id'] ?? 0) !== $userId
            ) {
                throw new RuntimeException('Your secure setup session has expired. Please sign in again.');
            }

            $state = av_customer_mfa_state($conn, $userId);

            if (
                !$state ||
                empty($state['email_verified_at']) ||
                empty($state['totp_enabled_at']) ||
                empty($state['totp_secret_encrypted'])
            ) {
                throw new RuntimeException('Complete email verification and authenticator enrollment before continuing.');
            }

            session_regenerate_id(true);

            unset(
                $_SESSION['user_id'],
                $_SESSION['customer_mfa_authenticated_at'],
                $_SESSION['customer_mfa_authenticated_user_id'],
                $_SESSION['customer_mfa_reauth_at'],
                $_SESSION['customer_mfa_reauth_user_id'],
                $_SESSION['mfa_setup_user_id'],
                $_SESSION['mfa_setup_started_at'],
                $_SESSION['mfa_pending_user_id'],
                $_SESSION['mfa_pending_at'],
                $_SESSION['customer_mfa_csrf']
            );

            $_SESSION['mfa_pending_user_id'] = $userId;
            $_SESSION['mfa_pending_at'] = time();

            header('Location: /user/mfa-challenge');
            exit;

        } else {
            throw new RuntimeException('Unknown security action.');
        }

    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        if ($e instanceof RuntimeException) {
            $error = $e->getMessage();
        } else {
            error_log('AvenPay customer MFA error: ' . $e->getMessage());
            $error = 'The security operation could not be completed. Please try again.';
        }
    }
}

$state = av_customer_mfa_state($conn, $userId);
$reauthenticated = av_customer_mfa_reauthenticated($userId);

$secretForDisplay = '';

if (
    $reauthenticated
    && $state
    && !empty($state['totp_secret_encrypted'])
    && empty($state['totp_enabled_at'])
) {
    try {
        $secretForDisplay = av_mfa_decrypt_secret(
            $state['totp_secret_encrypted']
        );
    } catch (Throwable $e) {
        error_log(
            'AvenPay MFA pending secret could not be decrypted for customer '
            . $userId
        );
        $error = 'Authenticator setup needs to be restarted. Please contact support.';
    }
}

$provisioningUri = '';

if ($secretForDisplay !== '') {
    $provisioningUri = av_mfa_provisioning_uri(
        $secretForDisplay,
        (string) $user['email']
    );
}

$qrDataUri = '';

if ($provisioningUri !== '') {
    try {
        $qrAutoload = '/home/avenpayc/qr_staging/vendor/autoload.php';
        if (!is_file($qrAutoload)) {
            throw new RuntimeException('QR library unavailable.');
        }
        require_once $qrAutoload;

        $qrDataUri = \GlobusStudio\QRCode\QRCode::png(
            $provisioningUri,
            [
                'size' => 6,
                'margin' => 4,
                'level' => 1
            ]
        );
    } catch (Throwable $e) {
        error_log(
            'AvenPay customer MFA QR generation failed for account '
            . $userId . ': ' . $e->getMessage()
        );
        $error = 'The QR image could not be generated. Use the manual setup key below.';
    }
}

$csrf = av_customer_mfa_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Account Security | AvenPay</title>
<style>
body{font-family:Arial,sans-serif;background:#f5f7fa;color:#172033;margin:0;padding:24px}
main{max-width:720px;margin:30px auto;background:#fff;padding:28px;border-radius:12px;box-shadow:0 3px 18px #0000000d}
h1{margin-top:0}
section{border-top:1px solid #e5e7eb;padding:20px 0}
button{background:#111827;color:#fff;border:0;border-radius:7px;padding:11px 16px;cursor:pointer}
input{display:block;max-width:340px;width:100%;box-sizing:border-box;padding:11px;margin:10px 0;border:1px solid #cbd5e1;border-radius:6px}
code{overflow-wrap:anywhere;background:#f1f5f9;padding:8px;display:block;margin:8px 0}
.notice{padding:12px;border-radius:7px;background:#eff6ff;margin:12px 0}
.error{background:#fef2f2;color:#991b1b;padding:12px;border-radius:7px;margin:12px 0}
.codes{columns:2;line-height:2}
small{color:#64748b}
</style>
</head>
<body>
<main>
<h1>Account security</h1>
<p>Secure your AvenPay account by verifying your email and enrolling an authenticator app.</p>

<?php if ($message !== ''): ?>
<div class="notice"><?= av_customer_security_h($message) ?></div>
<?php endif; ?>

<?php if ($error !== ''): ?>
<div class="error"><?= av_customer_security_h($error) ?></div>
<?php endif; ?>

<?php if ((isset($_GET['enrolled']) || isset($_GET['recovery'])) && $recoveryCodes): ?>
<section>
<h2>Save your recovery codes</h2>
<p>These codes are displayed only once. Store them somewhere private and secure. Each code can be used once.</p>
<div class="codes">
<?php foreach ($recoveryCodes as $code): ?>
<code><?= av_customer_security_h($code) ?></code>
<?php endforeach; ?>
</div>
</section>
<?php endif; ?>

<?php if (
    !isset($_SESSION['user_id']) &&
    (int) ($_SESSION['mfa_setup_user_id'] ?? 0) === $userId &&
    $state &&
    !empty($state['email_verified_at']) &&
    !empty($state['totp_enabled_at']) &&
    !empty($state['totp_secret_encrypted'])
): ?>
<section>
<h2>Continue signing in</h2>
<p>Your email and authenticator setup are complete. Verify your authenticator code to finish signing in.</p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
<input type="hidden" name="action" value="continue_mfa">
<button type="submit">Continue to secure sign-in</button>
</form>
</section>
<?php endif; ?>

<section>
<h2>1. Verify your email</h2>
<p>Registered email: <strong><?= av_customer_security_h((string) $user['email']) ?></strong></p>

<?php if (!empty($state['email_verified_at'])): ?>
<p><strong>Email verified.</strong></p>
<p><small>Verified on: <?= av_customer_security_h(date('d M Y, H:i', strtotime((string) $state['email_verified_at']))) ?></small></p>
<?php else: ?>
<p>Your email address has not yet been verified.</p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
<input type="hidden" name="action" value="send_email">
<button type="submit">Send verification email</button>
</form>
<?php endif; ?>
</section>

<section>
<h2>2. Enroll your authenticator app</h2>

<?php if (!empty($state['totp_enabled_at'])): ?>
<p><strong>Authenticator enrollment is complete.</strong></p>
<p><small>Enrolled on: <?= av_customer_security_h(date('d M Y, H:i', strtotime((string) $state['totp_enabled_at']))) ?></small></p>

<?php elseif (!$reauthenticated): ?>
<p>For your protection, confirm your current account password before viewing or setting up an authenticator.</p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
<input type="hidden" name="action" value="reauthenticate">
<label for="current_password">Current account password</label>
<input id="current_password" type="password" name="current_password" autocomplete="current-password" required>
<button type="submit">Confirm password</button>
</form>

<?php elseif ($secretForDisplay === ''): ?>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
<input type="hidden" name="action" value="start_totp">
<button type="submit">Set up authenticator</button>
</form>

<?php else: ?>
<?php if ($qrDataUri !== ''): ?>
<div style="margin:18px 0;padding:16px;background:#fff;border:1px solid #e5e7eb;border-radius:8px;display:inline-block">
    <img
        src="<?= htmlspecialchars($qrDataUri, ENT_QUOTES, 'UTF-8') ?>"
        width="276"
        height="276"
        alt="Authenticator enrollment QR code"
        style="display:block;width:276px;height:276px;max-width:100%"
    >
</div>
<p><small>Scan this QR code with your authenticator app. Keep it private.</small></p>
<?php endif; ?>
<p>In your authenticator app, add a new account and enter this setup key:</p>
<code><?= av_customer_security_h($secretForDisplay) ?></code>
<p><small>Account: <?= av_customer_security_h((string) $user['email']) ?> · Issuer: AvenPay</small></p>
<p>Compatible apps can also use this provisioning URI:</p>
<code><?= av_customer_security_h($provisioningUri) ?></code>

<?php if (empty($state['email_verified_at'])): ?>
<p class="notice">Verify your email before confirming authenticator enrollment.</p>
<?php else: ?>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
<input type="hidden" name="action" value="confirm_totp">
<label for="totp_code">Current six-digit authenticator code</label>
<input id="totp_code" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
<button type="submit">Confirm and enable authenticator</button>
</form>
<?php endif; ?>
<?php endif; ?>
</section>

<?php if (!empty($state['totp_enabled_at']) && !empty($state['totp_secret_encrypted'])): ?>
<section>
<h2>3. Recovery codes</h2>
<p>Generate a fresh set if your existing recovery codes may have been exposed or lost. Generating a new set invalidates every previous recovery code.</p>

<?php if (
    (int) ($_SESSION['user_id'] ?? 0) === $userId &&
    (int) ($_SESSION['customer_mfa_authenticated_user_id'] ?? 0) === $userId
): ?>

    <?php if (!$reauthenticated): ?>
    <p>Confirm your account password before managing recovery codes.</p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
        <input type="hidden" name="action" value="reauthenticate">
        <label for="recovery_password">Current account password</label>
        <input id="recovery_password" type="password" name="current_password" autocomplete="current-password" required>
        <button type="submit">Confirm password</button>
    </form>
    <?php else: ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
        <input type="hidden" name="action" value="regenerate_recovery">
        <label for="recovery_totp">Fresh six-digit authenticator code</label>
        <input id="recovery_totp" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
        <button type="submit">Regenerate recovery codes</button>
    </form>
    <?php endif; ?>

<?php else: ?>
<p><small>Sign in fully to manage your recovery codes.</small></p>
<?php endif; ?>
</section>
<?php endif; ?>

<p><small>Keep your authenticator device and recovery codes private. AvenPay support will never ask you to send an authenticator code or recovery code.</small></p>
</main>
</body>
</html>
