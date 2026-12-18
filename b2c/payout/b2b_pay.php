<?php
require_once __DIR__ . '/../../lib/ledger.php';
require_once __DIR__ . '/b2b_callback_processor.php';
require_once __DIR__ . '/../../lib/callback_auth.php';
require_once __DIR__ . '/../../database_config/env.php';
require_once __DIR__ . '/../../lib/daraja_environment.php';
// b2c/payout/b2b_pay.php  - merchant B2B: pay a Paybill or Till from the B2C wallet
session_start(); // <-- Added session_start() to allow session authentication from fetch requests

$dbPath = $_SERVER['DOCUMENT_ROOT'] . '/database_config/db.php';
if (!file_exists($dbPath)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'The database configuration file is missing. Please contact support.']);
    exit();
}
require_once $dbPath;
require_once __DIR__ . '/../../lib/security.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { av_rate_limit_or_die('b2b_pay', 20, 60); }

require_once __DIR__ . '/../../lib/secure_vault.php';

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

// Atomically claim a still-pending reservation and give the money back (safe against double refunds).
function av_release_reservation($conn, $txId, $userId, $amount, $totalDeduction, $code, $desc, $raw) {
    $conn->begin_transaction();
    try {
        $claim = $conn->prepare("UPDATE mpesa_b2b_transactions SET result_code = ?, result_desc = ?, raw_response = ?, completed_at = NOW() WHERE id = ? AND result_code = 1000");
        $claim->bind_param("issi", $code, $desc, $raw, $txId);
        $claim->execute();
        $claimed = $claim->affected_rows > 0;
        $claim->close();
        if ($claimed) {
            $refundWhy = null;
            $refundApplied = av_wallet_apply($conn, (int)$userId, (float)$totalDeduction, 'payout_release', 'b2b_tx', (string)$txId, 'Payout not completed: ' . substr((string)$desc, 0, 120), false, $refundWhy);
            if (!$refundApplied) {
                throw new RuntimeException('B2B reservation refund was not applied: ' . ($refundWhy ?? 'unknown'));
            }
            $ref = $conn->prepare("UPDATE users SET total_b2c_withdrawn = GREATEST(0, total_b2c_withdrawn - ?) WHERE id = ?");
            $ref->bind_param("di", $amount, $userId);
            $ref->execute();
            $ref->close();
        }
        $conn->commit();
        return $claimed;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('AvenPay release_reservation failed tx ' . $txId . ': ' . $e->getMessage());
        return false;
    }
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

if (!empty($apiWalletId) && !empty($apiSecurityKey)) {
    // API / cURL Mode: Authenticate using Wallet ID and Security Credential API Key
    $stmt = $conn->prepare("SELECT id, username, wallet_id, b2c_wallet_balance, b2c_withdrawal_pin, b2c_security_credential, use_custom_mpesa FROM users WHERE wallet_id = ? LIMIT 1");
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
    if (empty($storedCredential) || (hash_equals($storedCredential, $apiSecurityKey) === false && $storedCredential !== $apiSecurityKey)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Access denied. The security credential or API key is incorrect.']);
        exit();
    }

    $user_id = $userRes['id'];
    $isApiAuth = true;

} elseif (isset($_SESSION['user_id'])) {
    // Dashboard Web Session Mode
    $user_id = $_SESSION['user_id'];
    $uStmt = $conn->prepare("SELECT id, username, email, wallet_id, b2c_wallet_balance, b2c_withdrawal_pin, use_custom_mpesa FROM users WHERE id = ? LIMIT 1");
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

$recipientPhoneInput = trim($inputData['party_b'] ?? $inputData['paybill'] ?? $inputData['till'] ?? '');
$amount = floatval($inputData['amount'] ?? 0);
$commandID = trim($inputData['command_id'] ?? 'BusinessPayBill');
$remarks = trim($inputData['remarks'] ?? 'Business payment');
$occasion = '';
$accountReference = trim((string)($inputData['account_reference'] ?? $inputData['account'] ?? ''));

if (!in_array($commandID, ['BusinessPayBill', 'BusinessBuyGoods'], true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => "command_id must be 'BusinessPayBill' or 'BusinessBuyGoods'."]);
    exit();
}

$minWithdrawal = $isApiAuth ? 10 : 1; 

if (empty($recipientPhoneInput) || $amount < $minWithdrawal) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error', 
        'message' => 'Please check the Paybill/Till number. Also, please note that the minimum payment amount must be at least KES ' . $minWithdrawal . '.'
    ]);
    exit();
}

