<?php
require_once __DIR__ . '/../lib/logger.php';
// check_status.php
// Consolidated Core Processing Engine (Handles AJAX Polls, Inbound Webhooks & Real-Time UI Updates)

error_reporting(E_ALL);
ini_set('display_errors', 0);

$dbPath = __DIR__ . '/../database_config/db.php';
if (is_file($dbPath)) {
    require_once $dbPath;
} else {
    file_put_contents(av_log_path('callback_errors.log'), "[" . date('Y-m-d H:i:s') . "] Core Configuration Error: database_config/db.php missing" . PHP_EOL, FILE_APPEND);
    http_response_code(500);
    exit("Core engine configuration missing.");
}

if (!isset($conn) || $conn->connect_error) {
    file_put_contents(av_log_path('callback_errors.log'), "[" . date('Y-m-d H:i:s') . "] DB Connection Missing or Failed" . PHP_EOL, FILE_APPEND);
    http_response_code(500);
    exit("Core engine database offline.");
}

require_once __DIR__ . '/../lib/mpesa_finalizer.php';


// --- CORS HEADERS (Allow requests from your external frontend domain) ---
header("Access-Control-Allow-Origin: *"); // Or replace '*' with 'https://yourdomain.com'
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// Handle browser preflight OPTIONS requests immediately
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// =========================================================================
// ROUTE A: FRONTEND UI REAL-TIME EVENT ENGINE (?mode=live)
// =========================================================================
if (isset($_GET['mode']) && $_GET['mode'] === 'live') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header("Access-Control-Allow-Origin: *");
    
    if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }
    @ini_set('zlib.output_compression', '0');

    while (true) {
        if (connection_status() !== CONNECTION_NORMAL || connection_aborted()) {
            $conn->close();
            exit;
        }

        $query = "SELECT * FROM mpesa_stream_queue WHERE stream_status = 'pending' ORDER BY queue_id ASC LIMIT 5";
        $result = $conn->query($query);

        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $txId = (int)$row['transaction_id'];
                $chkQuery = $conn->query("SELECT checkout_request_id FROM mpesa_transactions WHERE id = $txId LIMIT 1");
                $chkRow = $chkQuery ? $chkQuery->fetch_assoc() : null;
                $checkoutId = $chkRow['checkout_request_id'] ?? '';

                $payload = [
                    'id'          => $txId,
                    'checkout_id' => $checkoutId,
                    'mpesa_code'  => !empty($row['mpesa_code']) ? $row['mpesa_code'] : 'N/A',
                    'phone'       => $row['phone'],
                    'amount'      => $row['amount'],
                    'status'      => $row['tx_status']
                ];

                echo "data: " . json_encode($payload) . "\n\n";
                
                $updateId = (int)$row['queue_id'];
                $conn->query("UPDATE mpesa_stream_queue SET stream_status = 'sent' WHERE queue_id = $updateId");
            }
            if (function_exists('ob_flush')) { @ob_flush(); }
            @flush();
        }
        sleep(1); 
    }
    exit;
}

