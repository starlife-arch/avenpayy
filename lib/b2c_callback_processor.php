<?php
declare(strict_types=1);

/**
 * AvenPay B2C callback processor.
 *
 * Processes durable callback inbox records. This file does not send provider
 * requests and does not alter the B2B callback implementation.
 */

require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/notifications.php';

if (!function_exists('av_b2c_cb_prepare')) {
    function av_b2c_cb_prepare(mysqli $conn, string $sql): mysqli_stmt
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('B2C callback SQL prepare failed.');
        }
        return $stmt;
    }
}

if (!function_exists('av_b2c_process_callback')) {
    function av_b2c_process_callback(mysqli $conn, int $inboxId): string
    {
        $started = false;
        $notify = null;

        try {
            $conn->begin_transaction();
            $started = true;

            $stmt = av_b2c_cb_prepare(
                $conn,
                "SELECT * FROM mpesa_b2c_callback_inbox WHERE id = ? FOR UPDATE"
            );
            $stmt->bind_param('i', $inboxId);
            $stmt->execute();
            $inbox = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$inbox) {
                throw new RuntimeException('B2C callback inbox record not found.');
            }

            if ($inbox['processing_status'] !== 'pending') {
                $status = (string)$inbox['processing_status'];
                $conn->commit();
                $started = false;
                return $status;
            }

            $payload = json_decode((string)$inbox['raw_payload'], true);
            $result = is_array($payload) ? ($payload['Result'] ?? null) : null;

            if (!is_array($result)) {
                throw new RuntimeException('Stored B2C callback payload is invalid.');
            }

            $conv = trim((string)($inbox['conversation_id'] ?? ''));
            $orig = trim((string)($inbox['originator_conversation_id'] ?? ''));

            if ($conv === '' && $orig === '') {
                throw new RuntimeException('B2C callback has no transaction identifier.');
            }

            /*
             * Resolve identifiers independently. If both are supplied, they
             * must resolve to the same transaction and both must match it.
             */
            $matches = [];

            if ($conv !== '') {
                $find = av_b2c_cb_prepare(
                    $conn,
                    "SELECT id, user_id, conversation_id, originator_conversation_id,
                            result_code, result_desc, transaction_amount
                     FROM mpesa_b2c_transactions
                     WHERE conversation_id = ?
                     FOR UPDATE"
                );
                $find->bind_param('s', $conv);
                $find->execute();
                $row = $find->get_result()->fetch_assoc();
                $find->close();

                if ($row) {
                    $matches[(int)$row['id']] = $row;
                }
            }

            if ($orig !== '') {
                $find = av_b2c_cb_prepare(
                    $conn,
                    "SELECT id, user_id, conversation_id, originator_conversation_id,
                            result_code, result_desc, transaction_amount
                     FROM mpesa_b2c_transactions
                     WHERE originator_conversation_id = ?
                     FOR UPDATE"
                );
                $find->bind_param('s', $orig);
                $find->execute();
                $rows = $find->get_result();

                while ($row = $rows->fetch_assoc()) {
                    $matches[(int)$row['id']] = $row;
                }
                $find->close();
            }

            if (count($matches) === 0) {
                $pending = av_b2c_cb_prepare(
                    $conn,
                    "UPDATE mpesa_b2c_callback_inbox
                     SET attempts = attempts + 1,
                         last_error = 'Awaiting matching B2C transaction identifiers'
                     WHERE id = ? AND processing_status = 'pending'"
                );
                $pending->bind_param('i', $inboxId);
                $pending->execute();
                $pending->close();

                $conn->commit();
                $started = false;
                return 'pending';
            }

            if (count($matches) !== 1) {
                throw new DomainException('Callback identifiers resolve to multiple transactions.');
            }

            $tx = reset($matches);
            $txId = (int)$tx['id'];

            if (
                ($conv !== '' && !hash_equals((string)$tx['conversation_id'], $conv))
                || ($orig !== '' && !hash_equals((string)($tx['originator_conversation_id'] ?? ''), $orig))
            ) {
                throw new DomainException('Callback identifiers do not match the same transaction.');
            }

            $link = av_b2c_cb_prepare(
                $conn,
                "UPDATE mpesa_b2c_callback_inbox
                 SET b2c_transaction_id = ?, attempts = attempts + 1
                 WHERE id = ? AND processing_status = 'pending'"
            );
            $link->bind_param('ii', $txId, $inboxId);
            $link->execute();
            $link->close();

            $queueStmt = av_b2c_cb_prepare(
                $conn,
                "SELECT id, user_id, amount, fee_amount, total_deduction,
                        status, request_type
                 FROM withdrawal_requests
                 WHERE b2c_transaction_id = ?
                 FOR UPDATE"
            );
            $queueStmt->bind_param('i', $txId);
            $queueStmt->execute();
            $queue = $queueStmt->get_result()->fetch_assoc();
            $queueStmt->close();

            if (!$queue || (int)$queue['user_id'] !== (int)$tx['user_id']) {
                throw new DomainException('B2C withdrawal queue link is missing or inconsistent.');
            }

            $callbackType = (string)$inbox['callback_type'];

            $descValue = $result['ResultDesc'] ?? '';
            if ($descValue !== null && !is_scalar($descValue)) {
                throw new DomainException('Malformed B2C result description.');
            }
            $desc = is_scalar($descValue) ? trim((string)$descValue) : '';
            $currentCode = (int)$tx['result_code'];
            $storedCode = null;

            if ($callbackType !== 'timeout') {
                $codeValue = $result['ResultCode'] ?? null;

                if (is_int($codeValue)) {
                    $rawCode = (string)$codeValue;
                } elseif (is_string($codeValue)) {
                    $rawCode = trim($codeValue);
                } else {
                    throw new DomainException('Missing or malformed B2C ResultCode; manual review required.');
                }

                $knownNumericFailureCodes = [
                    '1', '2', '3', '4', '8', '11', '21',
                    '2001', '2006', '2028', '2040', '8006'
                ];

                if ($rawCode === '0') {
                    $storedCode = 0;
                } elseif (in_array($rawCode, $knownNumericFailureCodes, true)) {
                    $storedCode = (int)$rawCode;
                } elseif ($rawCode === 'SFC_IC0003') {
                    $storedCode = 9999;
                    $desc .= ' [Safaricom code: SFC_IC0003]';
                } else {
                    throw new DomainException('Unrecognized or malformed B2C ResultCode; manual review required.');
                }
            }

            if ($callbackType === 'timeout') {
                if ($currentCode === 1000) {
                    $timeoutDesc = $desc !== ''
                        ? $desc . ' [TIMEOUT CALLBACK - awaiting final result]'
                        : 'Timeout callback received; awaiting final result.';

                    $update = av_b2c_cb_prepare(
                        $conn,
                        "UPDATE mpesa_b2c_transactions
                         SET result_desc = ?,
                             raw_response = CONCAT(COALESCE(raw_response, ''), ?)
                         WHERE id = ? AND result_code = 1000"
                    );
                    $rawAppend = "\n[TIMEOUT CALLBACK]\n" . (string)$inbox['raw_payload'];
                    $update->bind_param('ssi', $timeoutDesc, $rawAppend, $txId);
                    $update->execute();
                    $update->close();
                } elseif ($currentCode !== 0) {
                    throw new DomainException('Timeout callback conflicts with an existing terminal transaction state.');
                }

                $status = 'processed';
            } else {
                if ($currentCode === 1000) {
                    if ($storedCode === 0) {
                        $receipt = trim((string)($inbox['transaction_id'] ?? ''));
                        $receiverName = '';
                        $completedAt = null;
                        $utility = null;
                        $working = null;
                        $charges = null;

                        $params = $result['ResultParameters']['ResultParameter'] ?? [];
                        if (is_array($params)) {
                            foreach ($params as $param) {
                                if (!is_array($param)) {
                                    continue;
                                }

                                $key = (string)($param['Key'] ?? '');
                                $value = $param['Value'] ?? null;

                                if ($key === 'TransactionReceipt' && is_scalar($value)) {
                                    $receipt = trim((string)$value);
                                } elseif ($key === 'ReceiverPartyPublicName' && is_scalar($value)) {
                                    $receiverName = trim((string)$value);
                                    if (str_contains($receiverName, ' - ')) {
                                        $receiverName = trim(substr($receiverName, strpos($receiverName, ' - ') + 3));
                                    }
                                } elseif ($key === 'B2CUtilityAccountAvailableFunds' && is_numeric($value)) {
                                    $utility = (float)$value;
                                } elseif ($key === 'B2CWorkingAccountAvailableFunds' && is_numeric($value)) {
                                    $working = (float)$value;
                                } elseif ($key === 'B2CChargesPaidAccountAvailableFunds' && is_numeric($value)) {
                                    $charges = (float)$value;
                                } elseif ($key === 'TransactionCompletedDateTime' && is_scalar($value)) {
                                    $dateValue = trim((string)$value);
                                    $date = DateTime::createFromFormat('!dmYHis', $dateValue);
                                    if (!$date) {
                                        $date = DateTime::createFromFormat('!d.m.Y H:i:s', $dateValue);
                                    }
                                    if ($date) {
                                        $completedAt = $date->format('Y-m-d H:i:s');
                                    }
                                }
                            }
                        }

                        $update = av_b2c_cb_prepare(
                            $conn,
                            "UPDATE mpesa_b2c_transactions
                             SET result_code = 0,
                                 result_desc = ?,
                                 transaction_id = NULLIF(?, ''),
                                 receiver_name = NULLIF(?, ''),
                                 completed_at = COALESCE(?, NOW()),
                                 utility_balance = COALESCE(?, utility_balance),
                                 working_balance = COALESCE(?, working_balance),
                                 charges_balance = COALESCE(?, charges_balance),
                                 raw_response = CONCAT(COALESCE(raw_response, ''), ?)
                             WHERE id = ? AND result_code = 1000"
                        );
                        $rawAppend = "\n[RESULT CALLBACK]\n" . (string)$inbox['raw_payload'];
                        $update->bind_param(
                            'ssssdddsi',
                            $desc,
                            $receipt,
                            $receiverName,
                            $completedAt,
                            $utility,
                            $working,
                            $charges,
                            $rawAppend,
                            $txId
                        );
                        $update->execute();
                        $claimed = $update->affected_rows;
                        $update->close();

                        if ($claimed !== 1) {
                            throw new RuntimeException('Could not claim pending B2C transaction for success.');
                        }

                        $queueUpdate = av_b2c_cb_prepare(
                            $conn,
                            "UPDATE withdrawal_requests
                             SET status = 'completed', completed_at = NOW(),
                                 processing_token = NULL, locked_until = NULL,
                                 last_error = NULL
                             WHERE id = ? AND status IN ('scheduled','processing','submitted','review')"
                        );
                        $queueId = (int)$queue['id'];
                        $queueUpdate->bind_param('i', $queueId);
                        $queueUpdate->execute();
                        if ($queueUpdate->affected_rows !== 1) {
                            $queueUpdate->close();
                            throw new DomainException('Withdrawal queue success transition did not update exactly one row.');
                        }
                        $queueUpdate->close();

                        $notify = [
                            'user_id' => (int)$tx['user_id'],
                            'amount' => (float)$queue['amount'],
                            'refund' => 0.0,
                            'outcome' => 'success',
                            'description' => $desc,
                            'tx_id' => $txId
                        ];
                    } else {
                        $refund = round((float)$queue['total_deduction'], 2);
                        if ($refund <= 0) {
                            throw new DomainException('Invalid withdrawal refund amount.');
                        }

                        $update = av_b2c_cb_prepare(
                            $conn,
                            "UPDATE mpesa_b2c_transactions
                             SET result_code = ?, result_desc = ?,
                                 completed_at = NOW(),
                                 raw_response = CONCAT(COALESCE(raw_response, ''), ?)
                             WHERE id = ? AND result_code = 1000"
                        );
                        $rawAppend = "\n[RESULT CALLBACK]\n" . (string)$inbox['raw_payload'];
                        $update->bind_param('issi', $storedCode, $desc, $rawAppend, $txId);
                        $update->execute();
                        $claimed = $update->affected_rows;
                        $update->close();

                        if ($claimed !== 1) {
                            throw new RuntimeException('Could not claim pending B2C transaction for failure refund.');
                        }

                        $why = null;
                        $applied = av_wallet_apply(
                            $conn,
                            (int)$tx['user_id'],
                            $refund,
                            'payout_release',
                            'b2c_tx',
                            (string)$txId,
                            'B2C withdrawal failed; reserved amount returned',
                            false,
                            $why
                        );

                        if (!$applied) {
                            if ($why === 'duplicate') {
                                throw new DomainException('A payout refund ledger entry already exists; manual reconciliation required.');
                            }
                            throw new RuntimeException('B2C refund ledger operation was not applied: ' . (string)$why);
                        }

                        $amount = (float)$queue['amount'];
                        $userUpdate = av_b2c_cb_prepare(
                            $conn,
                            "UPDATE users
                             SET total_b2c_withdrawn = total_b2c_withdrawn - ?
                             WHERE id = ? AND total_b2c_withdrawn >= ?"
                        );
                        $userId = (int)$tx['user_id'];
                        $userUpdate->bind_param('did', $amount, $userId, $amount);
                        $userUpdate->execute();
                        if ($userUpdate->affected_rows !== 1) {
                            $userUpdate->close();
                            throw new DomainException('Withdrawal aggregate is insufficient or user row is missing; manual reconciliation required.');
                        }
                        $userUpdate->close();

                        $queueUpdate = av_b2c_cb_prepare(
                            $conn,
                            "UPDATE withdrawal_requests
                             SET status = 'failed', completed_at = NOW(),
                                 last_error = ?, processing_token = NULL,
                                 locked_until = NULL
                             WHERE id = ? AND status IN ('scheduled','processing','submitted','review')"
                        );
                        $queueId = (int)$queue['id'];
                        $queueUpdate->bind_param('si', $desc, $queueId);
                        $queueUpdate->execute();
                        if ($queueUpdate->affected_rows !== 1) {
                            $queueUpdate->close();
                            throw new DomainException('Withdrawal queue failure transition did not update exactly one row.');
                        }
                        $queueUpdate->close();

                        $notify = [
                            'user_id' => $userId,
                            'amount' => $amount,
                            'refund' => $refund,
                            'outcome' => 'failed',
                            'description' => $desc,
                            'tx_id' => $txId
                        ];
                    }

                    $status = 'processed';
                } elseif ($currentCode === $storedCode) {
                    // Identical terminal result: duplicate callback, no second settlement.
                    $status = 'processed';
                } else {
                    throw new DomainException('Conflicting B2C result callback; manual review required.');
                }
            }

            $lastError = null;
            $finish = av_b2c_cb_prepare(
                $conn,
                "UPDATE mpesa_b2c_callback_inbox
                 SET processing_status = ?, last_error = ?, processed_at = NOW()
                 WHERE id = ? AND processing_status = 'pending'"
            );
            $finish->bind_param('ssi', $status, $lastError, $inboxId);
            $finish->execute();
            $finished = $finish->affected_rows;
            $finish->close();

            if ($finished !== 1) {
                throw new RuntimeException('Could not finalize B2C callback inbox record.');
            }

            $conn->commit();
            $started = false;

            if ($notify !== null) {
                try {
                    $userStmt = av_b2c_cb_prepare(
                        $conn,
                        "SELECT email, username FROM users WHERE id = ? LIMIT 1"
                    );
                    $userStmt->bind_param('i', $notify['user_id']);
                    $userStmt->execute();
                    $user = $userStmt->get_result()->fetch_assoc();
                    $userStmt->close();

                    if ($user && filter_var((string)$user['email'], FILTER_VALIDATE_EMAIL)) {
                        $amountText = number_format($notify['amount'], 2);
                        $details = [
                            'Withdrawal amount' => 'KES ' . $amountText,
                            'Transaction reference' => (string)$notify['tx_id']
                        ];

                        if ($notify['outcome'] === 'failed') {
                            $details['Amount returned'] = 'KES ' . number_format($notify['refund'], 2);
                            $title = 'Withdrawal unsuccessful — funds returned';
                            $subject = 'AvenPay withdrawal failed';
                            $intro = 'Your withdrawal could not be completed. The reserved funds have been returned to your wallet.';
                        } else {
                            $title = 'Withdrawal successful';
                            $subject = 'AvenPay withdrawal completed';
                            $intro = 'Your withdrawal has been completed successfully.';
                        }

                        if ($notify['description'] !== '') {
                            $details['Provider details'] = $notify['description'];
                        }

                        av_notify_lifecycle(
                            (string)$user['email'],
                            (string)$user['username'],
                            $subject,
                            $title,
                            $intro,
                            $details,
                            'b2c_withdrawal',
                            'View wallet',
                            'https://avenpay.co.ke/b2c/',
                            'withdrawal:' . $notify['tx_id'] . ':' . $notify['outcome']
                        );
                    }
                } catch (Throwable $notificationError) {
                    error_log('AvenPay B2C callback notification failed: ' . get_class($notificationError));
                }
            }

            return $status;
        } catch (DomainException $e) {
            if ($started) {
                $conn->rollback();
                $started = false;
            }

            try {
                $review = av_b2c_cb_prepare(
                    $conn,
                    "UPDATE mpesa_b2c_callback_inbox
                     SET processing_status = 'needs_review',
                         attempts = attempts + 1,
                         last_error = ?, processed_at = NOW()
                     WHERE id = ? AND processing_status = 'pending'"
                );
                $message = substr($e->getMessage(), 0, 500);
                $review->bind_param('si', $message, $inboxId);
                $review->execute();
                $review->close();
            } catch (Throwable $ignored) {
                error_log('AvenPay B2C callback review marking failed.');
            }

            return 'needs_review';
        } catch (Throwable $e) {
            if ($started) {
                $conn->rollback();
                $started = false;
            }

            $errorClass = get_class($e);
            error_log('AvenPay B2C callback processor failed: ' . $errorClass);

            try {
                $retry = av_b2c_cb_prepare(
                    $conn,
                    "UPDATE mpesa_b2c_callback_inbox
                     SET attempts = attempts + 1,
                         last_error = ?,
                         processed_at = NULL
                     WHERE id = ? AND processing_status = 'pending'"
                );
                $retry->bind_param('si', $errorClass, $inboxId);
                $retry->execute();
                $retry->close();
            } catch (Throwable $retryError) {
                error_log('AvenPay B2C callback retry tracking failed: ' . get_class($retryError));
            }

            return 'pending';
        }
    }
}