if (!is_finite($amount) || floor($amount) != $amount) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'B2B payment amounts must be whole Kenyan shillings (no cents).']);
    exit();
}

$recipientPhone = preg_replace('/[^0-9]/', '', $recipientPhoneInput); // holds PartyB (Paybill/Till number)
if (!preg_match('/^[0-9]{5,7}$/', $recipientPhone)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Enter a valid Paybill or Till number (5 to 7 digits).']);
    exit();
}
if ($commandID === 'BusinessPayBill' && ($accountReference === '' || strlen($accountReference) > 20)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'An account reference (max 20 characters) is required when paying a Paybill.']);
    exit();
}
$accountReference = ($commandID === 'BusinessPayBill') ? $accountReference : 'N/A';
$receiverType = ($commandID === 'BusinessBuyGoods') ? '2' : '4'; // 2 = Till, 4 = Paybill

$withdrawalFee = getTransactionFee($conn, 'b2b_payment', $amount);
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

// ---- Idempotency: the same key never pays out twice ----
$idemKey = substr(trim($normalizedHeaders['idempotency-key'] ?? ($inputData['idempotency_key'] ?? '')), 0, 64);
$hasIdem = av_has_column($conn, 'mpesa_b2b_transactions', 'idempotency_key');
if ($hasIdem && $idemKey !== '') {
    $ik = $conn->prepare("SELECT conversation_id, result_code, result_desc, mpesa_receipt FROM mpesa_b2b_transactions WHERE user_id = ? AND idempotency_key = ? LIMIT 1");
    if (!$ik) {
        http_response_code(500);
        exit(json_encode(['status' => 'error', 'message' => 'Could not check the previous payment request.']));
    }

    try {
        if (!$ik->bind_param("is", $user_id, $idemKey)) {
            throw new RuntimeException('Could not bind idempotency lookup parameters.');
        }
        if (!$ik->execute()) {
            throw new RuntimeException('Idempotency lookup execution failed: ' . $ik->error);
        }

        $ikResult = $ik->get_result();
        if (!$ikResult) {
            throw new RuntimeException('Could not retrieve idempotency lookup result: ' . $ik->error);
        }

        $prev = $ikResult->fetch_assoc();
        $ikResult->free();
        $ik->close();
    } catch (Throwable $e) {
        error_log('AvenPay B2B idempotency lookup failed: ' . $e->getMessage());
        $ik->close();
        http_response_code(500);
        exit(json_encode([
            'status' => 'error',
            'message' => 'Could not verify the previous payment request. Please retry safely with the same idempotency key.'
        ]));
    }

    if ($prev) {
        $previousCode = (int)$prev['result_code'];
        $previousConversation = (strpos((string)$prev['conversation_id'], 'PENDING-') === 0)
            ? null : $prev['conversation_id'];

        if ($previousCode === 0) {
            echo json_encode([
                'status' => 'success',
                'duplicate' => true,
                'conversation_id' => $previousConversation,
                'receipt' => $prev['mpesa_receipt'],
                'message' => 'This request was already completed. No new payout was made.'
            ]);
        } elseif ($previousCode === 1000) {
            http_response_code(202);
            echo json_encode([
                'status' => 'pending',
                'duplicate' => true,
                'conversation_id' => $previousConversation,
                'message' => 'This request is already being processed. No new payout was made. Check its status before taking further action.'
            ]);
        } else {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'duplicate' => true,
                'conversation_id' => $previousConversation,
                'message' => 'This previous payment request failed. No new payout was made. ' . (string)$prev['result_desc']
            ]);
        }
        exit();
    }
}

// ---- Daily withdrawal limit ----
$dailyLimit = (float) av_env('B2C_DAILY_LIMIT', 150000);
if ($dailyLimit > 0) {
    $dl = $conn->prepare("SELECT COALESCE(SUM(transaction_amount), 0) AS total FROM mpesa_b2b_transactions WHERE user_id = ? AND DATE(created_at) = CURDATE() AND result_code IN (0, 1000)");
    if (!$dl) {
        error_log('AvenPay B2B daily limit prepare failed: ' . $conn->error);
        http_response_code(500);
        exit(json_encode(['status' => 'error', 'message' => 'Could not verify the daily payout limit.']));
    }
    $dl->bind_param("i", $user_id);
    if (!$dl->execute()) {
        error_log('AvenPay B2B daily limit execution failed: ' . $dl->error);
        $dl->close();
        http_response_code(500);
        exit(json_encode(['status' => 'error', 'message' => 'Could not verify the daily payout limit.']));
    }
    $todayTotal = (float) ($dl->get_result()->fetch_assoc()['total'] ?? 0);
    $dl->close();
    if (($todayTotal + $amount) > $dailyLimit) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Daily withdrawal limit of KES ' . number_format($dailyLimit, 0) . ' would be exceeded.']);
        exit();
    }
}

