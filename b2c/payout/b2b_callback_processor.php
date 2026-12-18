<?php
// AvenPay B2B callback inbox processor.
// Settlement/refund and inbox status changes are atomic.

require_once __DIR__ . '/../../lib/ledger.php';
require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../lib/notifications.php';

function av_b2b_prepare(mysqli $conn, string $sql): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('B2B database statement preparation failed: ' . $conn->error);
    }
    return $stmt;
}

function av_b2b_execute(mysqli_stmt $stmt, string $context): void
{
    if (!$stmt->execute()) {
        throw new RuntimeException($context . ': ' . $stmt->error);
    }
}

function av_b2b_commit(mysqli $conn): void
{
    if (!$conn->commit()) {
        throw new RuntimeException('B2B callback database commit failed: ' . $conn->error);
    }
}

function av_b2b_process_callback(mysqli $conn, int $inboxId): string
{
    $transactionStarted = false;
    $notifyPayload = null;

    try {
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('Could not begin callback processing transaction.');
        }
        $transactionStarted = true;

        $inboxStmt = av_b2b_prepare(
            $conn,
            "SELECT * FROM mpesa_b2b_callback_inbox WHERE id = ? FOR UPDATE"
        );
        $inboxStmt->bind_param('i', $inboxId);
        av_b2b_execute($inboxStmt, 'Callback inbox lookup failed');
        $inbox = $inboxStmt->get_result()->fetch_assoc();
        $inboxStmt->close();

        if (!$inbox) {
            throw new RuntimeException('Callback inbox record not found.');
        }

        if ($inbox['processing_status'] !== 'pending') {
            $status = (string)$inbox['processing_status'];
            av_b2b_commit($conn);
            $transactionStarted = false;
            return $status;
        }

        $conv = (string)($inbox['conversation_id'] ?? '');
        $orig = (string)($inbox['originator_conversation_id'] ?? '');

        if ($conv !== '' && $orig !== '') {
            $txStmt = av_b2b_prepare(
                $conn,
                "SELECT id, user_id, transaction_amount, fee_amount, result_code
                 FROM mpesa_b2b_transactions
                 WHERE conversation_id = ? OR originator_conversation_id = ?
                 LIMIT 1 FOR UPDATE"
            );
            $txStmt->bind_param('ss', $conv, $orig);
        } elseif ($conv !== '') {
            $txStmt = av_b2b_prepare(
                $conn,
                "SELECT id, user_id, transaction_amount, fee_amount, result_code
                 FROM mpesa_b2b_transactions
                 WHERE conversation_id = ?
                 LIMIT 1 FOR UPDATE"
            );
            $txStmt->bind_param('s', $conv);
        } elseif ($orig !== '') {
            $txStmt = av_b2b_prepare(
                $conn,
                "SELECT id, user_id, transaction_amount, fee_amount, result_code
                 FROM mpesa_b2b_transactions
                 WHERE originator_conversation_id = ?
                 LIMIT 1 FOR UPDATE"
            );
            $txStmt->bind_param('s', $orig);
        } else {
            throw new RuntimeException('Callback has no conversation identifier.');
        }

        av_b2b_execute($txStmt, 'B2B transaction lookup failed');
        $tx = $txStmt->get_result()->fetch_assoc();
        $txStmt->close();

        // Keep unmatched callbacks durable for processing after IDs are saved.
        if (!$tx) {
            $pending = av_b2b_prepare(
                $conn,
                "UPDATE mpesa_b2b_callback_inbox
                 SET attempts = attempts + 1,
                     last_error = 'Awaiting matching B2B transaction identifiers'
                 WHERE id = ? AND processing_status = 'pending'"
            );
            $pending->bind_param('i', $inboxId);
            av_b2b_execute($pending, 'Could not retain unmatched callback');
            $pending->close();

            av_b2b_commit($conn);
            $transactionStarted = false;
            return 'pending';
        }

        $txId = (int)$tx['id'];
        $resultCode = (int)$inbox['result_code'];
        $txCode = (int)$tx['result_code'];

        $payload = json_decode((string)$inbox['raw_payload'], true);
        $result = is_array($payload) ? ($payload['Result'] ?? null) : null;

        if (!is_array($result)) {
            throw new RuntimeException('Stored callback payload is invalid.');
        }

        $desc = (string)($result['ResultDesc'] ?? '');
        $receipt = (string)($result['TransactionID'] ?? '');

        $link = av_b2b_prepare(
            $conn,
            "UPDATE mpesa_b2b_callback_inbox
             SET transaction_id = ?, attempts = attempts + 1
             WHERE id = ? AND processing_status = 'pending'"
        );
        $link->bind_param('ii', $txId, $inboxId);
        av_b2b_execute($link, 'Could not link callback to transaction');
        $link->close();

        if ($txCode === 1000) {
            if ($resultCode === 0) {
                $success = av_b2b_prepare(
                    $conn,
                    "UPDATE mpesa_b2b_transactions
                     SET result_code = 0, result_desc = ?,
                         mpesa_receipt = ?, completed_at = NOW()
                     WHERE id = ? AND result_code = 1000"
                );
                $success->bind_param('ssi', $desc, $receipt, $txId);
                av_b2b_execute($success, 'B2B success settlement failed');
                $claimed = $success->affected_rows > 0;
                $success->close();

                if (!$claimed) {
                    throw new RuntimeException('Could not claim pending B2B transaction for success settlement.');
                }

                $notifyPayload = [
                    'user_id' => (int) $tx['user_id'],
                    'tx_id' => $txId,
                    'outcome' => 'success',
                    'amount' => (float) $tx['transaction_amount'],
                    'description' => $desc
                ];
                $status = 'processed';
            } else {
                $failure = av_b2b_prepare(
                    $conn,
                    "UPDATE mpesa_b2b_transactions
                     SET result_code = ?, result_desc = ?, completed_at = NOW()
                     WHERE id = ? AND result_code = 1000"
                );
                $failure->bind_param('isi', $resultCode, $desc, $txId);
                av_b2b_execute($failure, 'B2B failure status update failed');
                $claimed = $failure->affected_rows > 0;
                $failure->close();

                if (!$claimed) {
                    throw new RuntimeException('Could not claim pending B2B transaction for refund.');
                }

                $refund = (float)$tx['transaction_amount'] + (float)$tx['fee_amount'];
                $refundWhy = null;

                $refundApplied = av_wallet_apply(
                    $conn,
                    (int)$tx['user_id'],
                    $refund,
                    'payout_release',
                    'b2b_tx',
                    (string)$txId,
                    'B2B payment failed: ' . substr($desc, 0, 120),
                    false,
                    $refundWhy
                );

                if (!$refundApplied) {
                    throw new RuntimeException(
                        'B2B refund was not applied: ' . ($refundWhy ?? 'unknown')
                    );
                }

                $withdrawn = av_b2b_prepare(
                    $conn,
                    "UPDATE users
                     SET total_b2c_withdrawn =
                         GREATEST(0, total_b2c_withdrawn - ?)
                     WHERE id = ?"
                );

                $amount = (float)$tx['transaction_amount'];
                $userId = (int)$tx['user_id'];
                $withdrawn->bind_param('di', $amount, $userId);
                av_b2b_execute($withdrawn, 'B2B withdrawal counter update failed');
                $withdrawn->close();

                $notifyPayload = [
                    'user_id' => (int) $tx['user_id'],
                    'tx_id' => $txId,
                    'outcome' => 'failed',
                    'amount' => (float) $tx['transaction_amount'],
                    'refund' => $refund,
                    'description' => $desc
                ];
                $status = 'processed';
            }
        } elseif ($txCode === $resultCode) {
            // Same terminal result already applied: safe duplicate delivery.
            $status = 'processed';
        } else {
            // Never reverse a completed or refunded transaction automatically.
            $status = 'needs_review';

            av_log(
                'b2b_review_needed.log',
                "Conflicting callback for B2B tx {$txId}; stored status={$txCode}, callback code={$resultCode}"
            );
        }

        $lastError = $status === 'needs_review'
            ? 'Conflicting callback; manual reconciliation required'
            : null;

        $finish = av_b2b_prepare(
            $conn,
            "UPDATE mpesa_b2b_callback_inbox
             SET processing_status = ?,
                 last_error = ?,
                 processed_at = NOW()
             WHERE id = ? AND processing_status = 'pending'"
        );
        $finish->bind_param('ssi', $status, $lastError, $inboxId);
        av_b2b_execute($finish, 'Could not finalize callback inbox status');
        $finished = $finish->affected_rows > 0;
        $finish->close();

        if (!$finished) {
            throw new RuntimeException('Callback inbox status was not finalized.');
        }

        av_b2b_commit($conn);
        $transactionStarted = false;

        // Notify only after the transaction and callback inbox are committed.
        if ($notifyPayload !== null && $notifyPayload['user_id'] > 0) {
            try {
                $amountText = number_format($notifyPayload['amount'], 2);
                if ($notifyPayload['outcome'] === 'success') {
                    $title = 'B2B payment successful';
                    $message = 'Your B2B payment of KES ' . $amountText . ' was successful.';
                    $type = 'success';
                } else {
                    $title = 'B2B payment failed — funds returned';
                    $message = 'Your B2B payment of KES ' . $amountText .
                        ' failed. KES ' . number_format($notifyPayload['refund'], 2) .
                        ' has been returned to your wallet.';
                    $type = 'error';
                }

                if (trim((string) $notifyPayload['description']) !== '') {
                    $message .= ' Details: ' . trim((string) $notifyPayload['description']);
                }

                av_create_inapp_notification(
                    $conn,
                    $notifyPayload['user_id'],
                    $type,
                    $title,
                    $message,
                    'b2b-payout-' . $notifyPayload['tx_id'] . '-' . $notifyPayload['outcome']
                );
            } catch (Throwable $notificationError) {
                error_log('AvenPay B2B in-app notification failed: ' . $notificationError->getMessage());
            }
        }

        return $status;

    } catch (Throwable $e) {
        if ($transactionStarted) {
            $conn->rollback();
        }

        error_log(
            'AvenPay B2B callback processor failed for inbox ' .
            $inboxId . ': ' . $e->getMessage()
        );
        throw $e;
    }
}

