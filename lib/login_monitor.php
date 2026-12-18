<?php
declare(strict_types=1);

require_once __DIR__ . '/notifications.php';

/**
 * Resolve the direct connection IP.
 * Do not trust forwarded headers unless a trusted proxy is configured.
 */
function av_login_audit_ip(): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));

    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
}

/**
 * Cached, approximate IP geolocation.
 * External lookup failures must never interrupt authentication.
 */
function av_login_geo_lookup(mysqli $conn, string $ip): array
{
    $empty = [
        'city' => null,
        'region' => null,
        'country' => null,
        'country_code' => null,
        'timezone' => null,
    ];

    if (
        !filter_var($ip, FILTER_VALIDATE_IP) ||
        !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
    ) {
        return $empty;
    }

    try {
        $cache = $conn->prepare(
            "SELECT city, region, country, country_code, timezone
             FROM login_ip_geo_cache
             WHERE ip_address = ? AND expires_at > NOW()
             LIMIT 1"
        );

        if ($cache) {
            $cache->bind_param('s', $ip);
            $cache->execute();
            $cached = $cache->get_result()->fetch_assoc();
            $cache->close();

            if ($cached) {
                return $cached;
            }
        }

        $url = 'https://ipwho.is/' . rawurlencode($ip)
             . '?fields=success,city,region,country,country_code,timezone';

        $ch = curl_init($url);
        if (!$ch) {
            return $empty;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'AvenPay-Login-Audit/1.0',
        ]);

        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $status !== 200) {
            return $empty;
        }

        $data = json_decode($body, true);
        if (!is_array($data) || ($data['success'] ?? false) !== true) {
            return $empty;
        }

        $timezone = $data['timezone']['id'] ?? null;

        $geo = [
            'city' => isset($data['city']) ? substr((string)$data['city'], 0, 120) : null,
            'region' => isset($data['region']) ? substr((string)$data['region'], 0, 120) : null,
            'country' => isset($data['country']) ? substr((string)$data['country'], 0, 120) : null,
            'country_code' => isset($data['country_code']) ? substr((string)$data['country_code'], 0, 2) : null,
            'timezone' => is_string($timezone) ? substr($timezone, 0, 80) : null,
        ];

        $expires = date('Y-m-d H:i:s', time() + (30 * 86400));

        $save = $conn->prepare(
            "INSERT INTO login_ip_geo_cache
                (ip_address, city, region, country, country_code, timezone, lookup_ok, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE
                city = VALUES(city),
                region = VALUES(region),
                country = VALUES(country),
                country_code = VALUES(country_code),
                timezone = VALUES(timezone),
                lookup_ok = 1,
                expires_at = VALUES(expires_at)"
        );

        if ($save) {
            $save->bind_param(
                'sssssss',
                $ip,
                $geo['city'],
                $geo['region'],
                $geo['country'],
                $geo['country_code'],
                $geo['timezone'],
                $expires
            );
            $save->execute();
            $save->close();
        }

        return $geo;
    } catch (Throwable $e) {
        error_log('AvenPay login geolocation unavailable: ' . $e->getMessage());
        return $empty;
    }
}

/**
 * Extract browser, version, operating system and device information.
 */