$wallet_id = trim($userRes['wallet_id'] ?? '');

// Fetch B2C Configuration dynamically from daraja_b2c_settings
$b2cQuery = $conn->prepare("SELECT shortcode, initiator_name, consumer_key, consumer_secret, initiator_password FROM daraja_b2c_settings ORDER BY id ASC LIMIT 1");
$b2cQuery->execute();
$b2cConfig = $b2cQuery->get_result()->fetch_assoc();
$b2cQuery->close();

if (!$b2cConfig) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'No B2C configuration settings were found in daraja_b2c_settings.']);
    exit();
}

$shortcode = trim($b2cConfig['shortcode']);
$initiatorName = trim($b2cConfig['initiator_name']);
$consumerKey = trim($b2cConfig['consumer_key']);
$consumerSecret = trim($b2cConfig['consumer_secret']);
$plainInitiatorPassword = trim($b2cConfig['initiator_password']);

// consumer_key is plaintext; consumer_secret and initiator_password are encrypted.
$consumerSecret = SecureVault::decrypt($consumerSecret);
$plainInitiatorPassword = SecureVault::decrypt($plainInitiatorPassword);
if ($consumerSecret === false || $consumerSecret === '' || $plainInitiatorPassword === false || $plainInitiatorPassword === '') {
    error_log('AvenPay B2C payout stopped: stored Daraja secrets could not be decrypted with VAULT_KEY.');
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'B2C credentials need to be saved again in the admin B2C settings before payouts can run.']);
    exit();
}

if (empty($consumerKey) || empty($consumerSecret) || empty($initiatorName) || empty($shortcode)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'The payment gateway configuration in daraja_b2c_settings is incomplete.']);
    exit();
}

$configuredCertificate = trim((string) av_env('DARAJA_B2C_CERT_PATH'));
if (av_daraja_environment() === 'sandbox' && ($configuredCertificate === '' || !is_readable($configuredCertificate))) {
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'B2C sandbox certificate is not configured. Set DARAJA_B2C_CERT_PATH to a readable Safaricom sandbox certificate file outside the public web root.']);
    exit();
}
$certificatePath = $configuredCertificate !== '' ? $configuredCertificate : __DIR__ . '/ProductionCertificate.cer';

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
$domainName = $_SERVER['HTTP_HOST'] ?? 'yourdomain.com';
$baseUrl = $protocol . $domainName;

$config = [
    'env' => av_daraja_environment(),
    'consumer_key' => $consumerKey,
    'consumer_secret' => $consumerSecret,
    'short_code' => $shortcode,
    'initiator_name' => $initiatorName,
    'initiator_password' => $plainInitiatorPassword,
    'cert_path' => $certificatePath,
    'base_url' => av_daraja_base_url(),
    'token_url' => av_daraja_oauth_url(),
    'b2c_url' => av_daraja_endpoint('mpesa/b2b/v1/paymentrequest'),
    'result_url' => av_callback_url('/b2c/payout/b2b_result.php', 'b2b_result'),
    'timeout_url' => av_callback_url('/b2c/payout/b2b_timeout.php', 'b2b_timeout'),
];

require_once __DIR__ . '/token.php';
require_once __DIR__ . '/encrypt.php';

$accessToken = getAccessToken($config);
if (empty($accessToken)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Failed to connect to the payment provider. Please try again shortly.']);
    exit();
}

$securityCredential = generateSecurityCredential($config['initiator_password'], $config['cert_path']);

$payload = [
    'Initiator'              => $config['initiator_name'],
    'SecurityCredential'     => $securityCredential,
    'CommandID'              => $commandID,
    'SenderIdentifierType'   => '4',
    'RecieverIdentifierType' => $receiverType,
    'Amount'                 => (int)$amount,
    'PartyA'                 => $config['short_code'],
    'PartyB'                 => $recipientPhone,
    'AccountReference'       => $accountReference,
    'Remarks'                => substr($remarks, 0, 100),
    'QueueTimeOutURL'        => $config['timeout_url'],
    'ResultURL'              => $config['result_url'],
];

