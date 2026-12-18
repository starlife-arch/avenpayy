<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (empty($_SESSION['contact_change_verify_csrf'])) {
    $_SESSION['contact_change_verify_csrf'] = bin2hex(random_bytes(32));
}

function contact_change_page(string $title, string $message, bool $success = false): void
{
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $color = $success ? '#047857' : '#b91c1c';

    echo '<!doctype html><html lang="en"><head>';
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow">';
    echo '<title>' . $safeTitle . ' - AvenPay</title>';
    echo '</head><body style="font-family:Arial,sans-serif;background:#f8fafc;padding:32px;color:#1e293b">';
    echo '<main style="max-width:560px;margin:48px auto;background:white;border:1px solid #e2e8f0;border-radius:16px;padding:28px">';
    echo '<h1 style="color:' . $color . '">' . $safeTitle . '</h1>';
    echo '<p>' . $safeMessage . '</p>';
    echo '<p><a href="/login.php">Return to AvenPay</a></p>';
    echo '</main></body></html>';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$token = trim((string)($method === 'POST'
    ? ($_POST['token'] ?? '')
    : ($_GET['token'] ?? '')
));

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    http_response_code(400);
    contact_change_page('Invalid verification link', 'This email verification link is invalid.');
    exit;
}

$tokenHash = hash('sha256', $token);

if ($method === 'GET') {
    $stmt = $conn->prepare(
        "SELECT new_email
         FROM customer_contact_change_tokens
         WHERE token_hash = ?
           AND used_at IS NULL
           AND expires_at > NOW()
         LIMIT 1"
    );
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $pending = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pending) {
        http_response_code(410);
        contact_change_page('Link expired or already used', 'This verification link is expired, invalid, or has already been used. Please start a new email-change request from your AvenPay profile.');
        exit;
    }

    $safeEmail = htmlspecialchars((string)$pending['new_email'], ENT_QUOTES, 'UTF-8');
    $safeToken = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
    $safeCsrf = htmlspecialchars(
        (string)$_SESSION['contact_change_verify_csrf'],
        ENT_QUOTES,
        'UTF-8'
    );

    echo '<!doctype html><html lang="en"><head>';
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow">';
    echo '<title>Confirm email change - AvenPay</title></head>';
    echo '<body style="font-family:Arial,sans-serif;background:#f8fafc;padding:32px;color:#1e293b">';
    echo '<main style="max-width:560px;margin:48px auto;background:white;border:1px solid #e2e8f0;border-radius:16px;padding:28px">';
    echo '<h1>Confirm your new email address</h1>';
    echo '<p>You requested to change your AvenPay account email to <strong>' . $safeEmail . '</strong>.</p>';
    echo '<p>Your account email will be updated only after you confirm below.</p>';
    echo '<form method="post" action="/user/verify-contact-email.php">';
    echo '<input type="hidden" name="token" value="' . $safeToken . '">';
    echo '<input type="hidden" name="csrf_token" value="' . $safeCsrf . '">';
    echo '<button type="submit" style="padding:12px 20px;background:#0d9488;color:white;border:0;border-radius:8px;font-weight:bold;cursor:pointer">Confirm email change</button>';
    echo '</form></main></body></html>';
    exit;
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    contact_change_page('Method not allowed', 'Please use the verification link sent to your email.');
    exit;
}

$submittedCsrf = (string)($_POST['csrf_token'] ?? '');
$sessionCsrf = (string)($_SESSION['contact_change_verify_csrf'] ?? '');

if (
    $submittedCsrf === '' ||
    $sessionCsrf === '' ||
    !hash_equals($sessionCsrf, $submittedCsrf)
) {
    http_response_code(403);
    contact_change_page('Security check failed', 'Refresh the verification link and try again.');
    exit;
}

$userId = 0;
$oldEmail = '';
$newEmail = '';
$username = '';

