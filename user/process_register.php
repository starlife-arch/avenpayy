<?php
declare(strict_types=1);

/*
 * AvenPay secure registration handler.
 * Intended installation: /public_html/user/process_register.php
 * Registration security checks remain enabled.
 */

session_start();

function av_registration_redirect(string $message, string $type = 'error'): never
{
    $_SESSION[$type] = $message;
    header('Location: /register', true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /register', true, 303);
    exit;
}

require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../lib/turnstile.php';

/*
 * Strict per-IP rate limit.
 * Uses private server-side storage and fails closed on storage errors.
 * Do not trust forwarded IP headers because the site is not Cloudflare-proxied.
 */
$remoteIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

if (!filter_var($remoteIp, FILTER_VALIDATE_IP)) {
    http_response_code(503);
    exit('Registration is temporarily unavailable. Please try again later.');
}

$rateDirectory = rtrim(av_log_dir(), DIRECTORY_SEPARATOR) . '/registration_rl';

if (!is_dir($rateDirectory)
    && !@mkdir($rateDirectory, 0700, true)
    && !is_dir($rateDirectory)) {
    http_response_code(503);
    exit('Registration is temporarily unavailable. Please try again later.');
}

@chmod($rateDirectory, 0700);

$rateFile = $rateDirectory . '/' . hash('sha256', $remoteIp) . '.json';
$rateHandle = @fopen($rateFile, 'c+');

if ($rateHandle === false) {
    http_response_code(503);
    exit('Registration is temporarily unavailable. Please try again later.');
}

$rateAllowed = false;

if (flock($rateHandle, LOCK_EX)) {
    $contents = stream_get_contents($rateHandle);
    $rateData = [];

    if (is_string($contents) && trim($contents) !== '') {
        $decoded = json_decode($contents, true);

        if (!is_array($decoded)
            || !isset($decoded['window'], $decoded['count'])
            || !is_numeric($decoded['window'])
            || !is_numeric($decoded['count'])) {
            $rateData = null;
        } else {
            $rateData = $decoded;
        }
    }

    if ($rateData !== null) {
        $now = time();
        $windowStart = (int) ($rateData['window'] ?? $now);
        $count = (int) ($rateData['count'] ?? 0);

        if ($windowStart > $now || ($now - $windowStart) >= 3600) {
            $windowStart = $now;
            $count = 0;
        }

        if ($count < 10) {
            $count++;
            $rateAllowed = true;
        }

        $newContents = json_encode([
            'window' => $windowStart,
            'count' => $count,
        ]);

        if (!is_string($newContents)) {
            $rateAllowed = false;
        } else {
            rewind($rateHandle);
            $written = ftruncate($rateHandle, 0)
                && fwrite($rateHandle, $newContents) === strlen($newContents)
                && fflush($rateHandle);

            if (!$written) {
                $rateAllowed = false;
            }
        }
    }

    flock($rateHandle, LOCK_UN);
}

fclose($rateHandle);

if (!$rateAllowed) {
    http_response_code(429);
    header('Retry-After: 3600');
    exit('Too many registration attempts or registration protection is unavailable. Please try again later.');
}

/* Validate the session CSRF token before processing submitted data. */
$sessionCsrf = $_SESSION['registration_csrf'] ?? '';
$postCsrf = $_POST['registration_csrf'] ?? '';

if (!is_string($sessionCsrf)
    || !is_string($postCsrf)
    || !preg_match('/^[a-f0-9]{64}$/', $sessionCsrf)
    || !hash_equals($sessionCsrf, $postCsrf)) {
    av_registration_redirect('Your registration session expired. Please try again.');
}

/* Require a valid Cloudflare Turnstile response. */
$turnstileToken = $_POST['cf-turnstile-response'] ?? '';

if (!is_string($turnstileToken)
    || !av_turnstile_verify($turnstileToken, $remoteIp)) {
    av_registration_redirect('Verification failed. Please complete the security check and try again.');
}

/* Validate all submitted fields without trusting browser-side validation. */
$name = $_POST['name'] ?? null;
$email = $_POST['email'] ?? null;
$phone = $_POST['phone'] ?? null;
$password = $_POST['password'] ?? null;
$confirm = $_POST['confirm'] ?? null;

if (!is_string($name)
    || !is_string($email)
    || !is_string($phone)
    || !is_string($password)
    || !is_string($confirm)) {
    av_registration_redirect('Please complete all registration fields.');
}

$name = trim($name);
$email = trim($email);
$phone = trim($phone);

if ($name === ''
    || strlen($name) > 50
    || preg_match('/[\x00-\x1F\x7F]/', $name)) {
    av_registration_redirect('Please enter a valid name (maximum 50 characters).');
}

if ($email === ''
    || strlen($email) > 255
    || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    av_registration_redirect('Please enter a valid email address.');
}

/*
 * Preserve the existing phone-number format.
 * Do not silently rewrite customers' submitted phone numbers.
 */
if ($phone === ''
    || strlen($phone) > 15
    || preg_match('/[\x00-\x20\x7F]/', $phone)) {
    av_registration_redirect('Please enter a valid phone number.');
}

if ($password !== $confirm) {
    av_registration_redirect('Passwords do not match.');
}

if (strlen($password) < 12) {
    av_registration_redirect('Password must be at least 12 characters.');
}

/* PASSWORD_DEFAULT is bcrypt on the current PHP runtime; cap its input safely. */
if (strlen($password) > 72) {
    av_registration_redirect('Please use a password no longer than 72 bytes.');
}

/* Connect only after rate limiting, CSRF, Turnstile and input validation. */
require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/notifications.php';

try {
    $stmt = $conn->prepare(
        'SELECT email, phone_number FROM users WHERE email = ? OR phone_number = ?'
    );
    $stmt->bind_param('ss', $email, $phone);
    $stmt->execute();

    $result = $stmt->get_result();
    $conflicts = [];

    while ($row = $result->fetch_assoc()) {
        if (strcasecmp((string) $row['email'], $email) === 0) {
            $conflicts[] = 'email address';
        }

        if ((string) $row['phone_number'] === $phone) {
            $conflicts[] = 'phone number';
        }
    }

    $stmt->close();

    if ($conflicts !== []) {
        av_registration_redirect(
            'The ' . implode(' and ', array_unique($conflicts)) . ' are already registered.'
        );
    }

    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

    if (!is_string($hashedPassword) || $hashedPassword === '') {
        throw new RuntimeException('Password hashing failed.');
    }

    $stmt = $conn->prepare(
        'INSERT INTO users (username, email, phone_number, password) VALUES (?, ?, ?, ?)'
    );
    $stmt->bind_param('ssss', $name, $email, $phone, $hashedPassword);
    $stmt->execute();
    $stmt->close();

} catch (mysqli_sql_exception $e) {
    if ((int) $e->getCode() === 1062) {
        av_registration_redirect(
            'That email address or phone number is already registered.'
        );
    }

    error_log('AvenPay registration database operation failed.');
    av_registration_redirect('Registration failed. Please try again later.');

} catch (Throwable $e) {
    error_log('AvenPay registration operation failed.');
    av_registration_redirect('Registration failed. Please try again later.');
}

/* Preserve the existing welcome notification; email failure must not undo signup. */
try {
    av_notify_lifecycle(
        $email,
        $name,
        'Welcome to AvenPay',
        'Welcome to AvenPay, ' . $name,
        'Your merchant account has been created. AvenPay helps you collect payments with C2B and STK Push, make B2C payouts and B2B payments, manage merchant wallets, track transactions, configure webhooks and test integrations in sandbox mode.',
        ['Next step' => 'Sign in and complete your merchant setup'],
        'hello',
        'Sign in to AvenPay',
        'https://avenpay.co.ke/login'
    );
} catch (Throwable $e) {
    error_log('AvenPay welcome notification could not be sent.');
}

unset($_SESSION['registration_csrf']);
$_SESSION['success'] = 'Account created successfully!';
header('Location: /login', true, 303);
exit;
