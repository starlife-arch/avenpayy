<?php
// b2c/payout/b2b_timeout.php - Daraja B2B queue-timeout callback. Does NOT refund (the payment may still complete).
require_once __DIR__ . '/../../lib/callback_auth.php';
av_require_callback_token('b2b_timeout');
require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../database_config/db.php';
header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
av_log('b2b_results.log', 'TIMEOUT ' . $raw);
$data = json_decode($raw, true);
$res = is_array($data) ? ($data['Result'] ?? null) : null;

if (is_array($res)) {
    $conv = trim((string)($res['ConversationID'] ?? ''));
    $orig = trim((string)($res['OriginatorConversationID'] ?? ''));
    $note = 'Queue timeout received - awaiting final result from M-Pesa';

    if ($conv !== '' || $orig !== '') {
        try {
            if ($conv !== '' && $orig !== '') {
                $st = $conn->prepare(
                    "UPDATE mpesa_b2b_transactions
                     SET result_desc = ?
                     WHERE (conversation_id = ? OR originator_conversation_id = ?)
                       AND result_code = 1000"
                );
                $st->bind_param("sss", $note, $conv, $orig);
            } elseif ($conv !== '') {
                $st = $conn->prepare(
                    "UPDATE mpesa_b2b_transactions
                     SET result_desc = ?
                     WHERE conversation_id = ? AND result_code = 1000"
                );
                $st->bind_param("ss", $note, $conv);
            } else {
                $st = $conn->prepare(
                    "UPDATE mpesa_b2b_transactions
                     SET result_desc = ?
                     WHERE originator_conversation_id = ? AND result_code = 1000"
                );
                $st->bind_param("ss", $note, $orig);
            }

            if (!$st || !$st->execute()) {
                throw new RuntimeException('Timeout callback database update failed.');
            }
            $st->close();
        } catch (Throwable $e) {
            error_log('AvenPay B2B timeout callback update failed: ' . $e->getMessage());
            av_log('b2b_results.log', 'Timeout callback update failed: ' . $e->getMessage());
        }
    } else {
        av_log('b2b_results.log', 'Timeout callback ignored: missing conversation identifiers');
    }
} else {
    av_log('b2b_results.log', 'Timeout callback ignored: invalid result payload');
}
echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