try {
    $conn->begin_transaction();

    $stmt = $conn->prepare(
        "SELECT id, user_id, old_email, new_email
         FROM customer_contact_change_tokens
         WHERE token_hash = ?
           AND used_at IS NULL
           AND expires_at > NOW()
         LIMIT 1
         FOR UPDATE"
    );
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $pending = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pending) {
        $conn->rollback();
        http_response_code(410);
        contact_change_page('Link expired or already used', 'This verification link is expired, invalid, or has already been used. Please start a new request from your AvenPay profile.');
        exit;
    }

    $tokenId = (int)$pending['id'];
    $userId = (int)$pending['user_id'];
    $oldEmail = (string)$pending['old_email'];
    $newEmail = (string)$pending['new_email'];

    $userStmt = $conn->prepare(
        "SELECT username, email
         FROM users
         WHERE id = ?
         LIMIT 1
         FOR UPDATE"
    );
    $userStmt->bind_param('i', $userId);
    $userStmt->execute();
    $user = $userStmt->get_result()->fetch_assoc();
    $userStmt->close();

    if (!$user || !hash_equals((string)$user['email'], $oldEmail)) {
        $conn->rollback();
        http_response_code(409);
        contact_change_page('Request no longer valid', 'Your account email has changed since this request was made. Start a new request from your AvenPay profile.');
        exit;
    }

    $username = (string)$user['username'];

    $unique = $conn->prepare(
        "SELECT id
         FROM users
         WHERE email = ? AND id <> ?
         LIMIT 1"
    );
    $unique->bind_param('si', $newEmail, $userId);
    $unique->execute();
    $duplicate = $unique->get_result()->fetch_assoc();
    $unique->close();

    if ($duplicate) {
        $conn->rollback();
        http_response_code(409);
        contact_change_page('Email address unavailable', 'This email address is now associated with another account. Start a new request with a different address.');
        exit;
    }

    $updateUser = $conn->prepare("UPDATE users SET email = ? WHERE id = ?");
    $updateUser->bind_param('si', $newEmail, $userId);
    $updateUser->execute();

    if ($updateUser->affected_rows !== 1) {
        $updateUser->close();
        throw new RuntimeException('Customer email update did not affect exactly one row.');
    }
    $updateUser->close();

    // The new address has now been verified. Preserve the user's TOTP enrollment.
    $mfa = $conn->prepare(
        "INSERT INTO account_mfa
            (account_type, account_id, email_verified_at)
         VALUES ('customer', ?, CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE
            email_verified_at = CURRENT_TIMESTAMP,
            updated_at = CURRENT_TIMESTAMP"
    );
    $mfa->bind_param('i', $userId);
    $mfa->execute();
    $mfa->close();

    $consume = $conn->prepare(
        "UPDATE customer_contact_change_tokens
         SET used_at = NOW()
         WHERE id = ? AND used_at IS NULL"
    );
    $consume->bind_param('i', $tokenId);
    $consume->execute();

    if ($consume->affected_rows !== 1) {
        $consume->close();
        throw new RuntimeException('Contact-change token could not be consumed.');
    }
    $consume->close();

    $invalidateOthers = $conn->prepare(
        "UPDATE customer_contact_change_tokens
         SET used_at = NOW()
         WHERE user_id = ?
           AND id <> ?
           AND used_at IS NULL"
    );
    $invalidateOthers->bind_param('ii', $userId, $tokenId);
    $invalidateOthers->execute();
    $invalidateOthers->close();

    $conn->commit();
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }

    error_log('AvenPay contact email verification failed: ' . $e->getMessage());
    http_response_code(500);
    contact_change_page('Unable to complete email change', 'We could not complete this request. Please contact AvenPay support if the problem continues.');
    exit;
}

// Notify the previous address after the successful database commit.
$safeName = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
$safeNewEmail = htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8');

$noticeHtml = '
    <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;color:#1f2937">
        <h2>Your AvenPay email address was changed</h2>
        <p>Hello ' . $safeName . ',</p>
        <p>The email address on your AvenPay account was changed to <strong>' . $safeNewEmail . '</strong>.</p>
        <p>If you did not authorize this change, contact AvenPay support immediately at support@avenpay.co.ke.</p>
        <p>AvenPay Security</p>
    </div>';

$mailError = null;
if (!av_send_mail(
    $oldEmail,
    $username,
    'Your AvenPay email address was changed',
    $noticeHtml,
    $mailError,
    'security'
)) {
    error_log('AvenPay old-address change notification failed: ' . (string)$mailError);
}

unset($_SESSION['contact_change_verify_csrf']);

contact_change_page(
    'Email address verified',
    'Your AvenPay email address has been successfully updated. You can now sign in using your new email address.',
    true
);