// ---- RESERVE FUNDS FIRST (row-locked), THEN CALL SAFARICOM ----
$txId = null;
$pendingRef = 'PENDING-' . bin2hex(random_bytes(12));
$conn->begin_transaction();
try {
    $lock = $conn->prepare("SELECT b2c_wallet_balance FROM users WHERE id = ? FOR UPDATE");
    $lock->bind_param("i", $user_id);
    $lock->execute();
    $balRow = $lock->get_result()->fetch_assoc();
    $lock->close();

    if (!$balRow || floatval($balRow['b2c_wallet_balance']) < $totalDeduction) {
        $conn->rollback();
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Your B2C wallet balance is insufficient to complete this transaction.']);
        exit();
    }

    if ($hasIdem && $idemKey !== '') {
        $ins = $conn->prepare("INSERT INTO mpesa_b2b_transactions (user_id, wallet_id, conversation_id, transaction_amount, fee_amount, party_b, command_id, account_reference, result_code, result_desc, raw_response, idempotency_key, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1000, 'Reserved - awaiting provider', '', ?, NOW())");
        $ins->bind_param("issddssss", $user_id, $wallet_id, $pendingRef, $amount, $withdrawalFee, $recipientPhone, $commandID, $accountReference, $idemKey);
    } else {
        $ins = $conn->prepare("INSERT INTO mpesa_b2b_transactions (user_id, wallet_id, conversation_id, transaction_amount, fee_amount, party_b, command_id, account_reference, result_code, result_desc, raw_response, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1000, 'Reserved - awaiting provider', '', NOW())");
        $ins->bind_param("issddsss", $user_id, $wallet_id, $pendingRef, $amount, $withdrawalFee, $recipientPhone, $commandID, $accountReference);
    }
    $ins->execute();
    $txId = $conn->insert_id;
    $ins->close();

    // Ledger-backed debit (amount + fee). Unique per payout, so it can never be debited twice.
    if (!av_wallet_apply($conn, (int)$user_id, -$totalDeduction, 'payout_reserve', 'b2b_tx', (string)$txId, 'B2B payment to ' . $recipientPhone, false)) {
        $conn->rollback();
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Your B2C wallet balance is insufficient to complete this transaction.']);
        exit();
    }
    $tw = $conn->prepare("UPDATE users SET total_b2c_withdrawn = total_b2c_withdrawn + ? WHERE id = ?");
    $tw->bind_param("di", $amount, $user_id);
    $tw->execute();
    $tw->close();
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('AvenPay payout reservation failed: ' . $e->getMessage());
    if ((int) $e->getCode() === 1062) {
        http_response_code(409);
        echo json_encode(['status' => 'error', 'message' => 'A request with this Idempotency-Key is already being processed.']);
    } else {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Could not reserve funds for this payout. Please try again.']);
    }
    exit();
}

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $config['b2c_url']);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Authorization: Bearer ' . trim($accessToken),
    'Content-Type: application/json'
]);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if (curl_errno($ch)) {
    $curlErrno = curl_errno($ch);
    curl_close($ch);
    // Errors that happen BEFORE the request leaves our server are safe to refund immediately.
    // Anything else (e.g. timeout) is ambiguous: keep funds reserved; the result/timeout callbacks or a manual review settle it.
    if (in_array($curlErrno, [6, 7, 35, 58, 60], true)) {
        $released = av_release_reservation($conn, $txId, $user_id, $amount, $totalDeduction, 9001, 'Connection to provider failed before sending', '');
        if (!$released) {
            error_log('AvenPay B2B reservation release needs review for tx ' . $txId);
            http_response_code(202);
            echo json_encode(['status' => 'pending', 'message' => 'We could not confirm the final status of this payout. Please do not retry yet; contact support if the status does not update.']);
        } else {
            http_response_code(502);
            echo json_encode(['status' => 'error', 'message' => 'Could not reach the payment provider. Your reserved funds have been returned.']);
        }
    } else {
        error_log('AvenPay payout ambiguous network error (curl ' . $curlErrno . ') tx ' . $txId);
        http_response_code(202);
        echo json_encode(['status' => 'pending', 'message' => 'Your payout is being processed. Check your transactions for the final status.']);
    }
    exit();
}
curl_close($ch);

$resData = json_decode($response, true);
$conversationID = !empty($resData['ConversationID']) ? trim($resData['ConversationID']) : null;
$originatorConversationID = !empty($resData['OriginatorConversationID']) ? trim($resData['OriginatorConversationID']) : null;
$responseCode = isset($resData['ResponseCode']) ? (int)$resData['ResponseCode'] : 1;
$desc = $resData['ResponseDescription'] ?? $resData['errorMessage'] ?? 'Processing';

