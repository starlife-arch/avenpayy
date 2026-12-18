<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

umask(0077);
date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/../lib/cron_guard.php';
av_cron_guard();

require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../database_config/db.php';

$logName = 'scheduled_withdrawals_dry_run.log';
$existingLog = av_log_path($logName);
if (is_file($existingLog)) {
    @chmod($existingLog, 0600);
}
$lockPath = sys_get_temp_dir() . '/avenpay_scheduled_withdrawal_dry_run.lock';
$lockHandle = fopen($lockPath, 'c');

if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "Dry-run skipped: another instance is running.\n";
    exit(0);
}

try {
    $now = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
    $nowSql = $now->format('Y-m-d H:i:s');

    $configResult = $conn->query("
        SELECT COUNT(*) AS config_count
        FROM daraja_b2c_settings
        WHERE shortcode <> ''
          AND initiator_name <> ''
          AND consumer_key IS NOT NULL AND consumer_key <> ''
          AND consumer_secret IS NOT NULL AND consumer_secret <> ''
          AND initiator_password IS NOT NULL AND initiator_password <> ''
    ");

    if (!$configResult) {
        throw new RuntimeException('Could not inspect B2C configuration: ' . $conn->error);
    }

    $configCount = (int)($configResult->fetch_assoc()['config_count'] ?? 0);
    $configPresent = $configCount > 0;

    $stmt = $conn->prepare("
        SELECT
            w.id AS queue_id,
            w.user_id,
            w.b2c_transaction_id,
            w.status,
            w.request_type,
            w.amount,
            w.fee_amount,
            w.total_deduction,
            w.recipient_phone,
            w.due_at,
            w.processing_attempts,
            w.locked_until,
            t.id AS transaction_id,
            t.user_id AS transaction_user_id,
            t.result_code,
            t.command_id,
            t.transaction_amount,
            t.receiver_phone,
            (
                SELECT COUNT(*)
                FROM wallet_ledger l
                WHERE l.user_id = w.user_id
                  AND l.entry_type = 'payout_reserve'
                  AND l.ref_type = 'b2c_tx'
                  AND l.ref_id = CAST(w.b2c_transaction_id AS CHAR)
            ) AS reservation_count,
            (
                SELECT COALESCE(SUM(l.amount), 0)
                FROM wallet_ledger l
                WHERE l.user_id = w.user_id
                  AND l.entry_type = 'payout_reserve'
                  AND l.ref_type = 'b2c_tx'
                  AND l.ref_id = CAST(w.b2c_transaction_id AS CHAR)
            ) AS reservation_amount
        FROM withdrawal_requests w
        LEFT JOIN mpesa_b2c_transactions t
            ON t.id = w.b2c_transaction_id
        WHERE w.status IN ('scheduled', 'processing', 'submitted', 'review')
        ORDER BY w.due_at ASC, w.id ASC
    ");

    if (!$stmt || !$stmt->execute()) {
        throw new RuntimeException('Could not read scheduled withdrawal queue.');
    }

    $result = $stmt->get_result();
    $counts = [
        'rows' => 0,
        'candidates' => 0,
        'not_due' => 0,
        'flagged' => 0,
        'other_status' => 0
    ];

    echo "SCHEDULED WITHDRAWAL DRY-RUN — {$nowSql} Africa/Nairobi\n";
    echo "Provider calls: DISABLED | Database writes: NONE\n";
    echo "B2C configuration fields present: " . ($configPresent ? 'YES' : 'NO') . "\n\n";

    while ($row = $result->fetch_assoc()) {
        $counts['rows']++;
        $queueId = (int)$row['queue_id'];
        $reasons = [];
        $state = 'NOT_ELIGIBLE';

        if ($row['status'] !== 'scheduled') {
            $counts['other_status']++;
            $reasons[] = 'Queue status is ' . $row['status'] . '; not processed by this dry-run.';
        } else {
            if (($row['request_type'] ?? '') !== 'manual') {
                $reasons[] = 'Only manually requested withdrawals are eligible; automatic withdrawals are excluded.';
            }

            if ((int)($row['processing_attempts'] ?? 0) >= 5) {
                $reasons[] = 'Processing attempt limit reached; manual review required.';
            }

            if (!empty($row['locked_until'])) {
                $lockExpiry = new DateTimeImmutable($row['locked_until'], new DateTimeZone('Africa/Nairobi'));
                if ($lockExpiry > $now) {
                    $reasons[] = 'Withdrawal is still protected by an active processing lease.';
                }
            }

            if (empty($row['transaction_id'])) {
                $reasons[] = 'Linked B2C transaction is missing.';
            } else {
                if ((int)$row['transaction_user_id'] !== (int)$row['user_id']) {
                    $reasons[] = 'Queue user does not match linked transaction user.';
                }
                if (abs(round((float)$row['transaction_amount'], 2) - round((float)$row['amount'], 2)) > 0.01) {
                    $reasons[] = 'Queue amount does not match linked transaction amount.';
                }
            }

            if (!empty($row['transaction_id']) && (int)$row['result_code'] !== 1000) {
                $reasons[] = 'Linked transaction is not pending (result_code=' . $row['result_code'] . ').';
            }

            if (!in_array($row['command_id'], [
                'BusinessPayment',
                'SalaryPayment',
                'PromotionPayment'
            ], true)) {
                $reasons[] = 'Unsupported or missing saved B2C command_id.';
            }

            if (round((float)$row['amount'], 2) <= 0 ||
                abs(
                    round((float)$row['total_deduction'], 2) -
                    round((float)$row['amount'] + (float)$row['fee_amount'], 2)
                ) > 0.01) {
                $reasons[] = 'Amount, fee and total deduction do not reconcile.';
            }

            $normalizeKenyanPhone = static function ($value): string {
                $phone = preg_replace('/\D+/', '', (string)$value);
                if (preg_match('/^0([17][0-9]{8})$/', $phone, $m)) {
                    $phone = '254' . $m[1];
                } elseif (preg_match('/^([17][0-9]{8})$/', $phone, $m)) {
                    $phone = '254' . $m[1];
                }
                return preg_match('/^254[17][0-9]{8}$/', $phone) ? $phone : '';
            };

            $queuePhone = $normalizeKenyanPhone($row['recipient_phone']);
            $txPhone = $normalizeKenyanPhone($row['receiver_phone']);

            if ($queuePhone === '' || $txPhone === '') {
                $reasons[] = 'Recipient phone is not a valid Kenyan M-Pesa mobile number.';
            } elseif ($queuePhone !== $txPhone) {
                $reasons[] = 'Queue recipient does not match linked transaction recipient.';
            }

            if ((int)($row['reservation_count'] ?? 0) !== 1) {
                $reasons[] = 'Expected exactly one wallet payout reservation ledger entry.';
            }

            if (abs(
                round((float)($row['reservation_amount'] ?? 0), 2) +
                round((float)$row['total_deduction'], 2)
            ) > 0.01) {
                $reasons[] = 'Wallet ledger reservation does not equal the withdrawal total deduction.';
            }

            if (!$configPresent) {
                $reasons[] = 'B2C configuration fields are incomplete.';
            }

            if (empty($row['due_at'])) {
                $reasons[] = 'Due date is missing.';
                $isDue = true;
            } else {
                $dueAt = new DateTimeImmutable($row['due_at'], new DateTimeZone('Africa/Nairobi'));
                $isDue = $dueAt <= $now;
            }

            $hasValidationIssues = count($reasons) > 0;

            if (!$isDue) {
                $counts['not_due']++;
                $reasons[] = 'Not due until ' . $dueAt->format('Y-m-d H:i:s') . ' Nairobi time.';
                $state = $hasValidationIssues ? 'FLAGGED' : 'NOT_DUE';
                if ($hasValidationIssues) {
                    $counts['flagged']++;
                }
            } elseif (!$reasons) {
                $state = 'DRY_RUN_CANDIDATE';
                $counts['candidates']++;
            } else {
                $state = 'FLAGGED';
                $counts['flagged']++;
            }
        }

        $report = [
            'queue_id' => $queueId,
            'transaction_id' => $row['b2c_transaction_id'],
            'status' => $row['status'],
            'amount' => $row['amount'],
            'fee' => $row['fee_amount'],
            'due_at' => $row['due_at'],
            'state' => $state,
            'reasons' => $reasons
        ];

        $line = json_encode($report, JSON_UNESCAPED_SLASHES);
        echo $line . "\n";
        av_log($logName, $line);
    }

    $stmt->close();

    $summary = [
        'time_nairobi' => $nowSql,
        'config_fields_present' => $configPresent,
        'rows' => $counts['rows'],
        'dry_run_candidates_only' => $counts['candidates'],
        'not_due' => $counts['not_due'],
        'flagged' => $counts['flagged'],
        'non_scheduled_active_rows' => $counts['other_status'],
        'provider_requests_sent' => 0,
        'database_updates' => 0
    ];

    $summaryLine = 'SUMMARY ' . json_encode($summary, JSON_UNESCAPED_SLASHES);
    echo "\n" . $summaryLine . "\n";
    av_log($logName, $summaryLine);

} catch (Throwable $e) {
    $message = 'DRY-RUN ERROR: ' . get_class($e);
    echo $message . "\n";
    av_log($logName, $message);
    exit(1);
} finally {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
