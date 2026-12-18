<?php
/**
 * Save a merchant settlement account and create an auditable merchant-name
 * screening revision whenever its merchant name is new or changed.
 */
declare(strict_types=1);

require_once __DIR__ . '/user/auth.php';
require_once __DIR__ . '/database_config/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /settlement.php');
    exit;
}

$csrf = (string) ($_POST['csrf_token'] ?? '');
$sessionCsrf = (string) ($_SESSION['api_key_csrf'] ?? '');
if ($csrf === '' || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
    $_SESSION['error'] = 'Security check failed. Refresh the page and try again.';
    header('Location: /settlement.php');
    exit;
}

$rawId = trim((string) ($_POST['id'] ?? ''));
$id = $rawId === '' ? null : filter_var($rawId, FILTER_VALIDATE_INT);
$merchant = trim((string) ($_POST['merchant_name'] ?? ''));
$type = (string) ($_POST['type'] ?? 'paybill');
$shortcode = trim((string) ($_POST['shortcode'] ?? ''));
$account = $type === 'till' ? null : trim((string) ($_POST['account_number'] ?? ''));
$merchantLength = function_exists('mb_strlen') ? mb_strlen($merchant, 'UTF-8') : strlen($merchant);

if (
    ($rawId !== '' && (!is_int($id) || $id < 1))
    || !in_array($type, ['paybill', 'till'], true)
    || $merchant === ''
    || $shortcode === ''
    || $merchantLength > 100
) {
    $_SESSION['error'] = 'Invalid settlement details. Check the merchant name, settlement type and shortcode.';
    header('Location: /settlement.php');
    exit;
}

$normalizeName = static function (string $name): string {
    // Match the canonical normalization used to seed existing screening records.
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($name)) ?? '');
};

$normalizedName = $normalizeName($merchant);
if ($normalizedName === '') {
    $_SESSION['error'] = 'Enter a valid merchant name.';
    header('Location: /settlement.php');
    exit;
}

try {
    $conn->begin_transaction();

    if ($id) {
        $lock = $conn->prepare(
            "SELECT id, merchant_name FROM settlements WHERE id = ? AND user_id = ? FOR UPDATE"
        );
        $lock->bind_param('ii', $id, $current_user_id);
        $lock->execute();
        $existing = $lock->get_result()->fetch_assoc();
        $lock->close();

        if (!$existing) {
            throw new RuntimeException('Settlement account not found.');
        }

        $oldNormalized = $normalizeName((string) $existing['merchant_name']);
        $update = $conn->prepare(
            "UPDATE settlements
             SET merchant_name = ?, type = ?, shortcode = ?, account_number = ?
             WHERE id = ? AND user_id = ?"
        );
        $update->bind_param('ssssii', $merchant, $type, $shortcode, $account, $id, $current_user_id);
        if (!$update->execute()) {
            throw new RuntimeException('Settlement account could not be updated.');
        }
        $update->close();

        $settlementId = (int) $id;
        $nameChanged = !hash_equals($oldNormalized, $normalizedName);
        $action = 'updated';
    } else {
        $insert = $conn->prepare(
            "INSERT INTO settlements (user_id, merchant_name, type, shortcode, account_number)
             VALUES (?, ?, ?, ?, ?)"
        );
        $insert->bind_param('issss', $current_user_id, $merchant, $type, $shortcode, $account);
        if (!$insert->execute()) {
            throw new RuntimeException('Settlement account could not be created.');
        }
        $settlementId = (int) $insert->insert_id;
        $insert->close();
        $nameChanged = true;
        $action = 'submitted';
    }

    if ($nameChanged) {
        // Only a newer pending revision is superseded. Historical decisions remain immutable.
        $supersede = $conn->prepare(
            "UPDATE merchant_name_screenings
             SET status = 'superseded'
             WHERE settlement_id = ? AND status = 'pending_review'"
        );
        $supersede->bind_param('i', $settlementId);
        $supersede->execute();
        $supersede->close();

        $revisionStmt = $conn->prepare(
            "SELECT COALESCE(MAX(revision_no), 0) + 1 AS next_revision
             FROM merchant_name_screenings WHERE settlement_id = ?"
        );
        $revisionStmt->bind_param('i', $settlementId);
        $revisionStmt->execute();
        $revision = (int) ($revisionStmt->get_result()->fetch_assoc()['next_revision'] ?? 1);
        $revisionStmt->close();

        $snapshot = $merchant;
        $nameHash = hash('sha256', $snapshot);
        $flags = json_encode([
            'source' => $id ? 'settlement_merchant_name_update' : 'settlement_created',
            'requires_manual_review' => true
        ], JSON_UNESCAPED_SLASHES);

        $screen = $conn->prepare(
            "INSERT INTO merchant_name_screenings
                (settlement_id, revision_no, merchant_name_snapshot, normalized_name, name_sha256, status, flags_json)
             VALUES (?, ?, ?, ?, ?, 'pending_review', ?)"
        );
        $screen->bind_param('iissss', $settlementId, $revision, $snapshot, $normalizedName, $nameHash, $flags);
        if (!$screen->execute()) {
            throw new RuntimeException('Merchant-name screening record could not be created.');
        }
        $screen->close();
    }

    $conn->commit();
    $_SESSION['success'] = $nameChanged
        ? "Account {$action} successfully. The merchant name is awaiting screening."
        : "Account {$action} successfully.";
    header('Location: /settlement.php?status=success');
    exit;
} catch (Throwable $e) {
    $conn->rollback();
    error_log('AvenPay settlement save failed: ' . get_class($e) . ' ' . $e->getMessage());
    $_SESSION['error'] = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Failed to process request. Please try again.';
    header('Location: /settlement.php');
    exit;
}
