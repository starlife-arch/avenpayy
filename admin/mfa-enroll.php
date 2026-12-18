<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/admin_auth.php';
av_admin_session_start();

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/admin_mfa.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$error = '';
$success = '';
$setup = null;
$recoveryCodes = [];
$pending = av_admin_pending_get($conn);

if (!$pending || $pending['mode'] !== 'setup') {
    http_response_code(403);
    $error = 'Your administrator setup session is missing or expired. Please sign in again.';
} else {
    $adminId = (int) $pending['id'];
    $state = av_admin_mfa_state($conn, $adminId);

    if (!$state['email_verified']) {
        header('Location: /admin/mfa-setup');
        exit;
    }

    if ($state['totp_enabled']) {
        $savedCodes = $_SESSION['admin_recovery_codes'] ?? null;
        $savedAdminId = (int) ($_SESSION['admin_recovery_admin_id'] ?? 0);

        if (is_array($savedCodes) && $savedAdminId === $adminId && count($savedCodes) > 0) {
            $recoveryCodes = $savedCodes;
        } else {
            av_admin_pending_clear();
            header('Location: /admin/');
            exit;
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!av_admin_csrf_valid($_POST['admin_csrf_token'] ?? null)) {
            $error = 'Your security session expired. Refresh this page and try again.';
        } elseif (($_POST['action'] ?? '') === 'verify_code') {
            $code = trim((string) ($_POST['totp_code'] ?? ''));

            if (!preg_match('/\A[0-9]{6}\z/', $code)) {
                $error = 'Enter the six-digit code shown in your authenticator app.';
            } else {
                try {
                    av_rate_limit_or_die('admin_mfa_enroll_' . $adminId, 5, 300);

                    $result = av_admin_mfa_complete_enrollment($conn, $adminId, $code);
                    $recoveryCodes = $result['recovery_codes'] ?? [];

                    if (count($recoveryCodes) !== 10) {
                        throw new RuntimeException('Unexpected recovery code count.');
                    }

                    $_SESSION['admin_recovery_codes'] = $recoveryCodes;
                    $_SESSION['admin_recovery_admin_id'] = $adminId;

                    // Enrollment is now complete; do not attempt to begin it again.
                    $state['totp_enabled'] = true;
                    $setup = null;

                    $success = 'Authenticator verification succeeded. Save these recovery codes before continuing.';
                } catch (Throwable $e) {
                    error_log('Admin MFA enrollment verification failed for admin ID ' . $adminId);
                    $error = 'The code could not be verified. Check your authenticator app and try again.';
                }
            }
        } else {
            $error = 'Invalid request.';
        }
    }

    if (!$state['totp_enabled']) {
        try {
            $setup = av_admin_mfa_begin_enrollment($conn, $adminId);
        } catch (Throwable $e) {
            error_log('Admin MFA enrollment setup failed for admin ID ' . $adminId);
            $error = 'We could not prepare authenticator enrollment. Please try again later.';
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
        && ($_POST['action'] ?? '') === 'acknowledge_recovery'
        && $error === '') {

        if (!av_admin_csrf_valid($_POST['admin_csrf_token'] ?? null)) {
            $error = 'Your security session expired. Refresh this page and try again.';
        } else {
            $savedCodes = $_SESSION['admin_recovery_codes'] ?? null;
            $savedAdminId = (int) ($_SESSION['admin_recovery_admin_id'] ?? 0);

            if (!is_array($savedCodes) || count($savedCodes) !== 10 || $savedAdminId !== $adminId) {
                $error = 'Recovery code confirmation is unavailable. Sign in again to continue.';
            } else {
                unset($_SESSION['admin_recovery_codes'], $_SESSION['admin_recovery_admin_id']);
                av_admin_session_finalize($adminId, (string) $pending['username']);
                header('Location: /admin/');
                exit;
            }
        }
    }
}

$csrf = htmlspecialchars(av_admin_csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$secretDisplay = $setup
    ? htmlspecialchars((string) $setup['secret'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Authenticator Setup - AvenPay</title>
    <link rel="icon" href="/brand/avenpay-icon.svg?v=3" sizes="any">
    <link rel="icon" href="/icon.png?v=3" type="image/png">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; padding: 24px;
            display: grid; place-items: center;
            background: #f1f5f9; color: #0f172a;
            font-family: system-ui, -apple-system, Segoe UI, sans-serif;
        }
        .card {
            width: 100%; max-width: 520px; padding: 32px;
            background: #fff; border: 1px solid #dbe3ec;
            border-radius: 8px; box-shadow: 0 18px 45px rgba(15,23,42,.08);
        }
        .mark {
            width: 48px; height: 48px; display: grid; place-items: center;
            margin: 0 auto 18px; border-radius: 8px;
            background: #e6fbf4; color: #087f61; font-size: 23px;
        }
        h1 { margin: 0 0 10px; text-align: center; font-size: 21px; }
        h2 { margin: 24px 0 8px; font-size: 16px; }
        .intro {
            margin: 0 0 22px; color: #64748b; text-align: center;
            font-size: 14px; line-height: 1.6;
        }
        .steps { color: #334155; font-size: 14px; line-height: 1.8; padding-left: 21px; }
        .key {
            display: block; padding: 14px; margin: 12px 0;
            border: 1px solid #cbd5e1; border-radius: 6px;
            background: #f8fafc; color: #0f172a;
            font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
            font-size: 14px; font-weight: 700; overflow-wrap: anywhere;
            text-align: center; user-select: all;
        }
        .notice {
            padding: 12px; margin: 16px 0; border-radius: 6px;
            font-size: 14px; line-height: 1.5;
        }
        .error { background: #fff1f2; border: 1px solid #fecdd3; color: #9f1239; }
        .success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        label { display: block; margin: 18px 0 7px; font-size: 13px; font-weight: 700; }
        input[type="text"] {
            width: 100%; padding: 13px 14px; border: 1px solid #cbd5e1;
            border-radius: 6px; font-size: 20px; letter-spacing: 5px;
            text-align: center;
        }
        .button {
            display: block; width: 100%; padding: 13px 16px;
            margin-top: 14px; border: 0; border-radius: 6px;
            background: #079b78; color: #fff; font-weight: 700;
            font-size: 14px; text-align: center; text-decoration: none;
            cursor: pointer;
        }
        .button:hover { background: #067f63; }
        .codes {
            display: grid; grid-template-columns: 1fr 1fr;
            gap: 9px; padding: 14px; margin: 16px 0;
            background: #f8fafc; border: 1px solid #cbd5e1;
            border-radius: 6px;
        }
        .codes code {
            padding: 7px; text-align: center; font-size: 13px;
            font-weight: 700; color: #0f172a;
        }
        .warning { color: #9f1239; font-size: 13px; line-height: 1.6; }
        .secondary {
            display: block; margin-top: 18px; text-align: center;
            color: #475569; font-size: 13px; text-decoration: none;
        }
        @media (max-width: 520px) {
            body { padding: 14px; }
            .card { padding: 24px 20px; }
        }
    </style>
</head>
<body>
<main class="card">
    <div class="mark" aria-hidden="true">🔐</div>
    <h1>Authenticator Setup</h1>
    <p class="intro">Secure your AvenPay administrator account with a time-based authenticator.</p>

    <?php if ($error !== ''): ?>
        <div class="notice error"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="notice success"><?= htmlspecialchars($success, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if (count($recoveryCodes) === 10): ?>
        <h2>Your recovery codes</h2>
        <p class="warning">
            Save these codes somewhere secure. Each code can be used once if you lose access to your authenticator.
            This is the only time these codes will be displayed. Do not share them.
        </p>
        <div class="codes">
            <?php foreach ($recoveryCodes as $recoveryCode): ?>
                <code><?= htmlspecialchars((string) $recoveryCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></code>
            <?php endforeach; ?>
        </div>
        <form method="post" action="/admin/mfa-enroll">
            <input type="hidden" name="admin_csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="acknowledge_recovery">
            <button class="button" type="submit">I Have Saved My Recovery Codes</button>
        </form>

    <?php elseif ($setup): ?>
        <ol class="steps">
            <li>Open Google Authenticator, Microsoft Authenticator, 1Password, or another TOTP-compatible app.</li>
            <li>Add a new account and choose the option to enter a setup key manually.</li>
            <li>Enter the account label <strong>AvenPay Administrator</strong> and this key:</li>
        </ol>

        <div class="key"><?= $secretDisplay ?></div>

        <p class="intro" style="margin-top:10px">
            Choose time-based verification (TOTP), six digits, with a 30-second interval.
        </p>

        <form method="post" action="/admin/mfa-enroll" autocomplete="off">
            <input type="hidden" name="admin_csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="verify_code">
            <label for="totp_code">Six-digit authenticator code</label>
            <input
                id="totp_code"
                name="totp_code"
                type="text"
                inputmode="numeric"
                pattern="[0-9]{6}"
                minlength="6"
                maxlength="6"
                autocomplete="one-time-code"
                required
                placeholder="000000"
            >
            <button class="button" type="submit">Verify and Enable Authenticator</button>
        </form>
    <?php endif; ?>

    <a class="secondary" href="/admin/logout">Cancel and sign out</a>
</main>
</body>
</html>
