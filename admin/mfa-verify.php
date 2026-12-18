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
$success = false;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$token = '';

if ($method === 'GET') {
    $token = trim((string) ($_GET['token'] ?? ''));
} elseif ($method === 'POST') {
    $token = trim((string) ($_POST['token'] ?? ''));
} else {
    http_response_code(405);
    header('Allow: GET, POST');
    $error = 'This request method is not supported.';
}

$tokenValidFormat = preg_match('/\A[a-fA-F0-9]{64}\z/', $token) === 1;

if ($method === 'POST' && $error === '') {
    if (!av_admin_csrf_valid($_POST['admin_csrf_token'] ?? null)) {
        $error = 'Your security session expired. Reload this page and try again.';
    } elseif (!$tokenValidFormat) {
        $error = 'This verification link is invalid or incomplete.';
    } else {
        try {
            $success = av_admin_mfa_verify_email_token($conn, $token);

            if (!$success) {
                $error = 'This verification link is invalid, expired, or has already been used. Request a new link from the administrator sign-in page.';
            }
        } catch (Throwable $e) {
            error_log('Admin MFA email verification failed.');
            $error = 'We could not complete email verification. Please try again later.';
        }
    }
} elseif ($method === 'GET' && !$tokenValidFormat && $error === '') {
    $error = 'This verification link is invalid or incomplete.';
}

$pending = null;
if ($success) {
    $pending = av_admin_pending_get($conn);
}

$csrf = av_admin_csrf_token();
$escapedToken = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$escapedCsrf = htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Verify Administrator Email - AvenPay</title>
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
        h1 { margin: 0 0 10px; text-align: center; font-size: 21px; }
        .intro {
            margin: 0 0 24px; color: #64748b; text-align: center;
            font-size: 14px; line-height: 1.6;
        }
        .notice {
            padding: 12px; margin: 18px 0; border-radius: 6px;
            font-size: 14px; line-height: 1.5;
        }
        .error { background: #fff1f2; border: 1px solid #fecdd3; color: #9f1239; }
        .success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .button {
            display: block; width: 100%; padding: 13px 16px;
            border: 0; border-radius: 6px; background: #079b78;
            color: #fff; font-weight: 700; font-size: 14px;
            text-align: center; text-decoration: none; cursor: pointer;
        }
        .button:hover { background: #067f63; }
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
    <div class="mark" aria-hidden="true">✉</div>
    <h1>Verify Administrator Email</h1>
    <p class="intro">
        Confirm that you control the email address registered to this AvenPay administrator account.
    </p>

    <?php if ($error !== ''): ?>
        <div class="notice error">
            <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="notice success">
            Your administrator email address has been verified successfully.
        </div>

        <?php if ($pending && $pending['mode'] === 'setup'): ?>
            <p class="intro">Continue to authenticator enrollment to finish securing your administrator account.</p>
            <a class="button" href="/admin/mfa-enroll">Continue to Authenticator Setup</a>
        <?php else: ?>
            <p class="intro">Your email is verified. Sign in to continue administrator security setup or authentication.</p>
            <a class="button" href="/admin/">Continue to Administrator Sign In</a>
        <?php endif; ?>

    <?php elseif ($tokenValidFormat && $method === 'GET' && $error === ''): ?>
        <div class="notice">
            For your security, opening this link does not complete verification automatically.
            Confirm below to verify your email address.
        </div>

        <form method="post" action="/admin/mfa-verify">
            <input type="hidden" name="token" value="<?= $escapedToken ?>">
            <input type="hidden" name="admin_csrf_token" value="<?= $escapedCsrf ?>">
            <button class="button" type="submit">Confirm Email Address</button>
        </form>

    <?php endif; ?>

    <a class="secondary" href="/admin/">Return to Administrator Sign In</a>
</main>
</body>
</html>