// =========================================================================
// ROUTE B: INBOUND SAFARICOM STK CALLBACK PROCESSING (RAW POST PAYLOAD)
// =========================================================================
$callbackJSON = file_get_contents('php://input');
if (is_string($callbackJSON) && trim($callbackJSON) !== '') {
    file_put_contents(
        av_log_path('callback_debug.log'),
        "[" . date('Y-m-d H:i:s') . "] " . $callbackJSON . PHP_EOL,
        FILE_APPEND
    );

    $callbackData = json_decode($callbackJSON, true);
    $callback = $callbackData['Body']['stkCallback'] ?? null;

    if (!is_array($callback)) {
        http_response_code(400);
        echo json_encode(["ResultDesc" => "Invalid callback payload", "ResultCode" => "1"]);
        exit;
    }

    $checkoutID = trim((string)($callback['CheckoutRequestID'] ?? ''));
    $resultCode = filter_var($callback['ResultCode'] ?? null, FILTER_VALIDATE_INT);
    $merchantID = isset($callback['MerchantRequestID'])
        ? (string)$callback['MerchantRequestID']
        : null;
    $resultDesc = trim((string)($callback['ResultDesc'] ?? 'Transaction failed or returned an unknown error.'));

    if ($checkoutID === '' || $resultCode === false || $resultCode === null) {
        http_response_code(400);
        echo json_encode(["ResultDesc" => "Callback is missing transaction details", "ResultCode" => "1"]);
        exit;
    }

    $receipt = $resultDesc;
    if ((int)$resultCode === 0) {
        $receipt = '';
        foreach (($callback['CallbackMetadata']['Item'] ?? []) as $item) {
            if (($item['Name'] ?? '') === 'MpesaReceiptNumber') {
                $receipt = trim((string)($item['Value'] ?? ''));
                break;
            }
        }
    }

    try {
        $finalized = av_finalize_mpesa_transaction(
            $conn,
            $checkoutID,
            (int)$resultCode,
            $receipt,
            $merchantID
        );

        http_response_code(200);
        echo json_encode([
            "ResultCode" => 0,
            "ResultDesc" => !empty($finalized['already_processed'])
                ? "Already processed"
                : "Accepted"
        ]);
    } catch (Throwable $e) {
        file_put_contents(
            av_log_path('callback_errors.log'),
            "[" . date('Y-m-d H:i:s') . "] Shared finalizer error: " . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
        http_response_code(500);
        echo json_encode([
            "ResultCode" => 1,
            "ResultDesc" => "Transaction could not be finalized. Please retry."
        ]);
    }

    $conn->close();
    exit;
}

// =========================================================================
// WEBHOOK DISPATCHER HELPER FUNCTION
// =========================================================================
function dispatchWebhook($conn, $tx_id, $settlement_id, $checkoutID, $receipt, $amount, $phone, $resultCode, $status) {
    if ($settlement_id <= 0) return;

    $query = $conn->prepare("SELECT callback_url FROM settlements WHERE id = ? AND is_active = 1 AND (expiry_date IS NULL OR expiry_date > NOW()) LIMIT 1");
    $query->bind_param("i", $settlement_id);
    $query->execute();
    $url = trim($query->get_result()->fetch_assoc()['callback_url'] ?? '');
    $query->close();

    if (!empty($url) && filter_var($url, FILTER_VALIDATE_URL)) {
        $payloadData = [
            "checkout_id"   => $checkoutID,
            "status"        => $status,
            "mpesa_receipt" => $receipt,
            "amount"        => (float)$amount,
            "phone"         => (string)$phone,
            "result_code"   => (int)$resultCode
        ];

        $payload_json = json_encode($payloadData);
        
        $stmt = $conn->prepare("INSERT INTO webhook_queue (transaction_id, webhook_url, payload, status) VALUES (?, ?, ?, 'PENDING')");
        $stmt->bind_param("iss", $tx_id, $url, $payload_json);
        $stmt->execute();
        $q_id = $stmt->insert_id;
        $stmt->close();

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload_json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $newStatus = ($code >= 200 && $code < 300) ? 'SENT' : 'FAILED';
        $update = $conn->prepare("UPDATE webhook_queue SET status = ? WHERE id = ?");
        $update->bind_param("si", $newStatus, $q_id);
        $update->execute();
        $update->close();
    }
}

// =========================================================================
// ROUTE C: FRONTEND AJAX STATUS POLL (?check_status=...)
// =========================================================================
if (isset($_GET['check_status'])) {
    header('Content-Type: application/json');
    
    $checkoutID = $conn->real_escape_string($_GET['check_status']);
    
    $query = $conn->query("SELECT t.id, t.status, t.mpesa_receipt_number, t.amount, t.result_code, t.user_id, t.settlement_id FROM mpesa_transactions t WHERE t.checkout_request_id = '$checkoutID'");
    $data = $query->fetch_assoc();

    if ($data) {
        $apiResponse = [
            "checkout_id"   => $checkoutID,
            "status"        => $data['status'],
            "success"       => ($data['status'] === 'SUCCESS'),
            "state"         => strtolower($data['status']),
            "mpesa_receipt" => (!empty($data['mpesa_receipt_number']) && $data['mpesa_receipt_number'] !== 'SUCCESS') 
                                ? $data['mpesa_receipt_number'] 
                                : 'N/A',
            "amount"        => (float)$data['amount']
        ];

        if (isset($data['result_code'])) {
            $apiResponse['result_code'] = (int)$data['result_code'];
        }
        if ($data['status'] === 'FAILED') {
            $apiResponse['mpesa_code'] = $data['mpesa_receipt_number'];
        }

        echo json_encode($apiResponse);
    } else {
        echo json_encode(["status" => "error", "message" => "Transaction not found"]);
    }
    exit;
}

header('Content-Type: application/json');
echo json_encode(["status" => "active"]);
exit;
?>