if ($httpCode === 200 && $responseCode === 0) {
    if (!$conversationID && !$originatorConversationID) {
        error_log('AvenPay B2B accepted response missing conversation identifiers for tx ' . $txId);
        $saveOk = false;
    } else {
        $saveOk = false;
        try {
            $upd = $conn->prepare("UPDATE mpesa_b2b_transactions SET conversation_id = ?, originator_conversation_id = ?, result_desc = ?, raw_response = ? WHERE id = ? AND result_code = 1000");
            if ($upd) {
                $convSave = $conversationID ?: $pendingRef;
                $upd->bind_param("ssssi", $convSave, $originatorConversationID, $desc, $response, $txId);
                $saveOk = $upd->execute() && $upd->affected_rows > 0;
                $upd->close();
            }
        } catch (Throwable $e) {
            error_log('AvenPay B2B accepted response save failed for tx ' . $txId . ': ' . $e->getMessage());
        }
    }

    if ($saveOk) {
        try {
            av_b2b_process_pending_for_transaction($conn, $txId);
        } catch (Throwable $e) {
            error_log('AvenPay B2B pending callback processing failed for tx ' . $txId . ': ' . $e->getMessage());
        }

        // Read the final state after any early callback has been processed.
        try {
            $statusCheck = $conn->prepare(
                "SELECT result_code, conversation_id, mpesa_receipt
                 FROM mpesa_b2b_transactions WHERE id = ? LIMIT 1"
            );

            if ($statusCheck) {
                $statusCheck->bind_param("i", $txId);
                $statusCheck->execute();
                $latest = $statusCheck->get_result()->fetch_assoc();
                $statusCheck->close();

                if ($latest && (int)$latest['result_code'] === 0) {
                    echo json_encode([
                        'status' => 'success',
                        'conversation_id' => $latest['conversation_id'],
                        'receipt' => $latest['mpesa_receipt'],
                        'message' => 'Business payment completed successfully.'
                    ]);
                    exit();
                }

                if ($latest && (int)$latest['result_code'] !== 1000) {
                    http_response_code(400);
                    echo json_encode([
                        'status' => 'error',
                        'message' => 'The provider reported that this payment failed. Your reserved funds have been returned.'
                    ]);
                    exit();
                }
            }
        } catch (Throwable $e) {
            error_log('AvenPay B2B final status lookup failed for tx ' . $txId . ': ' . $e->getMessage());
        }
    }

    if (!$saveOk) {
        $current = null;
        try {
            $check = $conn->prepare("SELECT result_code, conversation_id, mpesa_receipt FROM mpesa_b2b_transactions WHERE id = ? LIMIT 1");
            if ($check) {
                $check->bind_param("i", $txId);
                $check->execute();
                $current = $check->get_result()->fetch_assoc();
                $check->close();
            }
        } catch (Throwable $e) {
            error_log('AvenPay B2B reconciliation lookup failed for tx ' . $txId . ': ' . $e->getMessage());
        }

        if ($current && (int)$current['result_code'] === 0) {
            echo json_encode([
                'status' => 'success',
                'conversation_id' => $current['conversation_id'],
                'receipt' => $current['mpesa_receipt'],
                'message' => 'Business payment completed successfully.'
            ]);
        } elseif ($current && (int)$current['result_code'] !== 1000) {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => 'The provider reported that this payment failed. The reserved funds have been returned.'
            ]);
        } else {
            error_log('AvenPay B2B payment still requires reconciliation for tx ' . $txId);
            http_response_code(202);
            echo json_encode([
                'status' => 'pending',
                'message' => 'The provider accepted the payment, but its final status could not be confirmed. Your funds remain reserved. Please do not retry; contact support if the status does not update.'
            ]);
        }
    } else {
        http_response_code(202);
        echo json_encode([
            'status' => 'pending',
            'conversation_id' => $conversationID,
            'message' => 'Your payout request has been accepted for processing. KES ' . number_format($totalDeduction, 0) . ' remains reserved. Payment is not yet confirmed. Please do not retry while awaiting the final M-Pesa result.'
        ]);
    }
} else {
    $errMsg = $resData['errorMessage'] ?? $resData['ResponseDescription'] ?? 'The disbursement request could not be completed at this time.';
    $released = av_release_reservation($conn, $txId, $user_id, $amount, $totalDeduction, 9002, $errMsg, (string) $response);
    if (!$released) {
        error_log('AvenPay B2B provider rejection refund needs review for tx ' . $txId);
        http_response_code(202);
        echo json_encode(['status' => 'pending', 'message' => 'The provider response was received, but we could not confirm the wallet refund. Please do not retry; contact support if the status does not update.']);
    } else {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => $errMsg . ' Your reserved funds have been returned.']);
    }
}
exit();
