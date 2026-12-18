<?php
declare(strict_types=1);

// B2C queue-timeout callback: authenticate, durably store, then process.
// A timeout is not proof of failure; the processor never releases the reserve.
require_once __DIR__ . '/../../lib/callback_auth.php';
av_require_callback_token('b2c_timeout');

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');

require_once __DIR__ . '/../../database_config/db.php';
require_once __DIR__ . '/../../lib/b2c_callback_intake.php';
require_once __DIR__ . '/../../lib/b2c_callback_processor.php';

$rawPayload = file_get_contents('php://input', false, null, 0, 262145);
if (!is_string($rawPayload)) {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Invalid callback body']);
    exit;
}

try {
    $inboxId = av_b2c_store_callback($conn, 'timeout', $rawPayload);
    $status = av_b2c_process_callback($conn, $inboxId);

    // A durable timeout is acknowledged; the reservation remains held while
    // AvenPay waits for the final result callback or manual reconciliation.
    http_response_code(200);
    echo json_encode([
        'ResultCode' => 0,
        'ResultDesc' => 'Accepted',
        'ProcessingStatus' => $status
    ]);
} catch (LengthException $e) {
    http_response_code(413);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Callback payload too large']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Invalid callback payload']);
} catch (Throwable $e) {
    error_log('AvenPay B2C timeout callback intake failed: ' . get_class($e));
    http_response_code(500);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Retry']);
}
