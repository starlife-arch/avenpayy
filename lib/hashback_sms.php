<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/database_config/env.php';

if (!function_exists('av_hashback_send_sms')) {
    /**
     * Send an SMS through HashBack.
     *
     * This function makes a real provider request and may incur a charge.
     * Do not call it for configuration checks or dry runs.
     *
     * @return array{success:bool,http_code:int,error:?string,response:array|null}
     */
    function av_hashback_send_sms(string $to, string $message): array
    {
        $apiKey = trim((string) av_env('HASHBACK_SMS_API_KEY', ''));

        if ($apiKey === '') {
            return [
                'success' => false,
                'http_code' => 0,
                'error' => 'HashBack API key is not configured.',
                'response' => null,
            ];
        }

        $to = trim($to);
        $digits = preg_replace('/\D+/', '', $to);

        if (
            !is_string($digits) ||
            !preg_match('/^(?:254[17][0-9]{8}|0[17][0-9]{8})$/', $digits)
        ) {
            return [
                'success' => false,
                'http_code' => 0,
                'error' => 'Invalid Kenyan mobile number.',
                'response' => null,
            ];
        }

        if ($message === '' || strlen($message) > 1000) {
            return [
                'success' => false,
                'http_code' => 0,
                'error' => 'SMS message is empty or exceeds the allowed length.',
                'response' => null,
            ];
        }

        if (!function_exists('curl_init')) {
            return [
                'success' => false,
                'http_code' => 0,
                'error' => 'PHP cURL extension is unavailable.',
                'response' => null,
            ];
        }

        $payload = json_encode(
            ['to' => $digits, 'message' => $message],
            JSON_UNESCAPED_SLASHES
        );

        if ($payload === false) {
            return [
                'success' => false,
                'http_code' => 0,
                'error' => 'Could not encode SMS request.',
                'response' => null,
            ];
        }

        $ch = curl_init('https://www.hashback.co.ke/api/sms/send');

        if ($ch === false) {
            return [
                'success' => false,
                'http_code' => 0,
                'error' => 'Could not initialize SMS connection.',
                'response' => null,
            ];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);

        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            return [
                'success' => false,
                'http_code' => $httpCode,
                'error' => $curlError !== ''
                    ? 'SMS provider connection failed.'
                    : 'SMS provider request failed.',
                'response' => null,
            ];
        }

        $decoded = json_decode($body, true);
        $providerResponse = is_array($decoded) ? $decoded : null;

        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'success' => false,
                'http_code' => $httpCode,
                'error' => 'HashBack rejected the SMS request.',
                'response' => $providerResponse,
            ];
        }

        return [
            'success' => true,
            'http_code' => $httpCode,
            'error' => null,
            'response' => $providerResponse,
        ];
    }
}
