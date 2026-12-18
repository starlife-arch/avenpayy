<?php
require_once __DIR__ . '/../lib/cron_guard.php';
av_cron_guard();
require_once __DIR__ . '/../lib/ledger.php';
require_once __DIR__ . '/../lib/phone_verification.php';
require_once __DIR__ . '/../lib/notifications.php';
require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../database_config/env.php';
require_once __DIR__ . '/../lib/daraja_environment.php';
// Pull in centralized database configuration layer from root
require_once __DIR__ . '/../database_config/db.php';

// Define Path to Logs Directory
define('LOGS_DIR', av_log_dir());

/**
 * Logger Helper Function
 */
function logMessage($filename, $message) {
    if (!is_dir(LOGS_DIR)) {
        mkdir(LOGS_DIR, 0755, true);
    }
    $timestamp = date('Y-m-d H:i:s');
    $formattedMessage = "[{$timestamp}] " . (is_array($message) || is_object($message) ? json_encode($message) : $message) . PHP_EOL;
    $logPath = av_log_path($filename);
    file_put_contents($logPath, $formattedMessage, FILE_APPEND | LOCK_EX);
    @chmod($logPath, 0600);
}

function getAccessTokenForCredentials($consumerKey, $consumerSecret) {
    $url = av_daraja_oauth_url();
    $credentials = base64_encode($consumerKey . ':' . $consumerSecret);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Authorization: Basic ' . $credentials],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError || $httpCode !== 200) {
        logMessage('error.log', "OAuth request failed. HTTP Code: {$httpCode}; cURL transport failure: " . ($curlError ? "yes" : "no"));
        return null;
    }

    $result = json_decode($response, true);
    return $result['access_token'] ?? null;
}

// 1. CONCURRENCY LOCK: Prevent multiple cron instances from overlapping
$lockFile = sys_get_temp_dir() . '/b2c_pull_cron.lock';
$lockHandle = fopen($lockFile, 'c+');

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    logMessage('error.log', "B2C Pull Cron Skipped: Previous instance is still running.");
    exit("Cron already running.");
}

// Set execution time limit
set_time_limit(600); // 10 minutes max for multiple gateways

// Dynamic Fee Calculator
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


/**
 * Correlate a pulled C2B transaction with an AvenPay STK request.
 * Any tuple match is held for review, never automatically credited or suspended.
 */
function av_find_stk_topup_match($conn, $walletId, $senderPhone, $amount, $transactionTime) {
    $normalizedSender = av_phone_normalize_kenya((string) $senderPhone);
    if (trim((string) $walletId) === '') {
        return null;
    }

    try {
        $timezone = new DateTimeZone('Africa/Nairobi');
        $rawTime = trim((string) $transactionTime);
        $digits = preg_replace('/[^0-9]/', '', $rawTime);
        if (strlen($digits) === 14) {
            $transactionDate = DateTime::createFromFormat('!YmdHis', $digits, $timezone);
        } elseif (preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $rawTime)) {
            $transactionDate = DateTime::createFromFormat('!Y-m-d H:i:s', $rawTime, $timezone);
        } else {
            $transactionDate = false;
        }
        $dateErrors = DateTime::getLastErrors();
        if (!$transactionDate || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
            // Fail closed: an unparseable timestamp must never be treated as
            // proof that a C2B deposit was manual PayBill.
            return ['ambiguous' => true];
        }
    } catch (Throwable $e) {
        return ['ambiguous' => true];
    }

    $from = clone $transactionDate;
    // Cover the full pull lookback so delayed callbacks are not misclassified as manual deposits.
    $from->modify('-48 hours');
    $to = clone $transactionDate;
    $to->modify('+10 minutes');
    $lowerAmount = max(0, (float) $amount - 0.01);
    $upperAmount = (float) $amount + 0.01;
    $fromText = $from->format('Y-m-d H:i:s');
    $toText = $to->format('Y-m-d H:i:s');

    $stmt = $conn->prepare(
        "SELECT id, status, receipt_number, result_code, phone_number, created_at
         FROM b2c_topup_transactions
         WHERE wallet_id = ?
           AND amount BETWEEN ? AND ?
           AND created_at BETWEEN ? AND ?
           AND LOWER(status) IN ('pending', 'completed', 'success')
         ORDER BY created_at DESC
         LIMIT 25"
    );
    if (!$stmt) {
        throw new RuntimeException('Could not inspect STK requests for PayBill correlation.');
    }
    $stmt->bind_param('sddss', $walletId, $lowerAmount, $upperAmount, $fromText, $toText);
    $stmt->execute();
    $result = $stmt->get_result();
    $match = null;
    while ($row = $result->fetch_assoc()) {
        $candidatePhone = av_phone_normalize_kenya((string) ($row['phone_number'] ?? ''));
        if ($normalizedSender === null || ($candidatePhone !== null && hash_equals($normalizedSender, $candidatePhone))) {
            $match = $row;
            break;
        }
    }
    $stmt->close();
    return $match;
}

