<?php
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'message' => 'POST requests only.']);
    exit();
}
require_once __DIR__ . '/../../lib/ledger.php';
require_once __DIR__ . '/../../lib/withdrawal_schedule.php';
require_once __DIR__ . '/../../lib/notifications.php';
require_once __DIR__ . '/../../database_config/env.php';
// b2c/payout/withdraw.php
session_start(); // <-- Added session_start() to allow session authentication from fetch requests

$dbPath = $_SERVER['DOCUMENT_ROOT'] . '/database_config/db.php';
if (!file_exists($dbPath)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'The database configuration file is missing. Please contact support.']);
    exit();
}
require_once $dbPath;
require_once __DIR__ . '/../../lib/customer_access.php';
require_once __DIR__ . '/../../lib/security.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { av_rate_limit_or_die('withdraw', 20, 60); }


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
    return null;
}


function av_has_column($conn, $table, $col) {
    static $cache = [];
    $k = $table . '.' . $col;
    if (isset($cache[$k])) return $cache[$k];
    $st = $conn->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    if (!$st) return $cache[$k] = false;
    $st->bind_param("ss", $table, $col);
    $st->execute();
    $cache[$k] = (bool) $st->get_result()->fetch_row();
    $st->close();
    return $cache[$k];
}


// Parse Input Data (Support both $_POST and JSON input payloads)
$inputData = $_POST;
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $rawInput = file_get_contents('php://input');
    $jsonData = json_decode($rawInput, true);
    if (is_array($jsonData)) {
        $inputData = array_merge($inputData, $jsonData);
    }
}

$user_id = null;
$wallet_id = '';
$userRes = null;
$isApiAuth = false;

// AUTHENTICATION: Check API Headers OR Web Session
$headers = function_exists('getallheaders') ? getallheaders() : [];
$normalizedHeaders = [];
foreach ($headers as $k => $v) {
    $normalizedHeaders[strtolower($k)] = $v;
}

$apiWalletId = $normalizedHeaders['x-wallet-id'] ?? $inputData['wallet_id'] ?? '';
$apiSecurityKey = $normalizedHeaders['x-security-credential'] ?? $inputData['security_credential'] ?? '';

$apiWalletId = is_scalar($apiWalletId) ? (string)$apiWalletId : '';
$apiSecurityKey = is_string($apiSecurityKey) ? $apiSecurityKey : '';

if (!empty($apiWalletId) && !empty($apiSecurityKey)) {
    // API / cURL Mode: Authenticate using Wallet ID and Security Credential API Key
    $stmt = $conn->prepare("SELECT id, username, email, wallet_id, phone_number, b2c_wallet_balance, b2c_withdrawal_pin, b2c_security_credential, use_custom_mpesa FROM users WHERE wallet_id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $apiWalletId);
        $stmt->execute();
        $userRes = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    if (!$userRes) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'The Wallet ID provided is invalid or does not exist.']);
        exit();
    }

    $storedCredential = trim((string)($userRes['b2c_security_credential'] ?? ''));
    if ($storedCredential === '' || !hash_equals($storedCredential, (string)$apiSecurityKey)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Access denied. The security credential or API key is incorrect.']);
        exit();
    }

    $user_id = $userRes['id'];
    $isApiAuth = true;

} elseif (isset($_SESSION['user_id'])) {
    // Dashboard Web Session Mode
    $user_id = $_SESSION['user_id'];
    $uStmt = $conn->prepare("SELECT id, username, email, wallet_id, phone_number, b2c_wallet_balance, b2c_withdrawal_pin, use_custom_mpesa FROM users WHERE id = ? LIMIT 1");
    $uStmt->bind_param("i", $user_id);
    $uStmt->execute();
    $userRes = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();

    if (!$userRes) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Your user account could not be found.']);
        exit();
    }

    // Web Session Mode requires PIN verification
    $pinInput = trim($inputData['pin'] ?? '');
    if (empty($pinInput) || !preg_match('/^\d{4}$/', $pinInput)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Please provide a valid withdrawal PIN consisting of exactly 4 numbers.']);
        exit();
    }

    $hasPinLock = av_has_column($conn, 'users', 'pin_failed_attempts') && av_has_column($conn, 'users', 'pin_locked_until');
    if ($hasPinLock) {
        $lk = $conn->prepare("SELECT pin_locked_until FROM users WHERE id = ? AND pin_locked_until IS NOT NULL AND pin_locked_until > NOW()");
        $lk->bind_param("i", $user_id);
        $lk->execute();
        $locked = $lk->get_result()->fetch_assoc();
        $lk->close();
        if ($locked) {
            http_response_code(429);
            echo json_encode(['status' => 'error', 'message' => 'Too many incorrect PIN attempts. Withdrawals are locked for 15 minutes.']);
            exit();
        }
    }

    $hashedPin = $userRes['b2c_withdrawal_pin'] ?? '';
    if (empty($hashedPin) || !password_verify($pinInput, $hashedPin)) {
        if ($hasPinLock) {
            $bad = $conn->prepare("UPDATE users SET pin_locked_until = IF(pin_failed_attempts + 1 >= 5, DATE_ADD(NOW(), INTERVAL 15 MINUTE), pin_locked_until), pin_failed_attempts = pin_failed_attempts + 1 WHERE id = ?");
            $bad->bind_param("i", $user_id);
            $bad->execute();
            $bad->close();
            $rs = $conn->prepare("UPDATE users SET pin_failed_attempts = 0 WHERE id = ? AND pin_locked_until IS NOT NULL AND pin_locked_until > NOW()");
            $rs->bind_param("i", $user_id);
            $rs->execute();
            $rs->close();
        }
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'The withdrawal PIN you entered is incorrect. Please try again.']);
        exit();
    }
    if ($hasPinLock) {
        $ok = $conn->prepare("UPDATE users SET pin_failed_attempts = 0, pin_locked_until = NULL WHERE id = ?");
        $ok->bind_param("i", $user_id);
        $ok->execute();
        $ok->close();
    }
} else {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized access. Please log in or provide valid security headers.']);
    exit();
}

