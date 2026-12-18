<?php
require_once __DIR__ . '/../../lib/ledger.php';
require_once __DIR__ . '/../../lib/callback_auth.php';
av_require_callback_token('b2c_result');
require_once __DIR__ . '/../../lib/logger.php';
// b2c/payout/result.php
require_once $_SERVER['DOCUMENT_ROOT'] . '/database_config/db.php';

// Dynamic Fee Calculator helper for calculating refund amounts (Amount + Fee)
function getTransactionFee($conn, $serviceType, $amount) {
    $stmt = $conn->prepare("
        SELECT fee_type, fee_value 
        FROM transaction_fees 
        WHERE service_type = ? AND is_active = 1 AND ? >= min_amount AND ? <= max_amount 
        LIMIT 1
    ");
    if ($stmt) {
        $stmt->bind_param("sdd", $serviceType, $amount, $amount);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($res) {
            return ($res['fee_type'] === 'percentage') 
                ? ($amount * floatval($res['fee_value'])) / 100 
                : floatval($res['fee_value']);
        }
    }
    return 0.00;
}

$callbackResponse = file_get_contents('php://input');
$logFile = av_log_path('b2c_responses.log');
$timestamp = date('Y-m-d H:i:s');

if (!empty($callbackResponse)) {
    @file_put_contents(
        $logFile,
        "$timestamp - B2C callback received; bytes=" . strlen($callbackResponse) . "\n",
        FILE_APPEND | LOCK_EX
    );
    @chmod($logFile, 0600);
    
    $data = json_decode($callbackResponse, true);
    
    if (isset($data['Result'])) {
        $result = $data['Result'];
        
        // FIX: Capture ResultCode safely as string or int (handles "SFC_IC0003", 2040, 0, etc.)
        $rawResultCode = $result['ResultCode'] ?? 0;
        $resultCode = is_numeric($rawResultCode) ? (int)$rawResultCode : trim($rawResultCode);
        
        $resultDesc = trim($result['ResultDesc'] ?? '');
        $conversationID = trim($result['ConversationID'] ?? '');
        $originatorConversationID = trim($result['OriginatorConversationID'] ?? '');
        
        // Root Level Transaction ID fallback
        $rootTransactionId = trim($result['TransactionID'] ?? '');
        if ($rootTransactionId === 'UJG1000000' || $rootTransactionId === 'UJK0000000' || $rootTransactionId === 'UJG0000000' || $rootTransactionId === 'UJN0000000') {
            $rootTransactionId = null;
        }

        $utility       = null;
        $working       = null;
        $charges       = null;
        $merchant      = null;
        $airtime       = null;
        $settlement    = null;
        $transactionId = $rootTransactionId;
        $receiverName  = null;
        $completedAt   = null;

        // Parse ResultParameters array safely
        if (isset($result['ResultParameters']['ResultParameter'])) {
            $params = $result['ResultParameters']['ResultParameter'];
            
            if (isset($params['Key'])) {
                $params = [$params];
            }

            foreach ($params as $param) {
                $key   = $param['Key'] ?? $param[0] ?? '';
                $value = $param['Value'] ?? $param[1] ?? '';

                if ($key === 'TransactionReceipt' && !empty($value)) {
                    $transactionId = trim($value);
                }

                if ($key === 'ReceiverPartyPublicName' && !empty($value)) {
                    $valStr = trim((string)$value);
                    if (strpos($valStr, ' - ') !== false) {
                        $parts = explode(' - ', $valStr, 2);
                        $receiverName = isset($parts[1]) ? trim($parts[1]) : $valStr;
                    } else {
                        $receiverName = $valStr;
                    }
                }

                if ($key === 'TransactionCompletedDateTime' || $key === 'BOCompletedTime') {
                    $dt = DateTime::createFromFormat('d.m.Y H:i:s', $value);
                    if (!$dt) {
                        $dt = DateTime::createFromFormat('YmdHis', $value);
                    }
                    if ($dt) {
                        $completedAt = $dt->format('Y-m-d H:i:s');
                    }
                }

                if ($key === 'B2CUtilityAccountAvailableFunds') $utility = (float)$value;
                if ($key === 'B2CWorkingAccountAvailableFunds') $working = (float)$value;
                if ($key === 'B2CChargesPaidAccountAvailableFunds') $charges = (float)$value;
            }
        }

        if (isset($conn) && $conn) {
            // FIX: Determine failure via non-zero code OR specific text error descriptions (like "Receiver party is invalid")
            $isFailure = ($resultCode !== 0 && $resultCode !== '0') || 
                         (stripos($resultDesc, 'Receiver party is invalid') !== false) || 
                         (stripos($resultDesc, 'can\'t be supported') !== false) || 
                         (stripos($resultDesc, 'insufficient') !== false) ||
                         (strpos((string)$resultCode, 'SFC_') === 0);

            if ($isFailure) {
                // FAILURE: Fetch transaction details to refund user (Amount + Fee) and update status to FAILED
                $lookupStmt = $conn->prepare("
                    SELECT t.id, t.user_id, t.transaction_amount, t.result_code,
                           w.id AS withdrawal_request_id, w.user_id AS withdrawal_user_id, w.status AS withdrawal_status, w.total_deduction
                    FROM mpesa_b2c_transactions t
                    LEFT JOIN withdrawal_requests w ON w.b2c_transaction_id = t.id
                    WHERE t.conversation_id = ? OR t.originator_conversation_id = ?
                    LIMIT 1
                ");
                if ($lookupStmt) {
                    $lookupStmt->bind_param("ss", $conversationID, $originatorConversationID);
                    $lookupStmt->execute();
                    $txRes = $lookupStmt->get_result()->fetch_assoc();
                    $lookupStmt->close();

                    if ($txRes) {
                        $txId = $txRes['id'];
                        $userId = $txRes['user_id'];
                        $amount = floatval($txRes['transaction_amount']);
                        $currentDbResultCode = $txRes['result_code'];

                        // FIX: Refund if result_code is unconfirmed (1000, NULL, or empty)
                        if ($currentDbResultCode === null || $currentDbResultCode === '' || (int)$currentDbResultCode === 1000) {
                            $totalRefund = !empty($txRes['withdrawal_request_id'])
                                ? (float)$txRes['total_deduction']
                                : ($amount + getTransactionFee($conn, 'b2c_withdrawal', $amount));
                            $conn->begin_transaction();
                            try {
                                if ($totalRefund <= 0 || (!empty($txRes['withdrawal_request_id']) && (int)$txRes['withdrawal_user_id'] !== (int)$userId)) {
                                    throw new RuntimeException('Invalid queued withdrawal refund details');
                                }
                                // Atomically claim the pending row FIRST. If a duplicate callback already
                                // processed it, affected_rows is 0 and we skip the refund (no double refund).
                                $dbCode = is_numeric($resultCode) ? (int)$resultCode : 9999;
                                $dbDesc = $resultDesc . (is_numeric($resultCode) ? '' : ' [code: ' . $resultCode . ']');
                                $failStmt = $conn->prepare("
                                    UPDATE mpesa_b2c_transactions
                                    SET result_code = ?,
                                        result_desc = ?,
                                        raw_response = CONCAT(IFNULL(raw_response, ''), '\n[CALLBACK: ', ? , ']'),
                                        completed_at = NOW()
                                    WHERE id = ? AND result_code = 1000
                                ");
                                $failStmt->bind_param("issi", $dbCode, $dbDesc, $callbackResponse, $txId);
                                $failStmt->execute();
                                $claimedRefund = $failStmt->affected_rows > 0;
                                $failStmt->close();

                                if ($claimedRefund) {
                                    $ledgerWhy = null;
                                    if (!av_wallet_apply($conn, (int)$userId, (float)$totalRefund, 'payout_release', 'b2c_tx', (string)$txId, 'Payout failed: ' . substr((string)$resultDesc, 0, 120), false, $ledgerWhy)) {
                                        throw new RuntimeException('Wallet refund failed: ' . (string)$ledgerWhy);
                                    }
                                    $refundStmt = $conn->prepare("UPDATE users SET total_b2c_withdrawn = GREATEST(0, total_b2c_withdrawn - ?) WHERE id = ?");
                                    if (!$refundStmt) {
                                        throw new RuntimeException('Could not prepare withdrawn-total adjustment');
                                    }
                                    $refundStmt->bind_param("di", $amount, $userId);
                                    if (!$refundStmt->execute()) {
                                        throw new RuntimeException('Could not reverse withdrawn total');
                                    }
                                    $refundStmt->close();

                                    if (!empty($txRes['withdrawal_request_id'])) {
                                        $queueId = (int)$txRes['withdrawal_request_id'];
                                        $queueError = substr((string)$resultDesc, 0, 240);
                                        $queueStmt = $conn->prepare("UPDATE withdrawal_requests SET status = 'failed', last_error = ?, completed_at = NOW(), processing_token = NULL, locked_until = NULL, updated_at = NOW() WHERE id = ? AND user_id = ? AND status NOT IN ('completed', 'failed', 'cancelled')");
                                        if (!$queueStmt) {
                                            throw new RuntimeException('Could not prepare queue failure update');
                                        }
                                        $queueStmt->bind_param("sii", $queueError, $queueId, $userId);
                                        if (!$queueStmt->execute() || $queueStmt->affected_rows !== 1) {
                                            $queueStmt->close();
                                            throw new RuntimeException('Could not mark queued withdrawal failed');
                                        }
                                        $queueStmt->close();
                                    }
                                }

                                $conn->commit();
                            } catch (Exception $e) {
                                $conn->rollback();
                            }
                        }
                    }
                }
            } else {
                // SUCCESS: Atomically finalize the payout and linked withdrawal request.
                $transactionStarted = false;

                try {
                    if (!$conn->begin_transaction()) {
                        throw new RuntimeException('Could not start successful payout transaction');
                    }
                    $transactionStarted = true;

                    $lookup = $conn->prepare(
                        "SELECT id, user_id, result_code FROM mpesa_b2c_transactions
                         WHERE conversation_id = ? OR originator_conversation_id = ?
                         ORDER BY id DESC LIMIT 1 FOR UPDATE"
                    );
                    if (!$lookup) {
                        throw new RuntimeException('Could not prepare successful payout lookup');
                    }

                    $lookup->bind_param("ss", $conversationID, $originatorConversationID);
                    if (!$lookup->execute()) {
                        throw new RuntimeException('Could not execute successful payout lookup');
                    }

                    $payout = $lookup->get_result()->fetch_assoc();
                    $lookup->close();

                    if (!$payout) {
                        throw new RuntimeException('Successful callback did not match a payout');
                    }

                    $payoutId = (int)$payout['id'];
                    $payoutUserId = (int)$payout['user_id'];
                    $payoutResultCode = (string)$payout['result_code'];

                    $isAlreadySuccessful = ($payoutResultCode === '0');
                    $isPending = ($payoutResultCode === '1000');

                    if (!$isAlreadySuccessful && !$isPending) {
                        throw new RuntimeException(
                            'Successful callback matched a payout already resolved with a different result'
                        );
                    }

                    // Lock the linked withdrawal request, if one exists.
                    $queueLookup = $conn->prepare(
                        "SELECT id, user_id, status FROM withdrawal_requests
                         WHERE b2c_transaction_id = ? FOR UPDATE"
                    );
                    if (!$queueLookup) {
                        throw new RuntimeException('Could not prepare withdrawal queue lookup');
                    }

                    $queueLookup->bind_param("i", $payoutId);
                    if (!$queueLookup->execute()) {
                        throw new RuntimeException('Could not execute withdrawal queue lookup');
                    }

                    $queue = $queueLookup->get_result()->fetch_assoc();
                    $queueLookup->close();

                    $allowedStates = ['scheduled', 'processing', 'submitted', 'review'];
                    $queueStatus = null;

                    if ($queue) {
                        if ((int)$queue['user_id'] !== $payoutUserId) {
                            throw new RuntimeException('Withdrawal request user does not match payout user');
                        }

                        $queueStatus = (string)$queue['status'];

                        if ($isPending && !in_array($queueStatus, $allowedStates, true)) {
                            throw new RuntimeException('Pending payout has a withdrawal request in a non-resolvable state');
                        }

                        if ($isAlreadySuccessful &&
                            $queueStatus !== 'completed' &&
                            !in_array($queueStatus, $allowedStates, true)) {
                            throw new RuntimeException('Already-successful payout has a conflicting withdrawal request state');
                        }
                    }

                    // Only a pending payout needs its transaction row updated.
                    // A repeated successful callback must not update or credit it again.
                    if ($isPending) {
                        $updateFields = ["result_code = ?", "result_desc = ?"];
                        $types = "ss";
                        $paramsArr = [$resultCode, $resultDesc];

                        if (!empty($transactionId)) {
                            $updateFields[] = "transaction_id = ?";
                            $types .= "s";
                            $paramsArr[] = $transactionId;
                        }
                        if (!empty($receiverName)) {
                            $updateFields[] = "receiver_name = ?";
                            $types .= "s";
                            $paramsArr[] = $receiverName;
                        }
                        if (!empty($completedAt)) {
                            $updateFields[] = "completed_at = ?";
                            $types .= "s";
                            $paramsArr[] = $completedAt;
                        }
                        if ($utility !== null) {
                            $updateFields[] = "utility_balance = ?";
                            $types .= "d";
                            $paramsArr[] = $utility;
                        }
                        if ($working !== null) {
                            $updateFields[] = "working_balance = ?";
                            $types .= "d";
                            $paramsArr[] = $working;
                        }
                        if ($charges !== null) {
                            $updateFields[] = "charges_balance = ?";
                            $types .= "d";
                            $paramsArr[] = $charges;
                        }

                        $updateFields[] = "raw_response = CONCAT(IFNULL(raw_response, ''), '\n[CALLBACK: ', ?, ']')";
                        $types .= "s";
                        $paramsArr[] = $callbackResponse;

                        $paramsArr[] = $payoutId;
                        $types .= "i";

                        $sql = "UPDATE mpesa_b2c_transactions SET " .
                            implode(", ", $updateFields) .
                            " WHERE id = ? AND result_code = 1000";

                        $stmt = $conn->prepare($sql);
                        if (!$stmt) {
                            throw new RuntimeException('Could not prepare successful payout update');
                        }

                        $bindParams = [$types];
                        foreach ($paramsArr as $k => $v) {
                            $bindParams[] = &$paramsArr[$k];
                        }
                        call_user_func_array([$stmt, 'bind_param'], $bindParams);

                        if (!$stmt->execute() || $stmt->affected_rows !== 1) {
                            $stmt->close();
                            throw new RuntimeException('Pending payout could not be finalized');
                        }
                        $stmt->close();
                    }

                    // Complete an eligible linked request. This also repairs a queue
                    // row left behind by an earlier successful payout finalization.
                    if ($queue && $queueStatus !== 'completed') {
                        $queueId = (int)$queue['id'];
                        $queueUpdate = $conn->prepare(
                            "UPDATE withdrawal_requests
                             SET status = 'completed', completed_at = NOW(), last_error = NULL,
                                 processing_token = NULL, locked_until = NULL, updated_at = NOW()
                             WHERE id = ? AND user_id = ?
                               AND status IN ('scheduled','processing','submitted','review')"
                        );
                        if (!$queueUpdate) {
                            throw new RuntimeException('Could not prepare withdrawal completion update');
                        }

                        $queueUpdate->bind_param("ii", $queueId, $payoutUserId);
                        if (!$queueUpdate->execute() || $queueUpdate->affected_rows !== 1) {
                            $queueUpdate->close();
                            throw new RuntimeException('Could not mark withdrawal request completed');
                        }
                        $queueUpdate->close();
                    }

                    if (!$conn->commit()) {
                        throw new RuntimeException('Could not commit successful payout finalization');
                    }
                    $transactionStarted = false;

                } catch (Throwable $e) {
                    if ($transactionStarted) {
                        try {
                            $conn->rollback();
                        } catch (Throwable $rollbackError) {
                            error_log('B2C success callback rollback failed: ' . get_class($rollbackError));
                        }
                    }
                    error_log('B2C success callback finalization failed: ' . get_class($e));
                }
            }
        }
    }
}

http_response_code(200);
header('Content-Type: application/json');
echo json_encode(["ResultCode" => 0, "ResultDesc" => "Success"]);