function av_b2b_process_pending_for_transaction(mysqli $conn, int $txId): void
{
    $txStmt = av_b2b_prepare(
        $conn,
        "SELECT conversation_id, originator_conversation_id
         FROM mpesa_b2b_transactions WHERE id = ? LIMIT 1"
    );

    $txStmt->bind_param('i', $txId);
    av_b2b_execute($txStmt, 'B2B identifier lookup failed');
    $tx = $txStmt->get_result()->fetch_assoc();
    $txStmt->close();

    if (!$tx) {
        return;
    }

    $conv = (string)($tx['conversation_id'] ?? '');
    $orig = (string)($tx['originator_conversation_id'] ?? '');

    if ($conv !== '' && $orig !== '') {
        $stmt = av_b2b_prepare(
            $conn,
            "SELECT id FROM mpesa_b2b_callback_inbox
             WHERE processing_status = 'pending'
               AND (conversation_id = ? OR originator_conversation_id = ?)
             ORDER BY id ASC"
        );
        $stmt->bind_param('ss', $conv, $orig);
    } elseif ($conv !== '') {
        $stmt = av_b2b_prepare(
            $conn,
            "SELECT id FROM mpesa_b2b_callback_inbox
             WHERE processing_status = 'pending' AND conversation_id = ?
             ORDER BY id ASC"
        );
        $stmt->bind_param('s', $conv);
    } elseif ($orig !== '') {
        $stmt = av_b2b_prepare(
            $conn,
            "SELECT id FROM mpesa_b2b_callback_inbox
             WHERE processing_status = 'pending' AND originator_conversation_id = ?
             ORDER BY id ASC"
        );
        $stmt->bind_param('s', $orig);
    } else {
        return;
    }

    av_b2b_execute($stmt, 'Pending callback lookup failed');
    $rows = $stmt->get_result();
    $ids = [];

    while ($row = $rows->fetch_assoc()) {
        $ids[] = (int)$row['id'];
    }
    $stmt->close();

    foreach ($ids as $pendingInboxId) {
        av_b2b_process_callback($conn, $pendingInboxId);
    }
}