/*
 * Central account-access enforcement:
 * - API credentials: active account + verified email + enrolled authenticator.
 * - Dashboard: same requirements plus a valid recent MFA session.
 * This check runs before any payout reservation or provider request.
 */
$access = av_customer_access_check(
    $conn,
    (int)$user_id,
    !$isApiAuth
);

if (empty($access['ok'])) {
    $reason = (string)($access['reason'] ?? 'access_check_error');

    if ($reason === 'account_suspended') {
        http_response_code(403);
        echo json_encode([
            'status' => 'error',
            'message' => 'This account is suspended. Withdrawals are unavailable.'
        ]);
        exit();
    }

    if ($reason === 'access_check_error' || $reason === 'database_error') {
        http_response_code(503);
        echo json_encode([
            'status' => 'error',
            'message' => 'Account security verification is temporarily unavailable.'
        ]);
        exit();
    }

    if ($reason === 'mfa_session_required') {
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => 'Please sign in again and complete authenticator verification.'
        ]);
        exit();
    }

    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'message' => 'Complete email verification and authenticator setup before using withdrawals.'
    ]);
    exit();
}


$amountInput = $inputData['amount'] ?? '';
$amount = is_scalar($amountInput) && is_numeric((string)$amountInput)
    ? (float)$amountInput : 0.0;
$commandID = trim($inputData['command_id'] ?? 'BusinessPayment');
$remarks = trim($inputData['remarks'] ?? 'Service Payout');
$occasion = trim($inputData['occasion'] ?? 'Bonus');

$allowedCommands = ['BusinessPayment', 'SalaryPayment', 'PromotionPayment'];
if (!in_array($commandID, $allowedCommands, true)) {
    $commandID = 'BusinessPayment';
}

$minWithdrawal = 500; 

if (!is_finite($amount) || abs($amount - round($amount)) > 0.00001) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Withdrawal amounts must be whole Kenyan shillings.']);
    exit();
}

if ($amount < $minWithdrawal) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'The minimum withdrawal amount must be at least KES ' . $minWithdrawal . '.'
    ]);
    exit();
}

// Manual withdrawals may be sent to any valid Kenyan M-Pesa number.
// If no destination is supplied (e.g. older API clients), retain the registered number.
$submittedRecipient = $inputData['recipient_phone'] ?? '';
if (!is_scalar($submittedRecipient)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Enter a valid Kenyan M-Pesa payout number.']);
    exit();
}

$recipientInput = trim((string)$submittedRecipient);
if ($recipientInput === '') {
    $recipientInput = (string)($userRes['phone_number'] ?? '');
}

