<?php
declare(strict_types=1);

require_once __DIR__ . '/notifications.php';

/**
 * Best-effort login audit and security notification.
 * This function must never interrupt a completed authentication.
 */
function av_record_successful_login(mysqli $conn, string $accountType, int $accountId): void
{
    try {
        if (!in_array($accountType, ['customer', 'admin'], true) || $accountId < 1) {
            return;
        }

        $table = $accountType === 'admin' ? 'admins' : 'users';

        $lookup = $conn->prepare(
            "SELECT username, email FROM `$table` WHERE id = ? LIMIT 1"
        );

        if (!$lookup) {
            error_log('AvenPay login monitor: account lookup could not be prepared.');
            return;
        }

        $lookup->bind_param('i', $accountId);
        $lookup->execute();
        $account = $lookup->get_result()->fetch_assoc();
        $lookup->close();

        if (!$account) {
            error_log('AvenPay login monitor: account not found.');
            return;
        }

        $name = substr((string)($account['username'] ?? ''), 0, 190);
        $email = substr((string)($account['email'] ?? ''), 0, 254);
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000);

        $lowerUa = strtolower($ua);

        // Browser identification: check Chromium-based alternatives first.
        $browser = 'Unknown';
        if (strpos($lowerUa, 'edg/') !== false) {
            $browser = 'Microsoft Edge';
        } elseif (strpos($lowerUa, 'opr/') !== false || strpos($lowerUa, 'opera') !== false) {
            $browser = 'Opera';
        } elseif (strpos($lowerUa, 'samsungbrowser/') !== false) {
            $browser = 'Samsung Internet';
        } elseif (strpos($lowerUa, 'chrome/') !== false) {
            $browser = 'Chrome';
        } elseif (strpos($lowerUa, 'firefox/') !== false) {
            $browser = 'Firefox';
        } elseif (strpos($lowerUa, 'safari/') !== false) {
            $browser = 'Safari';
        }

        // Operating system identification.
        $os = 'Unknown';
        if (strpos($lowerUa, 'windows') !== false) {
            $os = 'Windows';
        } elseif (strpos($lowerUa, 'android') !== false) {
            $os = 'Android';
        } elseif (
            strpos($lowerUa, 'iphone') !== false ||
            strpos($lowerUa, 'ipad') !== false ||
            strpos($lowerUa, 'ipod') !== false
        ) {
            $os = 'iOS';
        } elseif (strpos($lowerUa, 'mac os') !== false || strpos($lowerUa, 'macintosh') !== false) {
            $os = 'macOS';
        } elseif (strpos($lowerUa, 'linux') !== false) {
            $os = 'Linux';
        }

        // Device category only; do not infer an exact hardware model.
        if (strpos($lowerUa, 'ipad') !== false || strpos($lowerUa, 'tablet') !== false) {
            $device = 'tablet';
        } elseif (
            strpos($lowerUa, 'mobile') !== false ||
            strpos($lowerUa, 'iphone') !== false ||
            strpos($lowerUa, 'android') !== false
        ) {
            $device = 'mobile';
        } elseif ($ua !== '') {
            $device = 'desktop';
        } else {
            $device = 'unknown';
        }

        $insert = $conn->prepare(
            "INSERT INTO login_history
                (account_type, account_id, account_name, email, ip_address,
                 user_agent, device_type, browser, operating_system, login_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );

        if (!$insert) {
            error_log('AvenPay login monitor: history insert could not be prepared.');
            return;
        }

        $insert->bind_param(
            'sisssssss',
            $accountType,
            $accountId,
            $name,
            $email,
            $ip,
            $ua,
            $device,
            $browser,
            $os
        );

        $saved = $insert->execute();
        if (!$saved) {
            error_log('AvenPay login monitor: history insert failed: ' . $insert->error);
        }
        $insert->close();

        if (!$saved || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $subject = 'Successful sign-in to your AvenPay account';
        $details = [
            'Account type' => ucfirst($accountType),
            'Date and time' => date('d M Y H:i:s T'),
            'IP address' => $ip,
            'Device category' => ucfirst($device),
            'Browser' => $browser,
            'Operating system' => $os,
        ];

        av_notify_lifecycle(
            $email,
            $name,
            $subject,
            'Successful sign-in detected',
            'A successful sign-in to your AvenPay account has just been completed after authenticator verification. If this was not you, secure your account and contact AvenPay Support.',
            $details,
            'security',
            'Open AvenPay',
            'https://avenpay.co.ke/',
            'login-success|' . $accountType . '|' . $accountId . '|' . bin2hex(random_bytes(16))
        );

    } catch (Throwable $e) {
        error_log('AvenPay login monitoring failed: ' . $e->getMessage());
    }
}
