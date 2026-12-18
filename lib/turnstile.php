<?php
declare(strict_types=1);

/*
 * AvenPay registration Turnstile verifier.
 * Intended installation location: /public_html/lib/turnstile.php
 * Secret key is read only from the private environment configuration.
 */

require_once dirname(__DIR__) . '/database_config/env.php';

function av_turnstile_site_key(): string
{
    return trim((string) av_env('TURNSTILE_SITE_KEY', ''));
}

function av_turnstile_verify(
    string $token,
    string $remoteIp = '',
    string $expectedAction = 'register'
): bool
{
    $secret = trim((string) av_env('TURNSTILE_SECRET_KEY', ''));

    if ($secret === '' || $token === '' || strlen($token) > 2048) {
        return false;
    }

    if (!function_exists('curl_init')) {
        return false;
    }

    $payload = [
        'secret'   => $secret,
        'response' => $token,
    ];

    if ($remoteIp !== ''
        && filter_var($remoteIp, FILTER_VALIDATE_IP)) {
        $payload['remoteip'] = $remoteIp;
    }

    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');

    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST            => true,
        CURLOPT_POSTFIELDS      => http_build_query($payload),
        CURLOPT_HTTPHEADER      => [
            'Content-Type: application/x-www-form-urlencoded',
        ],
        CURLOPT_RETURNTRANSFER  => true,
        CURLOPT_CONNECTTIMEOUT  => 3,
        CURLOPT_TIMEOUT         => 8,
        CURLOPT_FOLLOWLOCATION  => false,
        CURLOPT_SSL_VERIFYPEER  => true,
        CURLOPT_SSL_VERIFYHOST  => 2,
        CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
    ]);

    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($body) || $body === '' || $httpCode !== 200) {
        return false;
    }

    $result = json_decode($body, true);

    if (!is_array($result) || ($result['success'] ?? false) !== true) {
        return false;
    }

    $hostname = strtolower(trim((string) ($result['hostname'] ?? '')));
    $action = (string) ($result['action'] ?? '');

    $allowedHostnames = [
        'avenpay.co.ke',
        'www.avenpay.co.ke',
    ];

    if (!in_array($hostname, $allowedHostnames, true)) {
        return false;
    }

    if (!in_array($expectedAction, ['register', 'login'], true)
        || !hash_equals($expectedAction, $action)) {
        return false;
    }

    return true;
}