// 2. Fetch gateways from daraja_gateways with valid initiator credentials present (ignoring is_active status)
$gatewaysResult = $conn->query("
    SELECT shortcode, consumer_key, consumer_secret, initiator_username, initiator_password 
    FROM daraja_gateways 
    WHERE initiator_username IS NOT NULL AND initiator_username != '' 
      AND initiator_password IS NOT NULL AND initiator_password != ''
");

if (!$gatewaysResult || $gatewaysResult->num_rows === 0) {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    exit("No gateways with valid initiator credentials found in daraja_gateways.");
}

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    echo "<h2>M-Pesa Multi-Gateway Logs & Wallet Reconciliation</h2><hr>";
} else {
    logMessage('cron.log', "M-Pesa Multi-Gateway Pull Sync started.");
}

// Loop through each configured gateway record
while ($configRow = $gatewaysResult->fetch_assoc()) {
    $paybillNumber = trim($configRow['shortcode']);
     // daraja_gateways stores these gateway credentials as plaintext; do not attempt decryption.
    $consumerKey = trim((string)$configRow['consumer_key']);
    $consumerSecret = trim((string)$configRow['consumer_secret']);
    $initiatorUser = trim($configRow['initiator_username']);
    $initiatorPass = trim((string)$configRow['initiator_password']);

    if (empty($paybillNumber) || empty($consumerKey) || empty($consumerSecret)) {
        logMessage('error.log', "Skipping gateway {$paybillNumber} due to incomplete credentials.");
        continue;
    }

    $accessToken = getAccessTokenForCredentials($consumerKey, $consumerSecret);
    if (!$accessToken) {
        logMessage('error.log', "Pull Cron Error: Could not retrieve Access Token for gateway/shortcode {$paybillNumber}.");
        continue;
    }

    $url = av_daraja_endpoint('pulltransactions/v1/query');

    // Safely retrieve last transaction time for THIS specific gateway shortcode
    $startDate = null;
    $stmtMax = $conn->prepare("SELECT MAX(trans_time) as last_time FROM paybill_logs WHERE shortcode = ?");
    if ($stmtMax) {
        $stmtMax->bind_param("s", $paybillNumber);
        $stmtMax->execute();
        $resMax = $stmtMax->get_result()->fetch_assoc();
        $stmtMax->close();
        
        if ($resMax && !empty($resMax['last_time'])) {
            try {
                $cleanTime = rtrim(trim($resMax['last_time']), '+-');
                $startDate = new DateTime($cleanTime);
                $startDate->modify('-10 minutes');
            } catch (Exception $e) {
                $startDate = null;
            }
        }
    }

    if (!$startDate) {
        $startDate = new DateTime();
        $startDate->modify('-48 hours');
    }

    $endDate = new DateTime(); 
    $maxPastLimit = new DateTime();
    $maxPastLimit->modify('-48 hours');
    if ($startDate < $maxPastLimit) {
        $startDate = $maxPastLimit;
    }

    if (!$isCli) {
        echo "<h3>Syncing Gateway Shortcode: {$paybillNumber}</h3>";
        echo "<p><b>Range:</b> " . $startDate->format('Y-m-d H:i:s') . " to " . $endDate->format('Y-m-d H:i:s') . "</p>";
        echo "<table border='1' cellpadding='8' cellspacing='0' style='border-collapse: collapse; width: 100%; text-align: left; font-family: Arial, sans-serif; margin-bottom: 20px;'>";
        echo "<tr style='background-color: #00703c; color: white;'>";
        echo "<th>#</th><th>Receipt (Trans ID)</th><th>Sender</th><th>Phone</th><th>Gross Amount</th><th>Fee</th><th>Net Credited</th><th>Account / Wallet ID</th><th>Date</th><th>Status</th>";
        echo "</tr>";
    }

    $totalSynced = 0;
    $totalCredited = 0;
    $cursor = clone $startDate;

    while ($cursor < $endDate) {
        $chunkStart = clone $cursor;
        $chunkEnd   = clone $cursor;
        $chunkEnd->modify('+47 hours');

        if ($chunkEnd > $endDate) {
            $chunkEnd = clone $endDate;
        }

        $strStart = $chunkStart->format('Y-m-d H:i:s');
        $strEnd   = $chunkEnd->format('Y-m-d H:i:s');
        $offset = 0;
        $hasNext = true;

        while ($hasNext) {
            $requestData = [
                "ShortCode"   => (string)$paybillNumber,
                "StartDate"   => $strStart,
                "EndDate"     => $strEnd,
                "OffSetValue" => (string)$offset
            ];

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . trim($accessToken),
                    'Content-Type: application/json'
                ],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($requestData),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            $result = json_decode($response, true);


            if ($httpCode !== 200 || (isset($result['ResponseCode']) && $result['ResponseCode'] !== "1000")) {
                logMessage('error.log', "Pull API Issue [Gateway: {$paybillNumber}] HTTP {$httpCode}; cURL transport failure: " . ($curlError ? "yes" : "no"));
            }

            if (isset($result['ResponseCode']) && $result['ResponseCode'] === "1000" && !empty($result['Response'])) {
                foreach ($result['Response'] as $batch) {
                    if (!is_array($batch)) continue;

                    foreach ($batch as $tx) {
                        $totalSynced++;
                        $transId    = $tx['transactionId'] ?? $tx['TransID'] ?? 'N/A';
                        $transType  = isset($tx['transactiontype']) && is_scalar($tx['transactiontype'])
                            ? trim((string) $tx['transactiontype'])
                            : '';
                        $transTime  = $tx['trxDate'] ?? $tx['TransTime'] ?? '';
                        $grossAmount = floatval($tx['amount'] ?? $tx['TransAmount'] ?? 0);
                        $billRef    = trim($tx['billreference'] ?? $tx['BillRefNumber'] ?? '');
                        $msisdn     = $tx['msisdn'] ?? $tx['MSISDN'] ?? '';
                        $sender     = $tx['sender'] ?? 'N/A';
                        $firstName  = $tx['firstname'] ?? $sender;
                        $middleName = $tx['middlename'] ?? null;
                        $lastName   = $tx['lastname'] ?? null;
                        $rawJson    = json_encode($tx);

                        $topupFee = getTransactionFee($conn, 'c2b_topup', $grossAmount);
                        $netCreditAmount = $grossAmount - $topupFee;

                        $walletCreditedStatus = "<span style='color: orange;'>Wallet not available</span>";

                        if (!empty($transId) && $transId !== 'N/A' && isset($conn)) {
                            try {
                                $stmt = $conn->prepare("INSERT INTO paybill_logs 
                                    (trans_id, trans_type, trans_time, amount, shortcode, bill_ref, msisdn, first_name, middle_name, last_name, raw_payload) 
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                                    ON DUPLICATE KEY UPDATE 
                                        trans_id = VALUES(trans_id),
                                        first_name = VALUES(first_name)");

                                $stmt->bind_param("sssssssssss", $transId, $transType, $transTime, $grossAmount, $paybillNumber, $billRef, $msisdn, $firstName, $middleName, $lastName, $rawJson);
                                $stmt->execute();
                                $stmt->close();

                                  try {
                                      $conn->begin_transaction();

                                      // Only a currently active, explicitly approved reservation
                                      // can receive a PayBill wallet credit. Legacy wallet_id values
                                      // are intentionally not sufficient.
                                      $stmtUser = $conn->prepare(
                                          "SELECT u.id, r.wallet_id, u.username, u.email
                                           FROM users u
                                           INNER JOIN wallet_id_reservations r
                                             ON r.id = u.active_wallet_reservation_id
                                            AND r.user_id = u.id
                                            AND r.status = 'approved'
                                            AND u.wallet_id = r.wallet_id
                                           WHERE u.wallet_id = ?
                                           LIMIT 1 FOR UPDATE"
                                      );
                                      $stmtUser->bind_param("s", $billRef);
                                      $stmtUser->execute();
                                      $userRow = $stmtUser->get_result()->fetch_assoc();
                                      $stmtUser->close();
                                      $walletReservationActive = (bool) $userRow;

                                      // Preserve account attribution for legacy/inactive IDs,
                                      // but never treat them as eligible for automatic credit.
                                      if (!$userRow && trim((string) $billRef) !== '') {
                                          $legacyOwnerStmt = $conn->prepare(
                                              "SELECT id FROM users WHERE wallet_id = ? LIMIT 1 FOR UPDATE"
                                          );
                                          $legacyOwnerStmt->bind_param('s', $billRef);
                                          $legacyOwnerStmt->execute();
                                          $legacyOwner = $legacyOwnerStmt->get_result()->fetch_assoc();
                                          $legacyOwnerStmt->close();
                                          if ($legacyOwner) {
                                              $userRow = ['id' => (int) $legacyOwner['id']];
                                          }
                                      }

                                      $userId = $userRow ? (int) $userRow['id'] : null;
                                      $senderPhone = av_phone_normalize_kenya((string) $msisdn);
                                      $walletCreditAllowed = false;
                                      $alreadyCreditedStkReceipt = false;
                                      $typeForPolicy = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $transType) ?? '');
                                      $stkTopupMatch = null;
                                      $receiptTopupMatch = null;

                                      if ($userRow) {
                                          $receiptStmt = $conn->prepare(
                                              "SELECT id, status, result_code
                                               FROM b2c_topup_transactions
                                               WHERE receipt_number = ?
                                               LIMIT 1 FOR UPDATE"
                                          );
                                          $receiptStmt->bind_param('s', $transId);
                                          $receiptStmt->execute();
                                          $receiptTopupMatch = $receiptStmt->get_result()->fetch_assoc();
                                          $receiptStmt->close();

                                          $stkTopupMatch = av_find_stk_topup_match(
                                              $conn, $billRef, $msisdn, $grossAmount, $transTime
                                          );
                                      }

                                      $transactionTypeMissing = ($typeForPolicy === '');
                                      $stkCorrelationUncertain = $transactionTypeMissing
                                          || (is_array($stkTopupMatch) && !empty($stkTopupMatch['ambiguous']));
                                      $isStkPayment = ($stkTopupMatch !== null || strpos($typeForPolicy, 'stk') !== false);
                                      // A known receipt or matching STK request must never enter
                                      // the manual-PayBill account-suspension path.
                                      // If transaction time is missing or malformed, the
                                      // C2B pull record cannot safely distinguish manual PayBill
                                      // from an STK deposit. Do not credit or auto-suspend it.
                                      $isManualPaybill = !$isStkPayment
                                          && !$receiptTopupMatch
                                          && !$stkCorrelationUncertain;
                                      $fundingPhoneApproved = false;

                                      // Determine whether the sender itself is approved even when
                                      // the wallet reservation is legacy/inactive. Such deposits
                                      // remain uncredited, but an approved sender is not a mismatch.
                                      if ($userId !== null && $isManualPaybill && $senderPhone !== null) {
                                          $fundingPhoneStmt = $conn->prepare(
                                              "SELECT id FROM approved_funding_phones
                                               WHERE user_id = ? AND phone_number = ? AND status = 'approved'
                                               LIMIT 1 FOR UPDATE"
                                          );
                                          $fundingPhoneStmt->bind_param('is', $userId, $senderPhone);
                                          $fundingPhoneStmt->execute();
                                          $fundingPhoneApproved = (bool) $fundingPhoneStmt->get_result()->fetch_assoc();
                                          $fundingPhoneStmt->close();
                                      }

                                      $reconciliationStatus = 'unmatched';
                                      $reconciliationReason = 'No active approved wallet-ID reservation matches this PayBill reference.';

                                      if ($userRow) {
                                          if (!$walletReservationActive) {
                                              $reconciliationStatus = 'ineligible';
                                              $reconciliationReason = 'The wallet reference belongs to an account without a currently active approved wallet-ID reservation.';
                                          } else {
                                          if ($receiptTopupMatch) {
                                              $receiptStatus = strtolower((string) ($receiptTopupMatch['status'] ?? ''));
                                              $receiptComplete = (
                                                  in_array($receiptStatus, ['completed', 'success'], true)
                                                  || (string) ($receiptTopupMatch['result_code'] ?? '') === '0'
                                              );
                                              if ($receiptComplete) {
                                                  $alreadyCreditedStkReceipt = true;
                                                  $reconciliationStatus = 'credited';
                                                  $reconciliationReason = 'This receipt is already recorded by an STK top-up callback; duplicate wallet credit skipped.';
                                              } else {
                                                  $reconciliationStatus = 'awaiting_review';
                                                  $reconciliationReason = 'A top-up record exists for this receipt but is not confirmed complete; manual reconciliation required.';
                                              }
                                          } elseif ($stkCorrelationUncertain) {
                                              $reconciliationStatus = 'awaiting_review';
                                              $reconciliationReason = 'The Safaricom transaction timestamp is missing or invalid; automatic STK/manual PayBill classification and wallet credit are withheld pending review.';
                                          } elseif ($stkTopupMatch !== null) {
                                              $reconciliationStatus = 'awaiting_review';
                                              $reconciliationReason = 'This PayBill transaction matches an AvenPay STK request; awaiting callback/receipt confirmation.';
                                          } elseif ($senderPhone === null) {
                                              $reconciliationStatus = 'ineligible';
                                              $reconciliationReason = 'Sender phone is missing or is not a valid Kenyan mobile number.';
                                          } elseif ($isStkPayment) {
                                              // STK wallet top-ups remain restricted to the verified
                                              // registered phone; additional funding-phone approvals
                                              // do not bypass the STK registered-phone rule.
                                              $phoneState = av_phone_verification_state($conn, $userId);
                                              $registeredPhone = av_phone_normalize_kenya((string) ($phoneState['phone'] ?? ''));
                                              if (!empty($phoneState['verified']) && $registeredPhone !== null
                                                  && hash_equals($registeredPhone, $senderPhone)) {
                                                  $walletCreditAllowed = true;
                                                  $reconciliationStatus = 'approved';
                                                  $reconciliationReason = 'STK sender matches the merchant verified registered phone.';
                                              } else {
                                                  $reconciliationStatus = 'ineligible';
                                                  $reconciliationReason = 'STK sender does not match the merchant verified registered phone.';
                                              }
                                          } else {
                                              // Manual PayBill deposits require an independently
                                              // approved funding phone for wallet credit.
                                              if ($fundingPhoneApproved) {
                                                  $fundingPhoneApproved = true;
                                                  $walletCreditAllowed = true;
                                                  $reconciliationStatus = 'approved';
                                                  $reconciliationReason = 'Manual PayBill sender matches an approved funding phone.';
                                              } else {
                                                  $reconciliationStatus = 'ineligible';
                                                  $reconciliationReason = 'Manual PayBill sender is not on this merchant account approved funding-phone list.';
                                              }
                                          }
                                          }
                                      }

                                      // The unique transaction reference makes this decision idempotent.
                                      // Existing reconciliation records are never silently re-approved.
                                      if ($userId === null) {
                                          $reconInsert = $conn->prepare(
                                              "INSERT IGNORE INTO paybill_reconciliation
                                               (trans_id, user_id, wallet_id_received, sender_phone, amount, credit_status, reason)
                                               VALUES (?, NULL, ?, ?, ?, ?, ?)"
                                          );
                                          $reconInsert->bind_param(
                                              'sssdss',
                                              $transId,
                                              $billRef,
                                              $msisdn,
                                              $grossAmount,
                                              $reconciliationStatus,
                                              $reconciliationReason
                                          );
                                      } else {
                                          $reconInsert = $conn->prepare(
                                              "INSERT IGNORE INTO paybill_reconciliation
                                               (trans_id, user_id, wallet_id_received, sender_phone, amount, credit_status, reason)
                                               VALUES (?, ?, ?, ?, ?, ?, ?)"
                                          );
                                          $reconInsert->bind_param(
                                              'sissdss',
                                              $transId,
                                              $userId,
                                              $billRef,
                                              $msisdn,
                                              $grossAmount,
                                              $reconciliationStatus,
                                              $reconciliationReason
                                          );
                                      }
                                      $reconInsert->execute();
                                      $newReconciliation = ($reconInsert->affected_rows === 1);
                                      $reconInsert->close();

                                      if (!$newReconciliation) {
                                          $conn->commit();
                                          $walletCreditedStatus = "<span style='color: blue;'>Already reconciled; no repeat credit</span>";
                                      } elseif ($alreadyCreditedStkReceipt) {
                                          $markExistingStk = $conn->prepare(
                                              "UPDATE paybill_reconciliation
                                               SET credit_status = 'credited', credited_at = NOW(), reason = ?
                                               WHERE trans_id = ? AND credit_status = 'credited'"
                                          );
                                          $existingStkReason = 'STK callback already credited this receipt; no pull credit applied.';
                                          $markExistingStk->bind_param('ss', $existingStkReason, $transId);
                                          $markExistingStk->execute();
                                          $markExistingStk->close();
                                          $conn->commit();
                                          $walletCreditedStatus = "<span style='color: blue;'>STK callback already credited; duplicate skipped</span>";
                                      } elseif (!$walletCreditAllowed) {
                                          $accountSuspendedForPaybill = false;
                                          // An identified merchant making a manual PayBill deposit
                                          // from a sender not on its approved funding-phone list
                                          // triggers account-wide suspension. STK mismatches do not
                                          // trigger this PayBill-specific rule.
                                          if ($isManualPaybill && !$fundingPhoneApproved && $userId !== null) {
                                              $suspendStmt = $conn->prepare(
                                                  "UPDATE users SET status = 'suspended'
                                                   WHERE id = ? AND LOWER(status) = 'active'
                                                   LIMIT 1"
                                              );
                                              $suspendStmt->bind_param('i', $userId);
                                              if (!$suspendStmt->execute()) {
                                                  throw new RuntimeException('Could not suspend account after unapproved PayBill funding.');
                                              }
                                              // Restore is permitted only when this specific event
                                              // actually changed an active account to suspended.
                                              $suspensionApplied = ($suspendStmt->affected_rows === 1);
                                              $suspendStmt->close();

                                              $suspensionReason = 'Manual PayBill deposit received from a phone number that is not approved for this merchant account.';
                                              $auditStmt = $conn->prepare(
                                                  "INSERT IGNORE INTO paybill_account_suspensions
                                                   (user_id, trans_id, sender_phone, wallet_id_received, reason, suspension_applied)
                                                   VALUES (?, ?, ?, ?, ?, ?)"
                                              );
                                              $auditStmt->bind_param('issssi', $userId, $transId, $msisdn, $billRef, $suspensionReason, $suspensionApplied);
                                              if (!$auditStmt->execute()) {
                                                  throw new RuntimeException('Could not record the PayBill account suspension audit event.');
                                              }
                                              $auditStmt->close();
                                              $accountSuspendedForPaybill = $suspensionApplied;
                                          }
                                          $conn->commit();
                                          if ($accountSuspendedForPaybill && isset($userRow['email'], $userRow['username']) && filter_var((string) $userRow['email'], FILTER_VALIDATE_EMAIL)) {
                                              av_notify_lifecycle(
                                                  (string) $userRow['email'],
                                                  (string) $userRow['username'],
                                                  'Your AvenPay account has been suspended for a funding review',
                                                  'Account suspended for funding review',
                                                  'A manual PayBill deposit was received from a phone number that is not approved for your merchant account. The deposit was not credited. Contact AvenPay Support and complete the review before account access can be restored.',
                                                  ['PayBill receipt' => (string) $transId, 'Sender phone' => (string) ($senderPhone ?? 'Unavailable')],
                                                  'security',
                                                  'Contact AvenPay Support',
                                                  'https://avenpay.co.ke/contact',
                                                  'paybill-auto-suspension-' . (string) $transId
                                              );
                                          }
                                          $walletCreditedStatus = "<span style='color: orange;'>Not credited; account suspended for funding review</span>";
                                      } else {
                                          $stmtCheck = $conn->prepare(
                                              "SELECT id, status, result_code
                                               FROM b2c_topup_transactions
                                               WHERE receipt_number = ?
                                               LIMIT 1 FOR UPDATE"
                                          );
                                          $stmtCheck->bind_param("s", $transId);
                                          $stmtCheck->execute();
                                          $existingTopup = $stmtCheck->get_result()->fetch_assoc();
                                          $stmtCheck->close();

                                          if ($existingTopup) {
                                              $existingIsComplete = (
                                                  strtolower((string) ($existingTopup['status'] ?? '')) === 'completed'
                                                  || strtolower((string) ($existingTopup['status'] ?? '')) === 'success'
                                                  || (string) ($existingTopup['result_code'] ?? '') === '0'
                                              );
                                              $finalStatus = $existingIsComplete ? 'credited' : 'awaiting_review';
                                              $finalReason = $existingIsComplete
                                                  ? 'A completed top-up record already exists for this receipt; duplicate credit skipped.'
                                                  : 'A non-completed top-up record already exists for this receipt; manual reconciliation required.';
                                              $updateRecon = $conn->prepare(
                                                  "UPDATE paybill_reconciliation
                                                   SET credit_status = ?, reason = ?, credited_at = IF(? = 'credited', NOW(), credited_at)
                                                   WHERE trans_id = ?"
                                              );
                                              $updateRecon->bind_param('ssss', $finalStatus, $finalReason, $finalStatus, $transId);
                                              $updateRecon->execute();
                                              $updateRecon->close();
                                              $conn->commit();
                                              $walletCreditedStatus = "<span style='color: blue;'>Existing receipt; duplicate credit skipped</span>";
                                          } else {
                                              if ($netCreditAmount <= 0) {
                                                  throw new RuntimeException("Net credit is not positive.");
                                              }

                                              $insertTopup = $conn->prepare("
                                                  INSERT INTO b2c_topup_transactions
                                                  (user_id, wallet_id, checkout_request_id, merchant_request_id, phone_number, amount, status, receipt_number, result_code, result_desc, created_at)
                                                  VALUES (?, ?, ?, ?, ?, ?, 'completed', ?, 0, 'Auto-credited via approved PayBill funding policy', NOW())
                                              ");
                                              $checkoutReqId = 'PULL_' . $transId;
                                              $merchantReqId = 'PULL_API';
                                              $insertTopup->bind_param("issssds", $userId, $billRef, $checkoutReqId, $merchantReqId, $msisdn, $grossAmount, $transId);
                                              $insertTopup->execute();
                                              $insertTopup->close();

                                              $why = null;
                                              $applied = av_wallet_apply(
                                                  $conn,
                                                  $userId,
                                                  (float) $netCreditAmount,
                                                  'topup_credit',
                                                  'pull',
                                                  (string) $transId,
                                                  'Approved funding phone pull credit ' . $transId,
                                                  false,
                                                  $why
                                              );
                                              if (!$applied) {
                                                  throw new RuntimeException("Wallet credit rejected: " . ($why ?? 'unknown'));
                                              }

                                              $markCredited = $conn->prepare(
                                                  "UPDATE paybill_reconciliation
                                                   SET credit_status = 'credited', credited_at = NOW(),
                                                       credit_attempts = credit_attempts + 1,
                                                       reason = ?
                                                   WHERE trans_id = ? AND credit_status = 'approved'"
                                              );
                                              $creditedReason = 'Eligible sender verified; wallet ledger credit committed.';
                                              $markCredited->bind_param('ss', $creditedReason, $transId);
                                              $markCredited->execute();
                                              if ($markCredited->affected_rows !== 1) {
                                                  $markCredited->close();
                                                  throw new RuntimeException('PayBill reconciliation state could not be finalized.');
                                              }
                                              $markCredited->close();

                                              $conn->commit();
                                              $totalCredited++;
                                              $walletCreditedStatus = "<b style='color: green;'>CreditedNet: KES " . number_format($netCreditAmount, 2) . " (Fee: KES " . number_format($topupFee, 2) . ")</b>";
                                          }
                                      }
                                  } catch (Throwable $e) {
                                      try {
                                          $conn->rollback();
                                      } catch (Throwable $rollbackError) {
                                          // Preserve the original processing error.
                                      }
                                      throw $e;
                                  }
                            } catch (Throwable $e) {
                                logMessage('error.log', "Gateway Pull DB Error; exception type: " . get_class($e));
                                $walletCreditedStatus = "<span style='color: red;'>DB Error</span>";
                            }
                        }

                        if (!$isCli) {
                            echo "<tr>";
                            echo "<td><b>{$totalSynced}</b></td>";
                            echo "<td style='color: #04af84; font-weight: bold;'>{$transId}</td>";
                            echo "<td><b>{$sender}</b></td>";
                            echo "<td>{$msisdn}</td>";
                            echo "<td>KES " . number_format($grossAmount, 2) . "</td>";
                            echo "<td style='color: #d9534f;'>KES " . number_format($topupFee, 2) . "</td>";
                            echo "<td style='color: green; font-weight: bold;'>KES " . number_format($netCreditAmount, 2) . "</td>";
                            echo "<td>{$billRef}</td>";
                            echo "<td>{$transTime}</td>";
                            echo "<td>{$walletCreditedStatus}</td>";
                            echo "</tr>";
                        }
                    }
                }
            }

            $hasNext = isset($result['HasNext']) && $result['HasNext'] === true;
            if ($hasNext) {
                $offset += 100;
            } else {
                break;
            }
        }

        $cursor->modify('+47 hours');
    }

    if (!$isCli) {
        echo "</table>";
    } else {
        logMessage('cron.log', "Gateway {$paybillNumber} Sync finished. Logged: {$totalSynced}, Credited: {$totalCredited}");
    }
}

if (!$isCli) {
    echo "<div style='background: #e8f5e9; border: 1px solid #4caf50; padding: 12px; border-radius: 5px; color: #2e7d32; font-family: Arial, sans-serif;'>";
    echo "<b>All Gateways Synchronized Successfully (Active and Inactive Checked)!</b>";
    echo "</div>";
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);