<?php
// AvenPay B2B result callback: authenticate, durably store, then process.
require_once __DIR__ . '/../../lib/callback_auth.php';
av_require_callback_token('b2b_result');

require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../database_config/db.php';
require_once __DIR__ . '/b2b_callback_processor.php';

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
av_log('b2b_results.log', $raw);

$data = json_decode($raw, true);
$res = is_array($data) ? ($data['Result'] ?? null) : null;

if (!is_array($res)) {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Invalid result payload']);
    exit;
}

$conv = trim((string)($res['ConversationID'] ?? ''));
$orig = trim((string)($res['OriginatorConversationID'] ?? ''));
$code = $res['ResultCode'] ?? null;

if (!(is_int($code) || (is_string($code) && preg_match('/^\d+$/', $code)))) {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Invalid result code']);
    exit;
}

if ($conv === '' && $orig === '') {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Missing conversation identifier']);
    exit;
}

$hash = hash('sha256', $raw);
$inboxId = 0;

try {
    $stmt = $conn->prepare(
        "INSERT INTO mpesa_b2b_callback_inbox
            (callback_hash, conversation_id, originator_conversation_id,
             result_code, raw_payload)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare callback inbox insert.');
    }

    $resultCode = (int)$code;
    $stmt->bind_param('sssis', $hash, $conv, $orig, $resultCode, $raw);

    if (!$stmt->execute()) {
        throw new RuntimeException('Could not save callback inbox record.');
    }

    $inboxId = (int)$conn->insert_id;
    $stmt->close();

    if ($inboxId <= 0) {
        $lookup = $conn->prepare(
            "SELECT id FROM mpesa_b2b_callback_inbox WHERE callback_hash = ? LIMIT 1"
        );
        if (!$lookup) {
            throw new RuntimeException('Could not prepare callback duplicate lookup.');
        }

        $lookup->bind_param('s', $hash);
        $lookup->execute();
        $row = $lookup->get_result()->fetch_assoc();
        $lookup->close();

        $inboxId = (int)($row['id'] ?? 0);
    }

    if ($inboxId <= 0) {
        throw new RuntimeException('Callback inbox record ID was not obtained.');
    }

    av_b2b_process_callback($conn, $inboxId);

    // A pending status means identifiers have not arrived in the transaction
    // record yet. The inbox retains the callback for later processing.
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
} catch (Throwable $e) {
    error_log('AvenPay B2B callback intake failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Retry']);
}