if (!function_exists('av_b2c_process_pending_for_transaction')) {
    function av_b2c_process_pending_for_transaction(mysqli $conn, int $txId): void
    {
        if ($txId <= 0) {
            return;
        }

        $stmt = av_b2c_cb_prepare(
            $conn,
            "SELECT conversation_id, originator_conversation_id
             FROM mpesa_b2c_transactions WHERE id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $txId);
        $stmt->execute();
        $tx = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$tx) {
            return;
        }

        $conv = trim((string)($tx['conversation_id'] ?? ''));
        $orig = trim((string)($tx['originator_conversation_id'] ?? ''));

        if ($conv === '' && $orig === '') {
            return;
        }

        if ($conv !== '' && $orig !== '') {
            $stmt = av_b2c_cb_prepare(
                $conn,
                "SELECT id FROM mpesa_b2c_callback_inbox
                 WHERE processing_status = 'pending'
                   AND (conversation_id = ? OR originator_conversation_id = ?)
                 ORDER BY id ASC"
            );
            $stmt->bind_param('ss', $conv, $orig);
        } elseif ($conv !== '') {
            $stmt = av_b2c_cb_prepare(
                $conn,
                "SELECT id FROM mpesa_b2c_callback_inbox
                 WHERE processing_status = 'pending' AND conversation_id = ?
                 ORDER BY id ASC"
            );
            $stmt->bind_param('s', $conv);
        } else {
            $stmt = av_b2c_cb_prepare(
                $conn,
                "SELECT id FROM mpesa_b2c_callback_inbox
                 WHERE processing_status = 'pending' AND originator_conversation_id = ?
                 ORDER BY id ASC"
            );
            $stmt->bind_param('s', $orig);
        }

        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];

        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        $stmt->close();

        foreach ($ids as $pendingId) {
            av_b2c_process_callback($conn, $pendingId);
        }
    }
}
