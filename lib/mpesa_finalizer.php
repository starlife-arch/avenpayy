<?php
/**
 * Shared, idempotent finalizer for ordinary STK transactions.
 *
 * The legacy PrintPay schema installs AFTER UPDATE triggers on mpesa_transactions.
 * Those triggers create mpesa_stream_queue and webhook_queue rows. Do not insert
 * into either queue here: doing so duplicates notifications and bypasses the
 * signed, SSRF-guarded dispatcher in api/dispatch_webhooks.php.
 */
if (!function_exists('av_finalize_mpesa_transaction')) {
    function av_finalize_mpesa_transaction(
        mysqli $conn,
        string $checkoutRequestId,
        int $resultCode,
        string $receiptOrDescription = '',
        ?string $merchantRequestId = null
    ): array {
        if ($checkoutRequestId === '') {
            throw new InvalidArgumentException('Checkout request ID is required.');
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "SELECT id, user_id, settlement_id, status, processed, phone_number,
                        amount, mpesa_receipt_number, result_code
                 FROM mpesa_transactions
                 WHERE checkout_request_id = ?
                 LIMIT 1 FOR UPDATE"
            );
            if (!$stmt) {
                throw new RuntimeException('Could not prepare transaction lookup: ' . $conn->error);
            }
            $stmt->bind_param('s', $checkoutRequestId);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$tx) {
                throw new RuntimeException('M-Pesa transaction was not found.');
            }

            if ((int) ($tx['processed'] ?? 0) === 1) {
                // STK Query can confirm ResultCode=0 without returning MpesaReceiptNumber.
                // If the later Safaricom callback includes the receipt, enrich the row
                // instead of discarding it merely because the query finalized first.
                $storedReceipt = trim((string) ($tx['mpesa_receipt_number'] ?? ''));
                $incomingReceipt = ($resultCode === 0) ? trim($receiptOrDescription) : '';
                if ($storedReceipt === '' && $incomingReceipt !== '') {
                    $enrich = $conn->prepare(
                        "UPDATE mpesa_transactions
                         SET mpesa_receipt_number = ?,
                             merchant_request_id = COALESCE(?, merchant_request_id)
                         WHERE id = ? AND status = 'SUCCESS'"
                    );
                    if (!$enrich) {
                        throw new RuntimeException('Could not prepare receipt enrichment: ' . $conn->error);
                    }
                    $enrichTxId = (int) $tx['id'];
                    $enrich->bind_param('ssi', $incomingReceipt, $merchantRequestId, $enrichTxId);
                    $enrich->execute();
                    $enrich->close();
                    $storedReceipt = $incomingReceipt;
                }
                $conn->commit();
                return [
                    'status' => strtoupper((string) ($tx['status'] ?? 'PENDING')),
                    'receipt' => $storedReceipt,
                    'result_code' => $tx['result_code'] ?? null,
                    'already_processed' => true
                ];
            }

            $status = ($resultCode === 0) ? 'SUCCESS' : 'FAILED';
            $receipt = $receiptOrDescription !== '' ? $receiptOrDescription : null;
            $txId = (int) $tx['id'];

            $update = $conn->prepare(
                "UPDATE mpesa_transactions
                 SET status = ?, merchant_request_id = ?, mpesa_receipt_number = ?,
                     result_code = ?, processed = 1
                 WHERE id = ? AND (processed IS NULL OR processed = 0)"
            );
            if (!$update) {
                throw new RuntimeException('Could not prepare transaction finalization: ' . $conn->error);
            }
            $update->bind_param('sssii', $status, $merchantRequestId, $receipt, $resultCode, $txId);
            $update->execute();
            if ($update->affected_rows !== 1) {
                $update->close();
                throw new RuntimeException('Transaction finalization did not update exactly one row.');
            }
            $update->close();

            // Count only confirmed final failures/cancellations, never pending or timeouts.
            $suspensionNotice = null;
            $settlementId = (int)($tx['settlement_id'] ?? 0);

            if ($settlementId > 0 && $resultCode !== 0) {
                $settlementStmt = $conn->prepare(
                    "SELECT api_key_suspended, stk_failed_count, stk_cancelled_count
                     FROM settlements WHERE id = ? LIMIT 1 FOR UPDATE"
                );
                if (!$settlementStmt) {
                    throw new RuntimeException('Could not prepare settlement counter lookup: ' . $conn->error);
                }
                $settlementStmt->bind_param('i', $settlementId);
                $settlementStmt->execute();
                $settlement = $settlementStmt->get_result()->fetch_assoc();
                $settlementStmt->close();

                if ($settlement) {
                    $isCancellation = ($resultCode === 1032);
                    $counterColumn = $isCancellation ? 'stk_cancelled_count' : 'stk_failed_count';
                    $newCount = (int)$settlement[$counterColumn] + 1;

                    $counterUpdate = $conn->prepare(
                        "UPDATE settlements SET {$counterColumn} = {$counterColumn} + 1 WHERE id = ?"
                    );
                    if (!$counterUpdate) {
                        throw new RuntimeException('Could not prepare settlement counter update: ' . $conn->error);
                    }
                    $counterUpdate->bind_param('i', $settlementId);
                    $counterUpdate->execute();
                    $counterUpdate->close();

                    if ((int)$settlement['api_key_suspended'] !== 1 && $newCount >= 10) {
                        $suspensionType = $isCancellation ? 'auto_cancelled' : 'auto_failed';
                        $suspensionReason = $isCancellation
                            ? '10 confirmed STK cancellations reached the automatic suspension threshold.'
                            : '10 confirmed failed STK transactions reached the automatic suspension threshold.';
                        $suspendedAt = date('Y-m-d H:i:s');

                        $suspend = $conn->prepare(
                            "UPDATE settlements
                             SET api_key_suspended = 1,
                                 api_key_suspension_reason = ?,
                                 api_key_suspension_type = ?,
                                 api_key_suspended_at = NOW()
                             WHERE id = ? AND api_key_suspended = 0"
                        );
                        if (!$suspend) {
                            throw new RuntimeException('Could not prepare API key suspension: ' . $conn->error);
                        }
                        $suspend->bind_param('ssi', $suspensionReason, $suspensionType, $settlementId);
                        $suspend->execute();
                        $didSuspend = ($suspend->affected_rows === 1);
                        $suspend->close();

                        if ($didSuspend) {
                            $suspensionNotice = [
                                'id' => $settlementId,
                                'reason' => $suspensionReason,
                                'type' => $suspensionType,
                                'at' => $suspendedAt
                            ];
                        }
                    }
                }
            }

            // Queue rows are created by the database's existing PrintPay-compatible
            // AFTER UPDATE triggers. The dispatcher signs and safely delivers webhooks.
            $conn->commit();

            // Create an in-app notification only for a newly finalized STK transaction.
            // This runs after commit and uses a stable key to prevent callback duplicates.
            try {
                require_once __DIR__ . '/notifications.php';

                $notificationUserId = (int) ($tx['user_id'] ?? 0);
                if ($notificationUserId > 0) {
                    $notificationSuccessful = ($resultCode === 0);
                    $notificationAmount = number_format((float) ($tx['amount'] ?? 0), 2);
                    $notificationPhone = trim((string) ($tx['phone_number'] ?? ''));

                    if ($notificationSuccessful) {
                        $notificationTitle = 'STK payment successful';
                        $notificationMessage = 'Your STK payment of KES ' . $notificationAmount . ' was successful.';

                        if ($notificationPhone !== '') {
                            $notificationMessage .= ' Phone: ' . $notificationPhone . '.';
                        }
                        if (trim((string) ($receipt ?? '')) !== '') {
                            $notificationMessage .= ' M-Pesa receipt: ' . trim((string) $receipt) . '.';
                        }

                        $notificationType = 'success';
                        $notificationOutcome = 'success';
                    } else {
                        $notificationTitle = 'STK payment failed';
                        $notificationMessage = 'Your STK payment of KES ' . $notificationAmount . ' was not completed.';

                        if ($notificationPhone !== '') {
                            $notificationMessage .= ' Phone: ' . $notificationPhone . '.';
                        }
                        if (trim((string) ($receipt ?? '')) !== '') {
                            $notificationMessage .= ' Details: ' . trim((string) $receipt);
                        }

                        $notificationType = 'error';
                        $notificationOutcome = 'failed';
                    }

                    av_create_inapp_notification(
                        $conn,
                        $notificationUserId,
                        $notificationType,
                        $notificationTitle,
                        $notificationMessage,
                        'stk-payment-' . $txId . '-' . $notificationOutcome
                    );
                }
            } catch (Throwable $notificationError) {
                error_log('AvenPay STK in-app notification integration failed: ' . $notificationError->getMessage());
            }

            // Send the suspension notice only after the database commit succeeds.
            if ($suspensionNotice !== null) {
                require_once __DIR__ . '/settlement_api_key.php';
                av_notify_settlement_api_key_suspension(
                    $conn,
                    $suspensionNotice['id'],
                    $suspensionNotice['reason'],
                    $suspensionNotice['type'],
                    $suspensionNotice['at']
                );
            }

            return [
                'status' => $status,
                'receipt' => (string) ($receipt ?? ''),
                'result_code' => $resultCode,
                'already_processed' => false
            ];
        } catch (Throwable $e) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
            }
            throw $e;
        }
    }
}
