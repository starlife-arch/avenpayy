<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/admin_auth.php';
av_admin_session_start();

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/admin_mfa.php';

$error = '';
$success = '';
$pending = av_admin_pending_get($conn);

if (!$pending || $pending['mode'] !== 'setup') {
    http_response_code(403);
    $error = 'Your administrator setup session is missing or expired. Please sign in again.';
} else {
    $state = av_admin_mfa_state($conn, (int) $pending['id']);

    if ($state['totp_enabled'] && $state['email_verified']) {
        av_admin_pending_clear();
        header('Location: /admin/');
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!av_admin_csrf_valid($_POST['admin_csrf_token'] ?? null)) {
            $error = 'Your security session expired. Refresh this page and try again.';
        } elseif (($_POST['action'] ?? '') !== 'send_verification') {
            $error = 'Invalid request.';
        } elseif ($state['email_verified']) {
            $error = 'This administrator email is already verified.';
        } else {
            try {
                av_rate_limit_or_die('admin_mfa_email_' . (int) $pending['id'], 3, 900);

                if (av_admin_mfa_send_email_verification($conn, (int) $pending['id'])) {
                    $success = 'A verification link has been sent to your registered administrator email. The link expires in 30 minutes.';
                } else {
                    $error = 'We could not send the verification email. Please try again later or contact support.';
                }
            } catch (Throwable $e) {
                error_log('Admin MFA verification email request failed for admin ID ' . (int) $pending['id']);
                $error = 'We could not process that request. Please try again later.';
            }
        }

        $state = av_admin_mfa_state($conn, (int) $pending['id']);
    }
}

$csrf = av_admin_csrf_token();
$email = $pending ? (string) $pending['email'] : '';
$emailDisplay = $email !== ''
    ? htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Administrator Security Setup - AvenPay</title>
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
            width: 100%; max-width: 480px; padding: 32px;
            background: #fff; border: 1px solid #dbe3ec;
            border-radius: 8px; box-shadow: 0 18px 45px rgba(15,23,42,.08);
        }
        .mark {
            width: 48px; height: 48px; display: grid; place-items: center;
            margin: 0 auto 18px; border-radius: 8px;
            background: #e6fbf4; color: #087f61; font-size: 23px;
        }
        h1 { margin: 0 0 8px; text-align: center; font-size: 21px; }
        .intro { margin: 0 0 24px; color: #64748b; text-align: center; font-size: 14px; line-height: 1.6; }
        .email { padding: 12px; margin: 18px 0; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; overflow-wrap: anywhere; }
        .notice { padding: 12px; margin: 16px 0; border-radius: 6px; font-size: 14px; line-height: 1.5; }
        .error { background: #fff1f2; border: 1px solid #fecdd3; color: #9f1239; }
        .success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .button {
            display: block; width: 100%; padding: 13px 16px;
            border: 0; border-radius: 6px; background: #079b78;
            color: #fff; font-weight: 700; font-size: 14px;
            text-align: center; text-decoration: none; cursor: pointer;
        }
        .button:hover { background: #067f63; }
        .secondary { display: block; margin-top: 18px; text-align: center; color: #475569; font-size: 13px; text-decoration: none; }
        .steps { color: #334155; font-size: 14px; line-height: 1.8; padding-left: 20px; }
        @media (max-width: 520px) { body { padding: 14px; } .card { padding: 24px 20px; } }
    </style>
</head>
<body>
<main class="card">
    <div class="mark" aria-hidden="true">🛡</div>
    <h1>Secure Administrator Access</h1>
    <p class="intro">Before accessing the AvenPay administration portal, complete email verification and authenticator setup.</p>

    <?php if ($error !== ''): ?>
        <div class="notice error"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="notice success"><?= htmlspecialchars($success, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($pending && $pending['mode'] === 'setup'): ?>
        <p><strong>Administrator email address</strong></p>
        <div class="email"><?= $emailDisplay ?></div>

        <?php if (empty($state['email_verified'])): ?>
            <p class="intro" style="text-align:left;margin-bottom:16px">
                Verify this address first. We will send a single-use verification link that expires after 30 minutes.
            </p>
            <form method="post" action="/admin/mfa-setup">
                <input type="hidden" name="admin_csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="send_verification">
                <button class="button" type="submit">Send Verification Email</button>
            </form>
        <?php else: ?>
            <div class="notice success">Your administrator email is verified.</div>
            <ol class="steps">
                <li>Open the authenticator enrollment page.</li>
                <li>Connect your authenticator app using the displayed setup key.</li>
                <li>Confirm a current six-digit authenticator code.</li>
                <li>Save the recovery codes shown at the end.</li>
            </ol>
            <a class="button" href="/admin/mfa-enroll">Continue to Authenticator Setup</a>
        <?php endif; ?>
    <?php endif; ?>

    <a class="secondary" href="/admin/logout">Cancel and sign out</a>
</main>
</body>
</html>
