<?php

if (!function_exists('av_notify_settlement_api_key_suspension')) {
    function av_notify_settlement_api_key_suspension(
        mysqli $conn,
        int $settlementId,
        string $reason,
        string $type,
        string $suspendedAt
    ): bool {
        try {
            $stmt = $conn->prepare(
                "SELECT s.x_api_key, s.merchant_name, u.email, u.username
                 FROM settlements s
                 LEFT JOIN users u ON u.id = s.user_id
                 WHERE s.id = ?
                 LIMIT 1"
            );
            if (!$stmt) {
                return false;
            }

            $stmt->bind_param('i', $settlementId);
            $stmt->execute();
            $merchant = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$merchant || empty($merchant['email'])) {
                return false;
            }

            $key = (string)($merchant['x_api_key'] ?? '');
            $maskedKey = $key !== ''
                ? substr($key, 0, 4) . '••••••••' . substr($key, -4)
                : 'Unavailable';

            require_once __DIR__ . '/notifications.php';

            $name = trim((string)($merchant['merchant_name'] ?? ''));
            if ($name === '') {
                $name = trim((string)($merchant['username'] ?? 'Merchant'));
            }

            $details = [
                'Merchant' => $name,
                'Settlement account' => '#' . $settlementId,
                'API key' => $maskedKey,
                'Suspension reason' => $reason,
                'Suspended at' => $suspendedAt
            ];

            $dedupeKey = 'settlement-api-key-suspended:'
                . $settlementId . ':' . $type . ':' . $suspendedAt;

            return av_notify_lifecycle(
                (string)$merchant['email'],
                $name,
                'Your AvenPay API key has been suspended',
                'API key suspension notice',
                'Your settlement API key has been automatically or manually suspended. STK Push requests using this key will be rejected until an administrator unsuspends it.',
                $details,
                'no-reply',
                '',
                '',
                $dedupeKey
            );
        } catch (Throwable $e) {
            error_log('AvenPay API-key suspension email error: ' . $e->getMessage());
            return false;
        }
    }
}
