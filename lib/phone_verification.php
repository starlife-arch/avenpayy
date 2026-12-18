<?php
declare(strict_types=1);

/**
 * AvenPay registered phone verification utilities.
 * No SMS is sent by this library.
 */

require_once dirname(__DIR__) . '/database_config/env.php';

if (!function_exists('av_phone_normalize_kenya')) {
    function av_phone_normalize_kenya(string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', trim($input));

        if (!is_string($digits)) {
            return null;
        }

        if (preg_match('/^0[17][0-9]{8}$/', $digits)) {
            $digits = '254' . substr($digits, 1);
        }

        return preg_match('/^254[17][0-9]{8}$/', $digits)
            ? $digits
            : null;
    }
}

if (!function_exists('av_phone_otp_hash')) {
    function av_phone_otp_hash(
        int $userId,
        string $phone,
        string $code
    ): string {
        $pepper = (string) av_env('PHONE_OTP_PEPPER', '');

        if (!preg_match('/^[a-f0-9]{64}$/', $pepper)) {
            throw new RuntimeException(
                'Phone verification secret is not configured correctly.'
            );
        }

        return hash_hmac(
            'sha256',
            $userId . '|' . $phone . '|' . $code,
            $pepper
        );
    }
}

if (!function_exists('av_phone_verification_state')) {
    /**
     * Verification is valid only while the stored verified number
     * matches the user's current registered phone number.
     */
    function av_phone_verification_state(
        mysqli $conn,
        int $userId
    ): array {
        $stmt = $conn->prepare(
            "SELECT u.phone_number,
                    v.verified_phone_number,
                    v.verified_at
             FROM users u
             LEFT JOIN user_phone_verifications v
               ON v.user_id = u.id
             WHERE u.id = ?
             LIMIT 1"
        );

        if (!$stmt) {
            throw new RuntimeException(
                'Could not prepare phone verification lookup.'
            );
        }

        $stmt->bind_param('i', $userId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException(
                'Could not read phone verification status.'
            );
        }

        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new RuntimeException('Customer account not found.');
        }

        $currentPhone = av_phone_normalize_kenya(
            (string) $row['phone_number']
        );

        $verifiedPhone = av_phone_normalize_kenya(
            (string) ($row['verified_phone_number'] ?? '')
        );

        $verified = $currentPhone !== null
            && $verifiedPhone !== null
            && hash_equals($currentPhone, $verifiedPhone)
            && !empty($row['verified_at']);

        return [
            'verified' => $verified,
            'phone' => $currentPhone,
            'verified_at' => $verified ? $row['verified_at'] : null,
        ];
    }
}