$recipientPhone = preg_replace('/[^0-9]/', '', $recipientInput);

if (strlen($recipientPhone) === 10 && $recipientPhone[0] === '0') {
    $recipientPhone = '254' . substr($recipientPhone, 1);
} elseif (strlen($recipientPhone) === 9 && ($recipientPhone[0] === '7' || $recipientPhone[0] === '1')) {
    $recipientPhone = '254' . $recipientPhone;
}

if (!preg_match('/^254[71][0-9]{8}$/', $recipientPhone)) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'Enter a valid Kenyan M-Pesa number, such as 07XXXXXXXX or 01XXXXXXXX.'
    ]);
    exit();
}

$withdrawalFee = getTransactionFee($conn, 'b2c_withdrawal', $amount);
if ($withdrawalFee === null || !is_finite((float)$withdrawalFee) || (float)$withdrawalFee < 0) {
    error_log('AvenPay withdrawal stopped: no active fee tier matched amount KES ' . $amount);
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'The withdrawal fee schedule is temporarily unavailable. Please try again later.']);
    exit();
}
$withdrawalFee = (float)$withdrawalFee;
$totalDeduction = $amount + $withdrawalFee;

$currentBalance = floatval($userRes['b2c_wallet_balance'] ?? 0);
if ($currentBalance < $totalDeduction) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error', 
        'message' => 'Your B2C wallet balance is insufficient to complete this transaction. Total required is KES ' . number_format($totalDeduction, 0) . ' (Withdrawal Amount: KES ' . number_format($amount, 0) . ' plus Fee: KES ' . number_format($withdrawalFee, 0) . '). Your current balance is KES ' . number_format($currentBalance, 0) . '.'
    ]);
    exit();
}

// ---- Email OTP for dashboard withdrawals (enable with WITHDRAW_OTP=1 in avenpay.env) ----
if (isset($pinInput) && av_env('WITHDRAW_OTP', '0') === '1') {
    require_once __DIR__ . '/../../lib/otp.php';
    $otpInput = preg_replace('/\D/', '', (string)($inputData['otp'] ?? ''));
    $otpEmail = (string)($userRes['email'] ?? '');
    if ($otpInput === '') {
        if ($otpEmail === '' || !av_otp_issue($conn, (int)$user_id, $otpEmail, (string)($userRes['username'] ?? ''), (string)$amount, $recipientPhone)) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'We could not send your verification code. Please try again shortly.']);
            exit();
        }
        echo json_encode(['status' => 'otp_required', 'message' => 'We emailed a 6-digit code to ' . preg_replace('/(?<=.).(?=[^@]*@)/', '*', $otpEmail) . '. Enter it to confirm this withdrawal.']);
        exit();
    }
    $otpResult = av_otp_verify($conn, (int)$user_id, $otpInput, (string)$amount, $recipientPhone);
    if ($otpResult !== 'ok') {
        http_response_code(401);
        $msgs = ['bad' => 'That code is incorrect.', 'expired' => 'That code has expired. Start the withdrawal again.', 'locked' => 'Too many wrong codes. Start the withdrawal again.', 'none' => 'No active code. Start the withdrawal again.'];
        echo json_encode(['status' => 'error', 'message' => $msgs[$otpResult] ?? 'Verification failed.']);
        exit();
    }
}

$wallet_id = trim($userRes['wallet_id'] ?? '');

$idemInput = $normalizedHeaders['idempotency-key']
    ?? ($inputData['idempotency_key'] ?? '');
$idemKey = is_scalar($idemInput)
    ? substr(trim((string)$idemInput), 0, 64)
    : '';
$idemKey = $idemKey === '' ? null : $idemKey;

$timezone = new DateTimeZone('Africa/Nairobi');
$requestedAt = new DateTimeImmutable('now', $timezone);

try {
    $dueAt = av_withdrawal_calculate_due_at($conn, $requestedAt, 2);
} catch (Throwable $e) {
    error_log('AvenPay withdrawal schedule calculation failed: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'message' => 'Withdrawal scheduling is temporarily unavailable. Please try again later.'
    ]);
    exit();
}

$requestedAtSql = $requestedAt->format('Y-m-d H:i:s');
$dueAtSql = $dueAt->format('Y-m-d H:i:s');
$dayStart = $requestedAt->setTime(0, 0, 0)->format('Y-m-d H:i:s');
$dayEnd = $requestedAt->setTime(0, 0, 0)->modify('+1 day')->format('Y-m-d H:i:s');

