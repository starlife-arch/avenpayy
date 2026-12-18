<?php
declare(strict_types=1);

/**
 * Persist Safaricom B2C callbacks before acknowledging them.
 * Raw payloads are retained only in the database inbox for audit/replay.
 */

if (!function_exists('av_b2c_store_callback')) {
    function av_b2c_store_callback(mysqli $conn, string $callbackType, string $rawPayload): int
    {
        if (!in_array($callbackType, ['result', 'timeout'], true)) {
            throw new InvalidArgumentException('Unsupported B2C callback type.');
        }

        if ($rawPayload === '') {
            throw new InvalidArgumentException('Empty callback payload.');
        }

        if (strlen($rawPayload) > 262144) {
            throw new LengthException('Callback payload exceeds the 256 KB limit.');
        }

        try {
            $payload = json_decode($rawPayload, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Callback payload is not valid JSON.');
        }

        $result = is_array($payload) ? ($payload['Result'] ?? null) : null;
        if (!is_array($result)) {
            throw new InvalidArgumentException('Callback payload has no valid Result object.');
        }

        $readIdentifier = static function (array $source, string $key, int $maxLength): ?string {
            $value = $source[$key] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_string($value) && !is_int($value)) {
                throw new InvalidArgumentException('Callback contains a malformed transaction identifier.');
            }
            $value = trim((string)$value);
            if ($value === '') {
                return null;
            }
            if (strlen($value) > $maxLength) {
                throw new InvalidArgumentException('Callback transaction identifier is too long.');
            }
            return $value;
        };

        $conversationId = $readIdentifier($result, 'ConversationID', 100);
        $originatorId = $readIdentifier($result, 'OriginatorConversationID', 100);

        if ($conversationId === null && $originatorId === null) {
            throw new InvalidArgumentException('Callback is missing transaction identifiers.');
        }

        $codeValue = $result['ResultCode'] ?? null;
        $resultCode = (is_string($codeValue) || is_int($codeValue))
            ? trim((string)$codeValue)
            : null;
        if ($resultCode !== null && (strlen($resultCode) > 64 || $resultCode === '')) {
            $resultCode = null;
        }

        $descValue = $result['ResultDesc'] ?? null;
        $resultDesc = is_scalar($descValue) ? trim((string)$descValue) : null;

        $transactionId = $readIdentifier($result, 'TransactionID', 50);
        if ($transactionId === null) {
            $parameters = $result['ResultParameters']['ResultParameter'] ?? [];
            if (is_array($parameters) && array_key_exists('Key', $parameters)) {
                $parameters = [$parameters];
            }
            if (is_array($parameters)) {
                foreach ($parameters as $parameter) {
                    if (
                        is_array($parameter)
                        && ($parameter['Key'] ?? null) === 'TransactionReceipt'
                    ) {
                        $transactionId = $readIdentifier($parameter, 'Value', 50);
                        if ($transactionId !== null) {
                            break;
                        }
                    }
                }
            }
        }

        if (in_array($transactionId, ['UJG1000000', 'UJK0000000', 'UJG0000000', 'UJN0000000'], true)) {
            $transactionId = null;
        }

        $callbackHash = hash('sha256', $callbackType . "\0" . $rawPayload);

        $stmt = $conn->prepare(
            "INSERT INTO mpesa_b2c_callback_inbox
                (callback_hash, callback_type, conversation_id,
                 originator_conversation_id, result_code, result_desc,
                 transaction_id, raw_payload)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare B2C callback inbox insert.');
        }

        $stmt->bind_param(
            'ssssssss',
            $callbackHash,
            $callbackType,
            $conversationId,
            $originatorId,
            $resultCode,
            $resultDesc,
            $transactionId,
            $rawPayload
        );

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Could not persist B2C callback inbox record.');
        }

        $stmt->close();
        $inboxId = (int)$conn->insert_id;

        if ($inboxId <= 0) {
            $lookup = $conn->prepare(
                "SELECT id FROM mpesa_b2c_callback_inbox
                 WHERE callback_hash = ? LIMIT 1"
            );
            if (!$lookup) {
                throw new RuntimeException('Could not prepare B2C callback duplicate lookup.');
            }
            $lookup->bind_param('s', $callbackHash);
            $lookup->execute();
            $row = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            $inboxId = (int)($row['id'] ?? 0);
        }

        if ($inboxId <= 0) {
            throw new RuntimeException('B2C callback inbox record ID was not obtained.');
        }

        return $inboxId;
    }
}
