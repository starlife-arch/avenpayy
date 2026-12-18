<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/customer_mfa.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../lib/phone_verification.php';
require_once __DIR__ . '/../lib/hashback_sms.php';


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
    "SELECT username, email, password, phone_number FROM users WHERE id = ? LIMIT 1"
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


        } elseif ($action === 'send_phone_otp') {
            if (
                (int) ($_SESSION['user_id'] ?? 0) !== $userId ||
                (int) ($_SESSION['customer_mfa_authenticated_user_id'] ?? 0) !== $userId
            ) {
                throw new RuntimeException('Sign in fully before verifying your phone number.');
            }

            if (!av_customer_mfa_reauthenticated($userId)) {
                throw new RuntimeException('Confirm your account password before requesting a phone verification code.');
            }

            $phoneState = av_phone_verification_state($conn, $userId);

            if (empty($phoneState['phone'])) {
                throw new RuntimeException('Your registered phone number is invalid. Contact AvenPay Support.');
            }

            if (!empty($phoneState['verified'])) {
                throw new RuntimeException('Your registered phone number is already verified.');
            }

            $pepper = (string) av_env('PHONE_OTP_PEPPER', '');

            if (!preg_match('/^[a-f0-9]{64}$/', $pepper)) {
                throw new RuntimeException('Phone verification is temporarily unavailable. Please contact support.');
            }

            $phone = (string) $phoneState['phone'];
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

            $rateScopes = [
                ['account', hash_hmac('sha256', 'account|' . $userId, $pepper), 3],
                ['phone', hash_hmac('sha256', 'phone|' . $phone, $pepper), 5],
                ['ip', hash_hmac('sha256', 'ip|' . $ip, $pepper), 10],
            ];

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $codeHash = av_phone_otp_hash($userId, $phone, $code);
            $ipHash = hash_hmac('sha256', 'request-ip|' . $ip, $pepper);

            $conn->begin_transaction();

            foreach ($rateScopes as [$scopeType, $scopeHash, $limit]) {
                $rate = $conn->prepare(
                    "INSERT INTO user_phone_otp_rate_limits
                     (scope_type, scope_hash, window_started_at, request_count)
                     VALUES (?, ?, NOW(), 1)
                     ON DUPLICATE KEY UPDATE
                       request_count = IF(
                           window_started_at <= DATE_SUB(NOW(), INTERVAL 1 HOUR),
                           1,
                           IF(request_count <= ?, request_count + 1, request_count)
                       ),
                       window_started_at = IF(
                           window_started_at <= DATE_SUB(NOW(), INTERVAL 1 HOUR),
                           NOW(),
                           window_started_at
                       )"
                );
                $rate->bind_param('ssi', $scopeType, $scopeHash, $limit);
                $rate->execute();
                $rate->close();

                $readRate = $conn->prepare(
                    "SELECT request_count
                     FROM user_phone_otp_rate_limits
                     WHERE scope_type = ? AND scope_hash = ?
                     LIMIT 1"
                );
                $readRate->bind_param('ss', $scopeType, $scopeHash);
                $readRate->execute();
                $rateRow = $readRate->get_result()->fetch_assoc();
                $readRate->close();

                if (!$rateRow || (int) $rateRow['request_count'] > $limit) {
                    // Commit the exceeded counter so rollback cannot bypass rate limiting.
                    $conn->commit();
                    throw new RuntimeException('Too many phone verification requests. Please try again later.');
                }
            }

            $invalidate = $conn->prepare(
                "UPDATE user_phone_otp_challenges
                 SET invalidated_at = NOW()
                 WHERE user_id = ?
                   AND consumed_at IS NULL
                   AND invalidated_at IS NULL"
            );
            $invalidate->bind_param('i', $userId);
            $invalidate->execute();
            $invalidate->close();

            $insertChallenge = $conn->prepare(
                "INSERT INTO user_phone_otp_challenges
                 (user_id, phone_number, code_hash, request_ip_hash, expires_at)
                 VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE))"
            );
            $insertChallenge->bind_param('isss', $userId, $phone, $codeHash, $ipHash);
            $insertChallenge->execute();
            $challengeId = (int) $conn->insert_id;
            $insertChallenge->close();

            $conn->commit();

            $smsResult = av_hashback_send_sms(
                $phone,
                'Your AvenPay phone verification code is ' . $code
                . '. It expires in 5 minutes. Do not share this code with anyone.'
            );

            $providerAccepted = !empty($smsResult['success']);
            $providerHttpCode = (int) ($smsResult['http_code'] ?? 0);

            if ($providerAccepted) {
                $updateProvider = $conn->prepare(
                    "UPDATE user_phone_otp_challenges
                     SET provider_status = 'accepted',
                         provider_http_code = ?,
                         sent_at = NOW()
                     WHERE id = ? AND user_id = ?"
                );
                $updateProvider->bind_param('iii', $providerHttpCode, $challengeId, $userId);
                $updateProvider->execute();
                $updateProvider->close();

                $message = 'Your verification SMS request was accepted by the SMS provider. Enter the code if it arrives.';

            } else {
                $updateProvider = $conn->prepare(
                    "UPDATE user_phone_otp_challenges
                     SET provider_status = 'rejected',
                         provider_http_code = ?
                     WHERE id = ? AND user_id = ?"
                );
                $updateProvider->bind_param('iii', $providerHttpCode, $challengeId, $userId);
                $updateProvider->execute();
                $updateProvider->close();

                error_log(
                    'AvenPay phone OTP provider rejected request for customer '
                    . $userId . '; HTTP ' . $providerHttpCode
                );

                throw new RuntimeException('The SMS provider could not accept your verification request. Please try again later.');
            }

        } elseif ($action === 'verify_phone_otp') {
            if (
                (int) ($_SESSION['user_id'] ?? 0) !== $userId ||
                (int) ($_SESSION['customer_mfa_authenticated_user_id'] ?? 0) !== $userId
            ) {
                throw new RuntimeException('Sign in fully before verifying your phone number.');
            }

            if (!av_customer_mfa_reauthenticated($userId)) {
                throw new RuntimeException('Confirm your account password before verifying your phone number.');
            }

            $phoneState = av_phone_verification_state($conn, $userId);

            if (empty($phoneState['phone'])) {
                throw new RuntimeException('Your registered phone number is invalid. Contact AvenPay Support.');
            }

            if (!empty($phoneState['verified'])) {
                throw new RuntimeException('Your registered phone number is already verified.');
            }

            $submittedCode = trim((string) ($_POST['phone_otp'] ?? ''));

            if (!preg_match('/^[0-9]{6}$/', $submittedCode)) {
                throw new RuntimeException('Enter the six-digit verification code.');
            }

            $phone = (string) $phoneState['phone'];
            $submittedHash = av_phone_otp_hash($userId, $phone, $submittedCode);

            $conn->begin_transaction();

            $challengeStmt = $conn->prepare(
                "SELECT id, code_hash, attempts, max_attempts
                 FROM user_phone_otp_challenges
                 WHERE user_id = ?
                   AND phone_number = ?
                   AND provider_status = 'accepted'
                   AND consumed_at IS NULL
                   AND invalidated_at IS NULL
                   AND expires_at > NOW()
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $challengeStmt->bind_param('is', $userId, $phone);
            $challengeStmt->execute();
            $challenge = $challengeStmt->get_result()->fetch_assoc();
            $challengeStmt->close();

            if (!$challenge) {
                throw new RuntimeException('No active verification code was found. Request a new code.');
            }

            if ((int) $challenge['attempts'] >= (int) $challenge['max_attempts']) {
                throw new RuntimeException('Too many incorrect attempts. Request a new verification code.');
            }

            $challengeId = (int) $challenge['id'];

            $incrementAttempt = $conn->prepare(
                "UPDATE user_phone_otp_challenges
                 SET attempts = attempts + 1
                 WHERE id = ?
                   AND attempts < max_attempts
                   AND consumed_at IS NULL
                   AND invalidated_at IS NULL"
            );
            $incrementAttempt->bind_param('i', $challengeId);
            $incrementAttempt->execute();
            $attemptChanged = $incrementAttempt->affected_rows;
            $incrementAttempt->close();

            if ($attemptChanged !== 1) {
                throw new RuntimeException('The verification code can no longer be used. Request a new code.');
            }

            if (!hash_equals((string) $challenge['code_hash'], $submittedHash)) {
                $conn->commit();
                throw new RuntimeException('Incorrect verification code. Check it and try again.');
            }

            $consume = $conn->prepare(
                "UPDATE user_phone_otp_challenges
                 SET consumed_at = NOW()
                 WHERE id = ?
                   AND consumed_at IS NULL
                   AND invalidated_at IS NULL"
            );
            $consume->bind_param('i', $challengeId);
            $consume->execute();

            if ($consume->affected_rows !== 1) {
                $consume->close();
                throw new RuntimeException('The verification code has already been used. Request a new code.');
            }
            $consume->close();

            $saveVerification = $conn->prepare(
                "INSERT INTO user_phone_verifications
                 (user_id, verified_phone_number, verified_at)
                 VALUES (?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                   verified_phone_number = VALUES(verified_phone_number),
                   verified_at = NOW()"
            );
            $saveVerification->bind_param('is', $userId, $phone);
            $saveVerification->execute();
            $saveVerification->close();

            $conn->commit();

            $message = 'Your registered phone number has been successfully verified.';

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
$phoneVerification = av_phone_verification_state($conn, $userId);
$phoneFullyAuthenticated =
    (int) ($_SESSION['user_id'] ?? 0) === $userId &&
    (int) ($_SESSION['customer_mfa_authenticated_user_id'] ?? 0) === $userId;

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

require_once __DIR__ . '/../frame/header.php';
?>

<div class="max-w-7xl mx-auto px-4 py-6 space-y-6">

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <p class="text-sm font-semibold text-teal-700">ACCOUNT SETTINGS</p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1">Account Security</h1>
            <p class="text-sm text-slate-500 mt-2">Manage the authentication and verification protections on your AvenPay account.</p>
        </div>
        <a href="/profile" class="inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
            My Profile
        </a>
    </div>

    <?php if ($message !== ''): ?>
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <?= av_customer_security_h($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <?= av_customer_security_h($error) ?>
        </div>
    <?php endif; ?>

    <?php if ((isset($_GET['enrolled']) || isset($_GET['recovery'])) && $recoveryCodes): ?>
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-5 sm:p-6">
            <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                <div>
                    <p class="text-sm font-bold text-amber-800">IMPORTANT · SAVE THESE NOW</p>
                    <h2 class="text-xl font-bold text-slate-900 mt-1">Your recovery codes</h2>
                    <p class="text-sm text-slate-600 mt-2">These codes are shown only once. Each code can be used once to recover access. Store them somewhere private and secure.</p>
                </div>
                <button type="button" id="downloadRecoveryCodes" class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-700">
                    Download codes
                </button>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 mt-5" id="recoveryCodesList">
                <?php foreach ($recoveryCodes as $code): ?>
                    <code class="rounded-lg border border-amber-200 bg-white px-3 py-3 text-center font-mono text-sm font-bold text-slate-800"><?= av_customer_security_h((string) $code) ?></code>
                <?php endforeach; ?>
            </div>
            <p class="text-xs text-amber-800 mt-4">Do not share these codes with anyone, including AvenPay support.</p>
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
        <section class="rounded-2xl border border-teal-200 bg-teal-50 p-5">
            <h2 class="font-bold text-slate-900">Finish secure sign-in</h2>
            <p class="text-sm text-slate-600 mt-1">Your email and authenticator setup are complete. Verify your authenticator code to finish signing in.</p>
            <form method="post" class="mt-4">
                <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                <input type="hidden" name="action" value="continue_mfa">
                <button type="submit" class="rounded-xl bg-teal-700 px-5 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Continue to secure sign-in</button>
            </form>
        </section>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">


        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-slate-400">01 · Phone verification</p>
                    <h2 class="text-lg font-bold text-slate-900 mt-1">Registered M-Pesa number</h2>
                </div>
                <?php if (!empty($phoneVerification['verified'])): ?>
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">Verified</span>
                <?php else: ?>
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-700">Not verified</span>
                <?php endif; ?>
            </div>

            <p class="text-sm text-slate-500 mt-4">Your registered phone number</p>
            <p class="font-semibold text-slate-900"><?= av_customer_security_h((string) $user['phone_number']) ?></p>

            <?php if (!empty($phoneVerification['verified'])): ?>
                <div class="mt-4 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800">
                    Verified on
                    <strong><?= av_customer_security_h(date('d M Y, H:i', strtotime((string) $phoneVerification['verified_at']))) ?></strong>.
                    Wallet top-ups must use this registered number.
                </div>
            <?php elseif (!$phoneFullyAuthenticated): ?>
                <p class="mt-4 text-sm text-amber-800">Complete secure sign-in before verifying your registered phone number.</p>
            <?php elseif (!$reauthenticated): ?>
                <p class="text-sm text-slate-600 mt-3">Confirm your account password before requesting a phone verification code.</p>
                <form method="post" class="mt-4 space-y-3">
                    <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                    <input type="hidden" name="action" value="reauthenticate">
                    <label for="phone_reauth_password" class="block text-sm font-semibold text-slate-700">Current account password</label>
                    <input id="phone_reauth_password" type="password" name="current_password" autocomplete="current-password" required class="w-full max-w-sm rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
                    <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Confirm password</button>
                </form>
            <?php else: ?>
                <p class="text-sm text-slate-600 mt-3">Verify this number to enable wallet top-ups. Phone-number changes are not available here.</p>

                <form method="post" class="mt-4">
                    <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                    <input type="hidden" name="action" value="send_phone_otp">
                    <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Send verification code</button>
                </form>

                <form method="post" class="mt-4 space-y-3">
                    <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                    <input type="hidden" name="action" value="verify_phone_otp">
                    <label for="phone_otp" class="block text-sm font-semibold text-slate-700">Six-digit SMS verification code</label>
                    <input id="phone_otp" name="phone_otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required class="w-full max-w-xs rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
                    <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white hover:bg-slate-700">Verify phone number</button>
                </form>
                <p class="mt-3 text-xs text-slate-500">Codes expire after five minutes and allow up to five attempts. SMS provider acceptance does not guarantee handset delivery.</p>
            <?php endif; ?>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-slate-400">02 · Email verification</p>
                    <h2 class="text-lg font-bold text-slate-900 mt-1">Verified email address</h2>
                </div>
                <?php if (!empty($state['email_verified_at'])): ?>
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">Verified</span>
                <?php else: ?>
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-700">Not verified</span>
                <?php endif; ?>
            </div>

            <p class="text-sm text-slate-500 mt-4">Your registered email</p>
            <p class="font-semibold text-slate-900 break-all"><?= av_customer_security_h((string) $user['email']) ?></p>

            <?php if (!empty($state['email_verified_at'])): ?>
                <div class="mt-4 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800">
                    Email verification completed on
                    <strong><?= av_customer_security_h(date('d M Y, H:i', strtotime((string) $state['email_verified_at']))) ?></strong>.
                </div>
            <?php else: ?>
                <p class="text-sm text-slate-600 mt-3">Verify your email to enable authenticator protection and access financial features.</p>
                <form method="post" class="mt-4">
                    <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                    <input type="hidden" name="action" value="send_email">
                    <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Send verification email</button>
                </form>
            <?php endif; ?>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6 shadow-sm">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-slate-400">03 · Two-factor authentication</p>
                    <h2 class="text-lg font-bold text-slate-900 mt-1">Authenticator app</h2>
                </div>
                <?php if (!empty($state['totp_enabled_at'])): ?>
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">Enabled</span>
                <?php else: ?>
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-700">Not enabled</span>
                <?php endif; ?>
            </div>

            <?php if (!empty($state['totp_enabled_at'])): ?>
                <p class="text-sm text-slate-600 mt-4">Your account is protected by an authenticator app.</p>
                <div class="mt-4 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800">
                    Enabled on
                    <strong><?= av_customer_security_h(date('d M Y, H:i', strtotime((string) $state['totp_enabled_at']))) ?></strong>.
                </div>
                <p class="text-xs text-slate-500 mt-3">To request an authenticator reset, contact AvenPay Support. Do not share your authenticator code or recovery codes.</p>

            <?php elseif (!$reauthenticated): ?>
                <p class="text-sm text-slate-600 mt-3">Add an extra layer of protection. Confirm your current password before setting up your authenticator.</p>
                <form method="post" class="mt-4 space-y-3">
                    <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                    <input type="hidden" name="action" value="reauthenticate">
                    <label for="current_password" class="block text-sm font-semibold text-slate-700">Current account password</label>
                    <input id="current_password" type="password" name="current_password" autocomplete="current-password" required class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:border-teal-600 focus:outline-none">
                    <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Confirm password</button>
                </form>

            <?php elseif ($secretForDisplay === ''): ?>
                <p class="text-sm text-slate-600 mt-3">Your password has been confirmed. You can now start authenticator setup.</p>
                <form method="post" class="mt-4">
                    <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                    <input type="hidden" name="action" value="start_totp">
                    <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Set up authenticator</button>
                </form>

            <?php else: ?>
                <div class="mt-4 space-y-3">
                    <?php if ($qrDataUri !== ''): ?>
                        <div class="inline-block rounded-xl border border-slate-200 bg-white p-3">
                            <img src="<?= htmlspecialchars($qrDataUri, ENT_QUOTES, 'UTF-8') ?>" width="276" height="276" alt="Authenticator enrollment QR code" class="block h-auto max-w-full">
                        </div>
                        <p class="text-xs text-slate-500">Scan this QR code with your authenticator app. Keep it private.</p>
                    <?php endif; ?>

                    <p class="text-sm font-semibold text-slate-800">Manual setup key</p>
                    <code class="block break-all rounded-xl bg-slate-100 p-3 font-mono text-sm text-slate-800"><?= av_customer_security_h($secretForDisplay) ?></code>
                    <p class="text-xs text-slate-500">Account: <?= av_customer_security_h((string) $user['email']) ?> · Issuer: AvenPay</p>
                    <p class="text-sm font-semibold text-slate-800">Provisioning URI</p>
                    <code class="block break-all rounded-xl bg-slate-100 p-3 font-mono text-xs text-slate-700"><?= av_customer_security_h($provisioningUri) ?></code>

                    <?php if (empty($state['email_verified_at'])): ?>
                        <p class="rounded-xl bg-amber-50 p-3 text-sm text-amber-800">Verify your email before confirming authenticator enrollment.</p>
                    <?php else: ?>
                        <form method="post" class="space-y-3">
                            <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                            <input type="hidden" name="action" value="confirm_totp">
                            <label for="totp_code" class="block text-sm font-semibold text-slate-700">Current six-digit authenticator code</label>
                            <input id="totp_code" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required class="w-full max-w-xs rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:border-teal-600 focus:outline-none">
                            <button type="submit" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-800">Confirm and enable authenticator</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

    </div>

    <?php if (!empty($state['totp_enabled_at']) && !empty($state['totp_secret_encrypted'])): ?>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6 shadow-sm">
            <div>
                <p class="text-xs font-bold uppercase tracking-wide text-slate-400">04 · Account recovery</p>
                <h2 class="text-lg font-bold text-slate-900 mt-1">Recovery codes</h2>
                <p class="text-sm text-slate-600 mt-2">Recovery codes can help you regain access if you cannot use your authenticator. Generating a new set invalidates every previous recovery code.</p>
            </div>

            <?php if (
                (int) ($_SESSION['user_id'] ?? 0) === $userId &&
                (int) ($_SESSION['customer_mfa_authenticated_user_id'] ?? 0) === $userId
            ): ?>
                <?php if (!$reauthenticated): ?>
                    <div class="mt-4 rounded-xl bg-slate-50 p-4">
                        <p class="text-sm text-slate-600 mb-3">Confirm your account password before managing recovery codes.</p>
                        <form method="post" class="space-y-3">
                            <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                            <input type="hidden" name="action" value="reauthenticate">
                            <label for="recovery_password" class="block text-sm font-semibold text-slate-700">Current account password</label>
                            <input id="recovery_password" type="password" name="current_password" autocomplete="current-password" required class="w-full max-w-sm rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
                            <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white hover:bg-slate-700">Confirm password</button>
                        </form>
                    </div>
                <?php else: ?>
                    <form method="post" class="mt-4 rounded-xl bg-slate-50 p-4 space-y-3">
                        <input type="hidden" name="csrf_token" value="<?= av_customer_security_h($csrf) ?>">
                        <input type="hidden" name="action" value="regenerate_recovery">
                        <label for="recovery_totp" class="block text-sm font-semibold text-slate-700">Fresh six-digit authenticator code</label>
                        <input id="recovery_totp" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required class="w-full max-w-sm rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
                        <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white hover:bg-slate-700">Regenerate recovery codes</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <p class="mt-4 text-sm text-slate-500">Sign in fully to manage your recovery codes.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="rounded-2xl border border-slate-200 bg-slate-50 p-5 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <h2 class="font-bold text-slate-900">Need help with account security?</h2>
                <p class="text-sm text-slate-600 mt-1">Contact AvenPay Support for help with authenticator resets or account-security concerns.</p>
            </div>
            <a href="mailto:support@avenpay.co.ke?subject=AvenPay%20Account%20Security%20Support" class="inline-flex items-center justify-center rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 hover:bg-slate-100">
                Contact Support
            </a>
        </div>
        <p class="text-xs text-slate-500 mt-4">Never send your password, authenticator code or recovery codes to anyone. AvenPay Support will never ask you to share them.</p>
    </section>

</div>

<?php if ((isset($_GET['enrolled']) || isset($_GET['recovery'])) && $recoveryCodes): ?>
<script>
(() => {
    const button = document.getElementById('downloadRecoveryCodes');
    if (!button) return;

    const codes = <?= json_encode(
        array_values($recoveryCodes),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ) ?>;

    button.addEventListener('click', () => {
        const content = 'AvenPay account recovery codes\n'
            + 'Store these codes securely. Each code can be used once.\n\n'
            + codes.join('\n')
            + '\n';

        const blob = new Blob([content], {type: 'text/plain;charset=utf-8'});
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'avenpay-recovery-codes.txt';
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../frame/footer.php'; ?>