$dailyLimit = (float) av_env('B2C_DAILY_LIMIT', 150000);
$pendingRef = 'PENDING-' . bin2hex(random_bytes(12));

try {
    $conn->begin_transaction();

    // Lock this customer's wallet row before checking balance or idempotency.
    $lock = $conn->prepare(
        "SELECT status, b2c_wallet_balance
         FROM users WHERE id = ? FOR UPDATE"
    );
    $lock->bind_param("i", $user_id);
    $lock->execute();
    $balRow = $lock->get_result()->fetch_assoc();
    $lock->close();

    if (!$balRow || strtolower(trim((string)$balRow['status'])) !== 'active') {
        throw new DomainException('ACCOUNT_INACTIVE');
    }

    // Return the original request if this idempotency key was already used.
    if ($idemKey !== null) {
        $existing = $conn->prepare(
            "SELECT wr.id, wr.due_at, wr.status, wr.amount,
                    wr.fee_amount, wr.total_deduction, m.conversation_id
             FROM withdrawal_requests wr
             INNER JOIN mpesa_b2c_transactions m
                ON m.id = wr.b2c_transaction_id
             WHERE wr.user_id = ? AND wr.idempotency_key = ?
             LIMIT 1"
        );
        $existing->bind_param("is", $user_id, $idemKey);
        $existing->execute();
        $previous = $existing->get_result()->fetch_assoc();
        $existing->close();

        if ($previous) {
            $conn->commit();
            echo json_encode([
                'status' => 'success',
                'duplicate' => true,
                'request_id' => (int)$previous['id'],
                'conversation_id' => $previous['conversation_id'],
                'request_status' => $previous['status'],
                'due_at' => $previous['due_at'],
                'amount' => (float)$previous['amount'],
                'fee' => (float)$previous['fee_amount'],
                'total_reserved' => (float)$previous['total_deduction'],
                'message' => 'This withdrawal request already exists. No additional funds were reserved.'
            ]);
            exit();
        }
    }

    if ((float)$balRow['b2c_wallet_balance'] < $totalDeduction) {
        throw new DomainException('INSUFFICIENT_BALANCE');
    }

    // Retain the existing daily-limit rule, using Nairobi day boundaries.
    if ($dailyLimit > 0) {
        $dl = $conn->prepare(
            "SELECT COALESCE(SUM(transaction_amount), 0) AS total
             FROM mpesa_b2c_transactions
             WHERE user_id = ? AND created_at >= ? AND created_at < ?
               AND result_code IN (0, 1000)"
        );
        $dl->bind_param("iss", $user_id, $dayStart, $dayEnd);
        $dl->execute();
        $todayTotal = (float)($dl->get_result()->fetch_assoc()['total'] ?? 0);
        $dl->close();

        if (($todayTotal + $amount) > $dailyLimit) {
            throw new DomainException('DAILY_LIMIT');
        }
    }

    // Create the linked pending transaction. It is NOT sent to Safaricom here.
    $ins = $conn->prepare(
        "INSERT INTO mpesa_b2c_transactions
         (user_id, wallet_id, conversation_id, transaction_amount,
          receiver_phone, command_id, result_code, result_desc,
          raw_response, created_at)
         VALUES (?, ?, ?, ?, ?, ?, 1000,
                 'Scheduled withdrawal - awaiting due date', '', ?)"
    );
    $ins->bind_param(
        "issdsss",
        $user_id,
        $wallet_id,
        $pendingRef,
        $amount,
        $recipientPhone,
        $commandID,
        $requestedAtSql
    );
    $ins->execute();
    $txId = (int)$conn->insert_id;
    $ins->close();

    // Save the exact fee snapshot and scheduled due date.
    $requestType = 'manual';
    $requestStatus = 'scheduled';
    $req = $conn->prepare(
        "INSERT INTO withdrawal_requests
         (user_id, b2c_transaction_id, request_type, status,
          amount, fee_amount, total_deduction, recipient_phone,
          idempotency_key, requested_at, due_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $req->bind_param(
        "iissdddssss",
        $user_id,
        $txId,
        $requestType,
        $requestStatus,
        $amount,
        $withdrawalFee,
        $totalDeduction,
        $recipientPhone,
        $idemKey,
        $requestedAtSql,
        $dueAtSql
    );
    $req->execute();
    $requestId = (int)$conn->insert_id;
    $req->close();

    // Reserve amount + fee in the same transaction as both records.
    $ledgerWhy = null;
    $reserved = av_wallet_apply(
        $conn,
        (int)$user_id,
        -$totalDeduction,
        'payout_reserve',
        'b2c_tx',
        (string)$txId,
        'Scheduled B2C withdrawal to ' . $recipientPhone,
        false,
        $ledgerWhy
    );

    if (!$reserved) {
        throw new RuntimeException('Wallet reservation failed: ' . (string)$ledgerWhy);
    }

    $tw = $conn->prepare(
        "UPDATE users
         SET total_b2c_withdrawn = total_b2c_withdrawn + ?
         WHERE id = ?"
    );
    $tw->bind_param("di", $amount, $user_id);
    $tw->execute();
    if ($tw->affected_rows !== 1) {
        $tw->close();
        throw new RuntimeException('Customer withdrawal total was not updated.');
    }
    $tw->close();

    $conn->commit();

} catch (DomainException $e) {
    $conn->rollback();
    $reason = $e->getMessage();

    if ($reason === 'ACCOUNT_INACTIVE') {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'This account is not active. Withdrawals are unavailable.']);
    } elseif ($reason === 'INSUFFICIENT_BALANCE') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Your available B2C wallet balance is insufficient for the withdrawal amount and fee.']);
    } elseif ($reason === 'DAILY_LIMIT') {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'Daily withdrawal limit of KES ' . number_format($dailyLimit, 0) . ' would be exceeded.'
        ]);
    } else {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'The withdrawal request could not be accepted.']);
    }
    exit();

} catch (Throwable $e) {
    $conn->rollback();
    error_log('AvenPay scheduled withdrawal creation failed: ' . $e->getMessage());

    if ((int)$e->getCode() === 1062 && $idemKey !== null) {
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'message' => 'A request with this idempotency key already exists. Check your withdrawal history.'
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Could not safely create the scheduled withdrawal. No payout was sent. Please try again or contact support.'
        ]);
    }
    exit();
}