function av_login_parse_device(string $ua): array
{
    $lower = strtolower($ua);
    $chUa = (string)($_SERVER['HTTP_SEC_CH_UA'] ?? '');
    $chFull = (string)($_SERVER['HTTP_SEC_CH_UA_FULL_VERSION_LIST'] ?? '');
    $hints = $chFull !== '' ? $chFull : $chUa;

    $browser = 'Unknown';
    $version = '';

    if (preg_match('/"Brave";\s*v="([^"]+)"/i', $hints, $m)) {
        $browser = 'Brave';
        $version = $m[1];
    } elseif (preg_match('/edg(?:e|a|ios)?\/([0-9.]+)/i', $ua, $m)) {
        $browser = 'Microsoft Edge';
        $version = $m[1];
    } elseif (preg_match('/opr\/([0-9.]+)/i', $ua, $m)) {
        $browser = 'Opera';
        $version = $m[1];
    } elseif (preg_match('/samsungbrowser\/([0-9.]+)/i', $ua, $m)) {
        $browser = 'Samsung Internet';
        $version = $m[1];
    } elseif (preg_match('/vivaldi\/([0-9.]+)/i', $ua, $m)) {
        $browser = 'Vivaldi';
        $version = $m[1];
    } elseif (preg_match('/(?:firefox|fxios)\/([0-9.]+)/i', $ua, $m)) {
        $browser = 'Firefox';
        $version = $m[1];
    } elseif (preg_match('/(?:chrome|crios)\/([0-9.]+)/i', $ua, $m)) {
        $browser = 'Chrome';
        $version = $m[1];
    } elseif (preg_match('/version\/([0-9.]+).*safari/i', $ua, $m)) {
        $browser = 'Safari';
        $version = $m[1];
    }

    if ($version === '' && $browser !== 'Unknown') {
        $brandPattern = '/' . preg_quote($browser, '/') . '";\s*v="([^"]+)"/i';
        if (preg_match($brandPattern, $hints, $m)) {
            $version = $m[1];
        }
    }

    $os = 'Unknown';

    if (preg_match('/windows nt ([0-9.]+)/i', $ua, $m)) {
        $os = 'Windows';
    } elseif (strpos($lower, 'iphone') !== false || strpos($lower, 'ipad') !== false || strpos($lower, 'ipod') !== false) {
        $os = 'iOS';
    } elseif (strpos($lower, 'android') !== false) {
        $os = 'Android';
    } elseif (strpos($lower, 'mac os') !== false || strpos($lower, 'macintosh') !== false) {
        $os = 'macOS';
    } elseif (strpos($lower, 'linux') !== false) {
        $os = 'Linux';
    }

    $modelHeader = trim((string)($_SERVER['HTTP_SEC_CH_UA_MODEL'] ?? ''), " \t\n\r\0\x0B\"'");

    $deviceModel = $modelHeader !== '' ? substr($modelHeader, 0, 120) : null;

    if (!$deviceModel) {
        if (strpos($lower, 'ipad') !== false) {
            $deviceModel = 'iPad';
        } elseif (strpos($lower, 'iphone') !== false) {
            $deviceModel = 'iPhone';
        } elseif (strpos($lower, 'ipod') !== false) {
            $deviceModel = 'iPod';
        } elseif (
            preg_match('/Android[^;)]*;\s*([^;)]+?)\s+Build\//i', $ua, $m) &&
            trim($m[1]) !== ''
        ) {
            $deviceModel = substr(trim($m[1]), 0, 120);
        }
    }

    if (
        strpos($lower, 'ipad') !== false ||
        strpos($lower, 'tablet') !== false ||
        (strpos($lower, 'android') !== false && strpos($lower, 'mobile') === false)
    ) {
        $device = 'tablet';
    } elseif (
        strpos($lower, 'mobile') !== false ||
        strpos($lower, 'iphone') !== false ||
        strpos($lower, 'ipod') !== false ||
        trim((string)($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? '')) === '?1'
    ) {
        $device = 'mobile';
    } elseif ($ua !== '') {
        $device = 'desktop';
    } else {
        $device = 'unknown';
    }

    return [
        'browser' => $browser,
        'browser_version' => $version !== '' ? substr($version, 0, 30) : null,
        'os' => $os,
        'device' => $device,
        'device_model' => $deviceModel,
    ];
}

/**
 * Record a successful login after MFA. Never interrupt authentication.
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
            return;
        }

        $name = substr((string)($account['username'] ?? ''), 0, 190);
        $email = substr((string)($account['email'] ?? ''), 0, 254);
        $ip = av_login_audit_ip();
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000);

        $deviceInfo = av_login_parse_device($ua);
        $geo = av_login_geo_lookup($conn, $ip);

        $insert = $conn->prepare(
            "INSERT INTO login_history
                (account_type, account_id, account_name, email, ip_address,
                 user_agent, device_type, device_model, browser, browser_version,
                 operating_system, city, region, country, country_code, timezone, login_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );

        if (!$insert) {
            error_log('AvenPay login monitor: history insert could not be prepared.');
            return;
        }

        $device = $deviceInfo['device'];
        $model = $deviceInfo['device_model'];
        $browser = $deviceInfo['browser'];
        $browserVersion = $deviceInfo['browser_version'];
        $os = $deviceInfo['os'];

        $insert->bind_param(
            'sissssssssssssss',
            $accountType,
            $accountId,
            $name,
            $email,
            $ip,
            $ua,
            $device,
            $model,
            $browser,
            $browserVersion,
            $os,
            $geo['city'],
            $geo['region'],
            $geo['country'],
            $geo['country_code'],
            $geo['timezone']
        );

        $saved = $insert->execute();
        if (!$saved) {
            error_log('AvenPay login monitor: history insert failed: ' . $insert->error);
        }
        $insert->close();

        if (!$saved || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $location = implode(', ', array_filter([
            $geo['city'],
            $geo['region'],
            $geo['country'],
        ]));

        $subject = 'Successful sign-in to your AvenPay account';
        $details = [
            'Account type' => ucfirst($accountType),
            'Date and time' => date('d M Y H:i:s T'),
            'IP address' => $ip,
            'Approximate location' => $location !== '' ? $location : 'Unavailable',
            'Device category' => ucfirst($device),
            'Device model' => $model ?: 'Not exposed by browser',
            'Browser' => $browser . ($browserVersion ? ' ' . $browserVersion : ''),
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
