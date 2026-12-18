<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/admin_auth.php';
av_admin_session_start();

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/security.php';
require_once __DIR__ . '/../lib/admin_mfa.php';
require_once __DIR__ . '/../lib/login_monitor.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$error = '';
$pending = av_admin_pending_get($conn);
$adminId = 0;

if (!$pending || $pending['mode'] !== 'challenge') {
    http_response_code(403);
    $error = 'Your administrator sign-in session is missing or expired. Please sign in again.';
} else {
    $adminId = (int) $pending['id'];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!av_admin_csrf_valid($_POST['admin_csrf_token'] ?? null)) {
            $error = 'Your security session expired. Refresh the page and try again.';
        } else {
            $remoteIp = substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
            $adminIdentity = $adminId . '|' . $remoteIp;

            $adminAllowed = av_rate_limit(
                'admin_mfa_login_' . $adminId,
                5,
                300,
                $adminIdentity
            );

            $ipAllowed = av_rate_limit(
                'admin_mfa_login_ip',
                20,
                300,
                $remoteIp
            );

            if (!$adminAllowed || !$ipAllowed) {
                http_response_code(429);
                header('Retry-After: 300');
                $error = 'Too many verification attempts. Wait five minutes before trying again.';
            } else {
                $code = trim((string) ($_POST['verification_code'] ?? ''));

                $isTotp = preg_match('/\A[0-9]{6}\z/', $code) === 1;
                $isRecoveryCode = preg_match('/\A[A-Fa-f0-9-]{16,32}\z/', $code) === 1;

                if (!$isTotp && !$isRecoveryCode) {
                    $error = 'Enter a six-digit authenticator code or one unused recovery code.';
                } else {
                    try {
                        if (av_admin_mfa_verify_login_code($conn, $adminId, $code)) {
                            av_admin_session_finalize(
                                $adminId,
                                (string) $pending['username']
                            );

                            av_record_successful_login($conn, 'admin', $adminId);

                            header('Location: /admin/');
                            exit;
                        }

                        $error = 'The code is invalid, expired, or has already been used. Try again.';
                    } catch (Throwable $e) {
                        error_log('Admin MFA challenge failed for admin ID ' . $adminId);
                        $error = 'Verification could not be completed. Please try again.';
                    }
                }
            }
        }
    }
}

$csrf = htmlspecialchars(
    av_admin_csrf_token(),
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Administrator Verification - AvenPay</title>
    <link rel="icon" href="/brand/avenpay-icon.svg?v=3" sizes="any">
    <link rel="icon" href="/icon.png?v=3" type="image/png">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            padding: 24px;
            display: grid;
            place-items: center;
            background: #f1f5f9;
            color: #0f172a;
            font-family: system-ui, -apple-system, Segoe UI, sans-serif;
        }
        .card {
            width: 100%;
            max-width: 460px;
            padding: 32px;
            background: #fff;
            border: 1px solid #dbe3ec;
            border-radius: 8px;
            box-shadow: 0 18px 45px rgba(15,23,42,.08);
        }
        .mark {
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            margin: 0 auto 18px;
            border-radius: 8px;
            background: #e6fbf4;
            color: #087f61;
            font-size: 23px;
        }
        h1 {
            margin: 0 0 10px;
            text-align: center;
            font-size: 21px;
        }
        .intro {
            margin: 0 0 22px;
            color: #64748b;
            text-align: center;
            font-size: 14px;
            line-height: 1.6;
        }
        .notice {
            padding: 12px;
            margin: 16px 0;
            border-radius: 6px;
            background: #fff1f2;
            border: 1px solid #fecdd3;
            color: #9f1239;
            font-size: 14px;
            line-height: 1.5;
        }
        label {
            display: block;
            margin: 18px 0 7px;
            font-size: 13px;
            font-weight: 700;
        }
        input {
            width: 100%;
            padding: 13px 14px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 19px;
            letter-spacing: 3px;
            text-align: center;
        }
        input:focus {
            outline: 2px solid #079b78;
            outline-offset: 2px;
        }
        .button {
            display: block;
            width: 100%;
            padding: 13px 16px;
            margin-top: 16px;
            border: 0;
            border-radius: 6px;
            background: #079b78;
            color: #fff;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
        }
        .button:hover { background: #067f63; }
        .help {
            margin: 18px 0 0;
            color: #64748b;
            font-size: 13px;
            line-height: 1.6;
        }
        .secondary {
            display: block;
            margin-top: 18px;
            text-align: center;
            color: #475569;
            font-size: 13px;
            text-decoration: none;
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
    <h1>Administrator Verification</h1>
    <p class="intro">
        Enter the six-digit code from your authenticator app to finish signing in.
    </p>

    <?php if ($error !== ''): ?>
        <div class="notice" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($pending && $pending['mode'] === 'challenge'): ?>
        <form method="post" action="/admin/mfa-challenge" autocomplete="off">
            <input type="hidden" name="admin_csrf_token" value="<?= $csrf ?>">

            <label for="verification_code">
                Authenticator or recovery code
            </label>
            <input
                id="verification_code"
                name="verification_code"
                type="text"
                inputmode="text"
                autocomplete="one-time-code"
                maxlength="32"
                required
                autofocus
                placeholder="Enter your code"
            >

            <button class="button" type="submit">Verify and Sign In</button>
        </form>

        <p class="help">
            If you cannot access your authenticator, enter one of your unused
            recovery codes. Each recovery code can only be used once.
        </p>
    <?php else: ?>
        <a class="button" href="/admin/">Return to Administrator Sign In</a>
    <?php endif; ?>

    <a class="secondary" href="/admin/logout">Cancel and sign out</a>
</main>
</body>
</html>