/*
 * Queue the request-received email only after the wallet reservation and
 * withdrawal records have committed. Email failure must never reverse payout
 * scheduling or alter the wallet ledger.
 */
try {
    $notifyEmail = (string)($userRes['email'] ?? '');
    if (filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) {
        $queued = av_notify_lifecycle(
            $notifyEmail,
            (string)($userRes['username'] ?? 'AvenPay customer'),
            'AvenPay payout request scheduled',
            'Your payout request has been scheduled',
            'We received your M-Pesa payout request. The funds have been reserved, but the payout has not yet been sent. Processing is scheduled after two Kenyan working days, excluding weekends and recorded public holidays.',
            [
                'Payout amount' => 'KES ' . number_format($amount, 2),
                'Recipient number' => $recipientPhone,
                'Withdrawal fee' => 'KES ' . number_format($withdrawalFee, 2),
                'Total reserved' => 'KES ' . number_format($totalDeduction, 2),
                'Expected processing date' => $dueAt->format('D, d M Y H:i') . ' EAT',
                'Request reference' => (string)$requestId
            ],
            'default',
            'View payout history',
            'https://avenpay.co.ke/b2c/transactions.php',
            'withdrawal:' . $txId . ':scheduled'
        );
        if (!$queued) {
            error_log('AvenPay payout scheduled email could not be queued for transaction ' . $txId . '.');
        }
    }
} catch (Throwable $notificationError) {
    error_log('AvenPay payout scheduled notification failed: ' . get_class($notificationError));
}

// "success" preserves the existing frontend contract; it means scheduled,
// not paid and not submitted to Safaricom.
echo json_encode([
    'status' => 'success',
    'request_id' => $requestId,
    'conversation_id' => $pendingRef,
    'request_status' => 'scheduled',
    'requested_at' => $requestedAtSql,
    'due_at' => $dueAtSql,
    'amount' => $amount,
    'fee' => $withdrawalFee,
    'total_reserved' => $totalDeduction,
    'message' => 'Your withdrawal request has been scheduled. KES ' .
        number_format($totalDeduction, 2) .
        ' including the fee has been reserved. It becomes eligible for processing after two working days, excluding weekends and recorded Kenyan public holidays.'
]);
exit();
