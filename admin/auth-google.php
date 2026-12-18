<?php
declare(strict_types=1);

require_once __DIR__ . '/../database_config/env.php';
require_once __DIR__ . '/../lib/admin_auth.php';

av_admin_session_start();

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/admin_mfa.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

function av_google_oauth_request(string $url, array $options): ?array
{
    $ch = curl_init($url);

    if ($ch === false) {
        return null;
    }

    curl_setopt_array($ch, $options + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $failed = ($body === false);
    curl_close($ch);

    if ($failed || $status < 200 || $status >= 300 || !is_string($body)) {
        return null;
    }

    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function av_google_oauth_fail(string $message): never
{
    $_SESSION['error'] = $message;
    header('Location: /admin/');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed.');
}

$clientId = (string) av_env('GOOGLE_CLIENT_ID', '');
$clientSecret = (string) av_env('GOOGLE_CLIENT_SECRET', '');
$redirectUri = rtrim((string) av_env('APP_URL', 'https://avenpay.co.ke'), '/')
    . '/admin/auth-google';

if ($clientId === '' || $clientSecret === '') {
    av_google_oauth_fail('Google sign-in is temporarily unavailable.');
}

/*
 * Starting OAuth: create a one-time, session-bound state value.
 */
if (!isset($_GET['code']) && !isset($_GET['error'])) {
    try {
        $state = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        av_google_oauth_fail('Could not start Google sign-in. Please try again.');
    }

    $_SESSION['admin_oauth_google_state'] = $state;
    $_SESSION['admin_oauth_google_state_time'] = time();

    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'prompt' => 'select_account',
        'state' => $state,
    ]);

    header('Location: ' . $authUrl);
    exit;
}

/*
 * Callback: validate and consume state before processing any response.
 */
$expectedState = $_SESSION['admin_oauth_google_state'] ?? '';
$stateCreated = (int) ($_SESSION['admin_oauth_google_state_time'] ?? 0);
$returnedState = $_GET['state'] ?? '';

unset(
    $_SESSION['admin_oauth_google_state'],
    $_SESSION['admin_oauth_google_state_time']
);

if (
    !is_string($expectedState)
    || $expectedState === ''
    || !is_string($returnedState)
    || $returnedState === ''
    || !hash_equals($expectedState, $returnedState)
    || $stateCreated < 1
    || (time() - $stateCreated) > 600
    || $stateCreated > time() + 30
) {
    av_google_oauth_fail('Google sign-in session expired or could not be verified. Please try again.');
}

if (isset($_GET['error'])) {
    av_google_oauth_fail('Google sign-in was cancelled.');
}

$authorizationCode = $_GET['code'] ?? '';

if (!is_string($authorizationCode) || $authorizationCode === '' || strlen($authorizationCode) > 4096) {
    av_google_oauth_fail('Google authentication failed. Please try again.');
}

$tokenData = av_google_oauth_request(
    'https://oauth2.googleapis.com/token',
    [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'code' => $authorizationCode,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]),
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]
);

$accessToken = $tokenData['access_token'] ?? '';

if (!is_string($accessToken) || $accessToken === '') {
    av_google_oauth_fail('Google authentication failed. Please try again.');
}

$userInfo = av_google_oauth_request(
    'https://www.googleapis.com/oauth2/v3/userinfo',
    [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Accept: application/json',
        ],
    ]
);

$email = $userInfo['email'] ?? '';
$googleSubject = $userInfo['sub'] ?? '';

if (
    !is_string($email)
    || filter_var($email, FILTER_VALIDATE_EMAIL) === false
    || ($userInfo['email_verified'] ?? false) !== true
    || !is_string($googleSubject)
    || $googleSubject === ''
) {
    av_google_oauth_fail('Google did not provide a verified administrator email.');
}

try {
    $stmt = $conn->prepare(
        'SELECT id, username, email FROM admins WHERE LOWER(email) = LOWER(?) LIMIT 2'
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare administrator lookup.');
    }

    $stmt->bind_param('s', $email);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Administrator lookup failed.');
    }

    $result = $stmt->get_result();

    if (!$result || $result->num_rows !== 1) {
        $stmt->close();
        av_google_oauth_fail('This Google account is not registered as an administrator.');
    }

    $admin = $result->fetch_assoc();
    $stmt->close();

    if (!$admin) {
        av_google_oauth_fail('Administrator account could not be verified.');
    }

    $adminId = (int) $admin['id'];
    $mfaState = av_admin_mfa_state($conn, $adminId);

    if (!empty($mfaState['totp_enabled']) && empty($mfaState['email_verified'])) {
        av_google_oauth_fail(
            'Administrator email verification is required. Please contact the other administrator for assistance.'
        );
    }

    $mode = !empty($mfaState['ready']) ? 'challenge' : 'setup';

    av_admin_pending_start($adminId, $mode);

    header('Location: ' . ($mode === 'challenge'
        ? '/admin/mfa-challenge'
        : '/admin/mfa-setup'));
    exit;

} catch (Throwable $e) {
    error_log('Google administrator authentication failed.');
    av_google_oauth_fail('Authentication could not be completed. Please try again.');
}
