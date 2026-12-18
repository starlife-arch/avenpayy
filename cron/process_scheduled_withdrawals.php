<?php
declare(strict_types=1);

/**
 * AvenPay scheduled B2C withdrawal worker.
 *
 * SAFETY:
 * - CLI/cron-token guarded and protected by a process lock.
 * - Disabled unless B2C_SCHEDULER_ENABLED=1 is explicitly set.
 * - Processes manual requests only; automatic withdrawals are excluded.
 * - Never retries an ambiguous provider request.
 * - Ambiguous outcomes and validation failures go to manual review.
 * - Does not change wallet balances or ledger entries; callback processor
 *   remains the only component that completes/refunds a payout.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

umask(0077);
date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/../database_config/env.php';

if ((string)av_env('B2C_SCHEDULER_ENABLED', '0') !== '1') {
    echo "B2C scheduler is disabled. Set B2C_SCHEDULER_ENABLED=1 only after explicit production approval.\n";
    exit(0);
}

require_once __DIR__ . '/../lib/cron_guard.php';
av_cron_guard();

require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/secure_vault.php';
require_once __DIR__ . '/../lib/daraja_environment.php';
require_once __DIR__ . '/../lib/callback_auth.php';
require_once __DIR__ . '/../lib/b2c_callback_processor.php';

function av_b2c_sched_prepare(mysqli $conn, string $sql): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('B2C scheduler database prepare failed.');
    }
    return $stmt;
}

function av_b2c_sched_review(mysqli $conn, int $queueId, int $txId, string $reason): void
{
    $reason = substr($reason, 0, 450);
    $conn->begin_transaction();
    try {
        $queue = av_b2c_sched_prepare(
            $conn,
            "UPDATE withdrawal_requests
             SET status = 'review', last_error = ?,
                 processing_token = NULL, locked_until = NULL
             WHERE id = ? AND status = 'processing'"
        );
        $queue->bind_param('si', $reason, $queueId);
        $queue->execute();
        $queueUpdated = $queue->affected_rows === 1;
        $queue->close();

        if (!$queueUpdated) {
            throw new RuntimeException(
                'Withdrawal queue could not be moved to manual review; transaction details were left unchanged.'
            );
        }

        $tx = av_b2c_sched_prepare(
            $conn,
            "UPDATE mpesa_b2c_transactions
             SET result_desc = ?
             WHERE id = ? AND result_code = 1000"
        );
        $tx->bind_param('si', $reason, $txId);
        $tx->execute();
        $tx->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function av_b2c_sched_normalize_phone(string $value): string
{
    $phone = preg_replace('/\D+/', '', $value);
    if (preg_match('/^0([17][0-9]{8})$/', $phone, $m)) {
        $phone = '254' . $m[1];
    } elseif (preg_match('/^([17][0-9]{8})$/', $phone, $m)) {
        $phone = '254' . $m[1];
    }
    return preg_match('/^254[17][0-9]{8}$/', $phone) ? $phone : '';
}

function av_b2c_sched_decrypt_credential(string $storedValue, string $label): string
{
    $storedValue = trim($storedValue);
    if ($storedValue === '') {
        throw new RuntimeException($label . ' is missing.');
    }

    // SecureVault stores base64(16-byte IV || base64(raw AES-256-CBC ciphertext)).
    // openssl_encrypt()/openssl_decrypt() use base64 strings when options=0.
    $envelope = base64_decode($storedValue, true);
    $ivLength = openssl_cipher_iv_length('aes-256-cbc');
    if ($envelope === false || $ivLength !== 16 || strlen($envelope) <= $ivLength) {
        throw new RuntimeException($label . ' has an invalid vault envelope.');
    }

    $ciphertextB64 = substr($envelope, $ivLength);
    $ciphertext = base64_decode($ciphertextB64, true);
    if ($ciphertext === false || $ciphertext === '' || (strlen($ciphertext) % 16) !== 0) {
        throw new RuntimeException($label . ' has an invalid encrypted payload.');
    }

    $plain = SecureVault::decrypt($storedValue);
    if (!is_string($plain) || trim($plain) === '' ||
        hash_equals($storedValue, trim($plain))) {
        throw new RuntimeException($label . ' could not be decrypted; worker stopped safely.');
    }

    return trim($plain);
}

function av_b2c_sched_provider_token(string $key, string $secret): string
{
    $ch = curl_init(av_daraja_oauth_url());
    if (!$ch) {
        throw new RuntimeException('Could not initialize Daraja OAuth request.');
    }

    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($key . ':' . $secret)],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20
    ]);

    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $failed = curl_errno($ch) !== 0;
    curl_close($ch);

    if ($failed || !is_string($body) || $http !== 200) {
        throw new RuntimeException('Daraja OAuth request failed; no payout request was sent.');
    }

    $data = json_decode($body, true);
    $token = is_array($data) ? ($data['access_token'] ?? null) : null;
    if (!is_string($token) || trim($token) === '') {
        throw new RuntimeException('Daraja OAuth response did not contain an access token.');
    }

    return trim($token);
}

function av_b2c_sched_security_credential(string $password, string $certificatePath): string
{
    if (!is_file($certificatePath) || !is_readable($certificatePath)) {
        throw new RuntimeException('Configured Daraja B2C certificate is unavailable.');
    }

    $certificate = file_get_contents($certificatePath);
    if (!is_string($certificate) || $certificate === '') {
        throw new RuntimeException('Could not read Daraja B2C certificate.');
    }

    $encrypted = '';
    if (!openssl_public_encrypt($password, $encrypted, $certificate, OPENSSL_PKCS1_PADDING)) {
        throw new RuntimeException('Could not generate Daraja security credential.');
    }

    return base64_encode($encrypted);
}

function av_b2c_sched_post(string $url, string $token, array $payload): array
{
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Could not encode B2C request payload.');
    }

    $ch = curl_init($url);
    if (!$ch) {
        throw new RuntimeException('Could not initialize Daraja B2C request.');
    }

    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json'
        ],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45
    ]);

    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($ch);
    curl_close($ch);

    // Every transport error is treated as ambiguous. Do not retry or refund.
    if ($curlError !== 0 || !is_string($body)) {
        throw new RuntimeException('Daraja B2C transport outcome is ambiguous; manual review required.');
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Daraja B2C response was not valid JSON; manual review required.');
    }

    if ($http !== 200 || !isset($data['ResponseCode']) || (string)$data['ResponseCode'] !== '0') {
        throw new RuntimeException('Daraja did not confirm B2C request acceptance; manual review required.');
    }

    $conversation = $data['ConversationID'] ?? null;
    $originator = $data['OriginatorConversationID'] ?? null;

    if ((!is_string($conversation) && !is_int($conversation)) || trim((string)$conversation) === '') {
        throw new RuntimeException('Daraja accepted response is missing ConversationID; manual review required.');
    }
    if ($originator !== null && !is_string($originator) && !is_int($originator)) {
        throw new RuntimeException('Daraja accepted response has malformed OriginatorConversationID.');
    }

    return [
        'conversation_id' => trim((string)$conversation),
        'originator_conversation_id' => $originator === null ? null : trim((string)$originator),
        'response_description' => is_scalar($data['ResponseDescription'] ?? null)
            ? substr(trim((string)$data['ResponseDescription']), 0, 240)
            : 'B2C request accepted by Daraja',
        'raw_response' => $body
    ];
}

$logName = 'scheduled_withdrawals.log';
$existingLog = av_log_path($logName);
if (is_file($existingLog)) {
    @chmod($existingLog, 0600);
}
$lockPath = sys_get_temp_dir() . '/avenpay_scheduled_withdrawals.lock';
$lockHandle = fopen($lockPath, 'c');

if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "B2C scheduler skipped: another instance is running.\n";
    exit(0);
}
@chmod($lockPath, 0600);

$summary = [
    'claimed' => 0,
    'submitted' => 0,
    'review' => 0,
    'skipped' => 0,
    'provider_requests_sent' => 0
];

try {
    // An expired processing lease is never automatically re-sent. The
    // previous worker may have reached Safaricom before it stopped.
    $stale = av_b2c_sched_prepare(
        $conn,
        "UPDATE withdrawal_requests
         SET status = 'review',
             last_error = 'Processing lease expired; provider outcome must be reconciled manually',
             processing_token = NULL,
             locked_until = NULL
         WHERE status = 'processing'
           AND locked_until IS NOT NULL
           AND locked_until < NOW()"
    );
    $stale->execute();
    $staleCount = $stale->affected_rows;
    $stale->close();

    // Exactly one complete credential row is required. Never guess which
    // gateway configuration should be used.
    $cfgResult = $conn->query(
        "SELECT shortcode, initiator_name, consumer_key, consumer_secret, initiator_password
         FROM daraja_b2c_settings
         WHERE shortcode <> ''
           AND initiator_name <> ''
           AND consumer_key IS NOT NULL AND consumer_key <> ''
           AND consumer_secret IS NOT NULL AND consumer_secret <> ''
           AND initiator_password IS NOT NULL AND initiator_password <> ''"
    );
    if (!$cfgResult || $cfgResult->num_rows !== 1) {
        throw new RuntimeException('Exactly one complete Daraja B2C configuration row is required.');
    }
    $config = $cfgResult->fetch_assoc();
    $cfgResult->free();

    $consumerKey = trim((string)$config['consumer_key']);
    $consumerSecret = av_b2c_sched_decrypt_credential(
        (string)$config['consumer_secret'],
        'Daraja consumer secret'
    );
    $initiatorPassword = av_b2c_sched_decrypt_credential(
        (string)$config['initiator_password'],
        'Daraja initiator password'
    );
    $shortcode = trim((string)$config['shortcode']);
    $initiator = trim((string)$config['initiator_name']);

    if ($consumerKey === '' || $shortcode === '' || $initiator === '') {
        throw new RuntimeException('Daraja B2C credentials are incomplete.');
    }

    $configuredCertificate = trim((string)av_env('DARAJA_B2C_CERT_PATH', ''));
    $certificatePath = $configuredCertificate !== ''
        ? $configuredCertificate
        : __DIR__ . '/../b2c/payout/ProductionCertificate.cer';

    if (av_daraja_environment() === 'sandbox' &&
        ($configuredCertificate === '' || !is_readable($configuredCertificate))) {
        throw new RuntimeException('Sandbox requires an explicitly configured readable DARAJA_B2C_CERT_PATH.');
    }

    $token = av_b2c_sched_provider_token($consumerKey, $consumerSecret);
    $securityCredential = av_b2c_sched_security_credential($initiatorPassword, $certificatePath);

    $maxPerRun = (int)av_env('B2C_SCHEDULER_MAX_PER_RUN', 5);
    $maxPerRun = max(1, min(20, $maxPerRun));

    for ($i = 0; $i < $maxPerRun; $i++) {
        $queueId = 0;
        $txId = 0;
        $claimToken = bin2hex(random_bytes(24));

        // Claim one due manual withdrawal with an atomic row lock.
        $conn->begin_transaction();
        try {
            $candidate = av_b2c_sched_prepare(
                $conn,
                "SELECT id
                 FROM withdrawal_requests
                 WHERE status = 'scheduled'
                   AND request_type = 'manual'
                   AND due_at <= NOW()
                   AND processing_attempts < 5
                   AND (locked_until IS NULL OR locked_until < NOW())
                 ORDER BY due_at ASC, id ASC
                 LIMIT 1
                 FOR UPDATE"
            );
            $candidate->execute();
            $candidateRow = $candidate->get_result()->fetch_assoc();
            $candidate->close();

            if (!$candidateRow) {
                $conn->commit();
                break;
            }

            $queueId = (int)$candidateRow['id'];
            $claim = av_b2c_sched_prepare(
                $conn,
                "UPDATE withdrawal_requests
                 SET status = 'processing',
                     processing_token = ?,
                     locked_until = DATE_ADD(NOW(), INTERVAL 10 MINUTE),
                     processing_attempts = processing_attempts + 1
                 WHERE id = ? AND status = 'scheduled'
                   AND (locked_until IS NULL OR locked_until < NOW())"
            );
            $claim->bind_param('si', $claimToken, $queueId);
            $claim->execute();
            $claimed = $claim->affected_rows === 1;
            $claim->close();

            if (!$claimed) {
                $conn->commit();
                $summary['skipped']++;
                continue;
            }

            $conn->commit();
            $summary['claimed']++;
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        // Load the claimed row and all financial invariants.
        $load = av_b2c_sched_prepare(
            $conn,
            "SELECT
                w.id AS queue_id, w.user_id, w.b2c_transaction_id,
                w.status, w.request_type, w.amount, w.fee_amount,
                w.total_deduction, w.recipient_phone, w.processing_token,
                w.processing_attempts,
                t.user_id AS tx_user_id, t.result_code, t.command_id,
                t.transaction_amount, t.receiver_phone, t.conversation_id,
                (SELECT COUNT(*) FROM wallet_ledger l
                 WHERE l.user_id = w.user_id AND l.entry_type = 'payout_reserve'
                   AND l.ref_type = 'b2c_tx'
                   AND l.ref_id = CAST(w.b2c_transaction_id AS CHAR)) AS reserve_count,
                (SELECT COALESCE(SUM(l.amount), 0) FROM wallet_ledger l
                 WHERE l.user_id = w.user_id AND l.entry_type = 'payout_reserve'
                   AND l.ref_type = 'b2c_tx'
                   AND l.ref_id = CAST(w.b2c_transaction_id AS CHAR)) AS reserve_sum,
                (SELECT COUNT(*) FROM wallet_ledger l
                 WHERE l.user_id = w.user_id AND l.entry_type = 'payout_release'
                   AND l.ref_type = 'b2c_tx'
                   AND l.ref_id = CAST(w.b2c_transaction_id AS CHAR)) AS release_count
             FROM withdrawal_requests w
             INNER JOIN mpesa_b2c_transactions t ON t.id = w.b2c_transaction_id
             WHERE w.id = ? LIMIT 1"
        );
        $load->bind_param('i', $queueId);
        $load->execute();
        $row = $load->get_result()->fetch_assoc();
        $load->close();

        $problem = '';
        if (!$row) {
            $problem = 'Linked withdrawal or B2C transaction is missing.';
        } elseif ((int)$row['user_id'] !== (int)$row['tx_user_id']) {
            $problem = 'Queue user does not match B2C transaction user.';
        } elseif ($row['request_type'] !== 'manual') {
            $problem = 'Only manually requested withdrawals may be sent.';
        } elseif ((int)$row['result_code'] !== 1000) {
            $problem = 'Linked B2C transaction is not pending.';
        } elseif (!in_array($row['command_id'], ['BusinessPayment', 'SalaryPayment', 'PromotionPayment'], true)) {
            $problem = 'Unsupported B2C CommandID.';
        } elseif (abs(round((float)$row['amount'], 2) - round((float)$row['transaction_amount'], 2)) > 0.009) {
            $problem = 'Queue amount does not match B2C transaction amount.';
        } elseif (abs(round((float)$row['total_deduction'], 2) -
            round((float)$row['amount'] + (float)$row['fee_amount'], 2)) > 0.009) {
            $problem = 'Withdrawal amount, fee and total do not reconcile.';
        } elseif (abs((float)$row['amount'] - round((float)$row['amount'])) > 0.0001) {
            $problem = 'B2C payout amount must be a whole KES amount.';
        } elseif ((int)$row['reserve_count'] !== 1 ||
            abs((float)$row['reserve_sum'] + (float)$row['total_deduction']) > 0.009) {
            $problem = 'Wallet payout reservation does not reconcile exactly.';
        } elseif ((int)$row['release_count'] !== 0) {
            $problem = 'A payout release ledger entry already exists; manual reconciliation required.';
        } else {
            $queuePhone = av_b2c_sched_normalize_phone((string)$row['recipient_phone']);
            $txPhone = av_b2c_sched_normalize_phone((string)$row['receiver_phone']);
            if ($queuePhone === '' || $txPhone === '' || $queuePhone !== $txPhone) {
                $problem = 'Recipient phone is invalid or does not match the linked B2C transaction.';
            }
        }

        if ($problem !== '') {
            av_b2c_sched_review($conn, $queueId, (int)($row['b2c_transaction_id'] ?? 0), $problem);
            $summary['review']++;
            av_log($logName, 'Queue ' . $queueId . ' moved to review: ' . $problem);
            continue;
        }

        $phone = av_b2c_sched_normalize_phone((string)$row['recipient_phone']);
        $amount = (int)round((float)$row['amount']);
        $remarks = 'AvenPay wallet withdrawal';
        $occasion = 'Withdrawal ' . (int)$row['b2c_transaction_id'];

        $timeoutCallbackUrl = av_callback_url('/b2c/payout/timeout.php', 'b2c_timeout');
        $resultCallbackUrl = av_callback_url('/b2c/payout/result.php', 'b2c_result');
        $callbackHost = strtolower((string)parse_url($resultCallbackUrl, PHP_URL_HOST));
        $callbacksReady = av_callback_token('b2c_timeout') !== ''
            && av_callback_token('b2c_result') !== ''
            && filter_var($timeoutCallbackUrl, FILTER_VALIDATE_URL) !== false
            && filter_var($resultCallbackUrl, FILTER_VALIDATE_URL) !== false
            && strtolower((string)parse_url($timeoutCallbackUrl, PHP_URL_SCHEME)) === 'https'
            && strtolower((string)parse_url($resultCallbackUrl, PHP_URL_SCHEME)) === 'https'
            && $callbackHost === 'avenpay.co.ke';

        if (!$callbacksReady) {
            $reason = 'Secure HTTPS B2C callback URLs or CALLBACK_SECRET are not configured correctly.';
            av_b2c_sched_review($conn, $queueId, (int)$row['b2c_transaction_id'], $reason);
            $summary['review']++;
            av_log($logName, 'Queue ' . $queueId . ' moved to review: callback configuration is not ready.');
            continue;
        }

        $payload = [
            'Initiator' => $initiator,
            'SecurityCredential' => $securityCredential,
            'CommandID' => (string)$row['command_id'],
            'Amount' => $amount,
            'PartyA' => $shortcode,
            'PartyB' => $phone,
            'Remarks' => $remarks,
            'QueueTimeOutURL' => $timeoutCallbackUrl,
            'ResultURL' => $resultCallbackUrl,
            'Occasion' => $occasion
        ];

        $summary['provider_requests_sent']++;

        try {
            $provider = av_b2c_sched_post(
                av_daraja_endpoint('mpesa/b2c/v1/paymentrequest'),
                $token,
                $payload
            );

            // Persist provider identifiers before replaying any early callback.
            $conn->begin_transaction();
            try {
                $saveTx = av_b2c_sched_prepare(
                    $conn,
                    "UPDATE mpesa_b2c_transactions
                     SET conversation_id = ?,
                         originator_conversation_id = ?,
                         result_desc = ?,
                         raw_response = ?
                     WHERE id = ? AND result_code = 1000
                       AND conversation_id LIKE 'PENDING-%'"
                );
                $txId = (int)$row['b2c_transaction_id'];
                $originator = $provider['originator_conversation_id'];
                $saveTx->bind_param(
                    'ssssi',
                    $provider['conversation_id'],
                    $originator,
                    $provider['response_description'],
                    $provider['raw_response'],
                    $txId
                );
                $saveTx->execute();
                $saved = $saveTx->affected_rows === 1;
                $saveTx->close();

                if (!$saved) {
                    throw new RuntimeException('Accepted Daraja identifiers could not be attached to the pending B2C transaction.');
                }

                $saveQueue = av_b2c_sched_prepare(
                    $conn,
                    "UPDATE withdrawal_requests
                     SET status = 'submitted', submitted_at = NOW(),
                         processing_token = NULL, locked_until = NULL,
                         last_error = NULL
                     WHERE id = ? AND status = 'processing'
                       AND processing_token = ?"
                );
                $saveQueue->bind_param('is', $queueId, $claimToken);
                $saveQueue->execute();
                $queueSaved = $saveQueue->affected_rows === 1;
                $saveQueue->close();

                if (!$queueSaved) {
                    throw new RuntimeException('Accepted Daraja request could not transition to submitted.');
                }

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

            $summary['submitted']++;

            try {
                av_b2c_process_pending_for_transaction($conn, $txId);
            } catch (Throwable $e) {
                error_log('AvenPay B2C early callback replay failed for transaction ' . $txId . ': ' . get_class($e));
            }

            av_log($logName, 'Queue ' . $queueId . ' submitted to Daraja; transaction ' . $txId . '.');
        } catch (Throwable $e) {
            $reason = get_class($e) === 'RuntimeException'
                ? $e->getMessage()
                : 'Unexpected sender error; manual review required';

            try {
                av_b2c_sched_review($conn, $queueId, (int)$row['b2c_transaction_id'], $reason);
            } catch (Throwable $reviewError) {
                error_log('AvenPay B2C scheduler could not mark queue ' . $queueId . ' for review: ' . get_class($reviewError));
            }

            $summary['review']++;
            av_log($logName, 'Queue ' . $queueId . ' requires manual review: ' . substr($reason, 0, 240));
        }
    }

    $line = 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES);
    echo $line . "\n";
    av_log($logName, $line);

} catch (Throwable $e) {
    $message = 'AvenPay B2C scheduler stopped: ' . get_class($e);
    error_log($message);
    echo $message . "\n";
    av_log($logName, $message);
    exit(1);
} finally {
    $finalLog = av_log_path($logName);
    if (is_file($finalLog)) {
        @chmod($finalLog, 0600);
    }
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
