<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/require_admin.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (empty($_SESSION['admin_id'])) {
    header('Location: /admin/');
    exit;
}
require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/notifications.php';

$adminId = (int) $_SESSION['admin_id'];
if ($adminId < 1) {
    http_response_code(403);
    exit('Administrator authentication required.');
}
if (empty($_SESSION['funding_phone_admin_csrf'])) {
    $_SESSION['funding_phone_admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['funding_phone_admin_csrf'];
$message = '';
$messageType = 'error';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $allowed = ['approved', 'rejected', 'revoked'];

    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Security check failed. Refresh the page and try again.';
    } elseif (!$recordId || !in_array($decision, $allowed, true) || $reason === '' || mb_strlen($reason) > 4000) {
        $message = 'Choose a valid decision and provide a review reason.';
    } else {
        $conn->begin_transaction();
        try {
            $lock = $conn->prepare(
                "SELECT f.id, f.user_id, f.phone_number, f.status,
                        u.email, u.username, u.status AS account_status, u.active_wallet_reservation_id,
                        r.status AS reservation_status,
                        (SELECT k.status FROM merchant_kyc_submissions k
                         WHERE k.user_id = u.id ORDER BY k.version_no DESC LIMIT 1) AS kyc_status
                 FROM approved_funding_phones f
                 INNER JOIN users u ON u.id = f.user_id
                 LEFT JOIN wallet_id_reservations r
                   ON r.id = u.active_wallet_reservation_id AND r.user_id = u.id
                 WHERE f.id = ? FOR UPDATE"
            );
            $lock->bind_param('i', $recordId);
            $lock->execute();
            $row = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$row) {
                throw new RuntimeException('Funding-phone record not found.');
            }
            $oldStatus = (string) $row['status'];
            if (($decision === 'approved' || $decision === 'rejected') && $oldStatus !== 'pending_review') {
                throw new RuntimeException('Only pending funding-phone requests can be approved or rejected.');
            }
            if ($decision === 'revoked' && $oldStatus !== 'approved') {
                throw new RuntimeException('Only an approved funding phone can be revoked.');
            }
            if ($decision === 'approved') {
                if (strtolower((string) ($row['account_status'] ?? '')) !== 'active') {
                    throw new RuntimeException('A suspended or inactive merchant account cannot receive a new funding-phone approval.');
                }
                if ((int) ($row['active_wallet_reservation_id'] ?? 0) < 1
                    || ($row['reservation_status'] ?? '') !== 'approved'
                    || ($row['kyc_status'] ?? '') !== 'approved') {
                    throw new RuntimeException('The merchant must still have approved KYC and an active approved wallet ID.');
                }
            }

            $update = $conn->prepare(
                "UPDATE approved_funding_phones
                 SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                 WHERE id = ? AND status = ?"
            );
            $update->bind_param('sisis', $decision, $adminId, $reason, $recordId, $oldStatus);
            $update->execute();
            if ($update->affected_rows !== 1) {
                $update->close();
                throw new RuntimeException('The funding-phone decision could not be saved.');
            }
            $update->close();
            $conn->commit();

            if (!empty($row['email'])) {
                try {
                    $subject = $decision === 'approved'
                        ? 'AvenPay funding phone approved'
                        : ($decision === 'revoked' ? 'AvenPay funding phone revoked' : 'AvenPay funding phone request update');
                    $body = $decision === 'approved'
                        ? 'Your funding phone has been approved. Manual PayBill wallet funding from this number may now be considered for credit, subject to reconciliation and other account controls.'
                        : ($decision === 'revoked'
                            ? 'Your funding phone approval has been revoked. Deposits from this number will no longer be eligible for automatic wallet credit.'
                            : 'Your funding phone request was not approved. The number cannot be used for wallet funding.');
                    av_notify_lifecycle(
                        (string) $row['email'],
                        (string) ($row['username'] ?? 'Customer'),
                        $subject,
                        $subject,
                        $body,
                        ['Phone number' => (string) $row['phone_number'], 'Decision' => $decision, 'Reason' => $reason, 'Record reference' => (string) $recordId],
                        'default',
                        'View funding phones',
                        'https://avenpay.co.ke/user/funding-phones.php',
                        'funding-phone-review:' . $recordId . ':' . $decision . ':' . date('YmdHis')
                    );
                } catch (Throwable $notifyError) {
                    error_log('AvenPay funding phone review notification failed for record ' . $recordId);
                }
            }
            $message = 'Funding-phone decision saved.';
            $messageType = 'success';
        } catch (Throwable $e) {
            $conn->rollback();
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The funding-phone decision could not be saved. Check the application error log.';
            error_log('AvenPay funding phone review failed: ' . get_class($e));
        }
    }
}

$filter = (string) ($_GET['status'] ?? 'pending_review');
$filters = ['pending_review', 'approved', 'rejected', 'revoked', 'all'];
if (!in_array($filter, $filters, true)) $filter = 'pending_review';
$sql = "SELECT f.id, f.user_id, f.phone_number, f.status, f.requested_at,
               f.reviewed_by, f.reviewed_at, f.review_reason, u.username, u.email,
               u.active_wallet_reservation_id,
               (SELECT k.status FROM merchant_kyc_submissions k
                WHERE k.user_id = u.id ORDER BY k.version_no DESC LIMIT 1) AS kyc_status
        FROM approved_funding_phones f
        INNER JOIN users u ON u.id = f.user_id";
if ($filter === 'all') {
    $result = $conn->query($sql . " ORDER BY f.requested_at DESC, f.id DESC LIMIT 300");
} else {
    $stmt = $conn->prepare($sql . " WHERE f.status = ? ORDER BY f.requested_at DESC, f.id DESC LIMIT 300");
    $stmt->bind_param('s', $filter);
    $stmt->execute();
    $result = $stmt->get_result();
}
$rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
if (isset($stmt) && $stmt instanceof mysqli_stmt) $stmt->close();

function av_funding_admin_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Funding Phone Review - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-6xl px-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div><h1 class="text-2xl font-bold">Funding phone review</h1><p class="mt-1 text-sm text-slate-400">Approve only after independently checking the merchant's authority to use the number. Pending numbers are not eligible for wallet credit.</p></div>
        <a href="/admin/dashboard.php" class="text-sm text-teal-300">Back to dashboard</a>
    </div>
    <?php if ($message !== ''): ?><div class="mt-5 rounded-xl border p-3 text-sm <?= $messageType === 'success' ? 'border-emerald-700 bg-emerald-950 text-emerald-200' : 'border-rose-700 bg-rose-950 text-rose-200' ?>"><?= av_funding_admin_h($message) ?></div><?php endif; ?>
    <nav class="mt-6 flex flex-wrap gap-2 text-xs">
        <?php foreach ($filters as $status): ?><a class="rounded-lg border border-slate-700 px-3 py-2 <?= $filter === $status ? 'bg-teal-700 text-white' : 'text-slate-300' ?>" href="?status=<?= rawurlencode($status) ?>"><?= av_funding_admin_h(ucwords(str_replace('_', ' ', $status))) ?></a><?php endforeach; ?>
    </nav>
    <div class="mt-5 space-y-4">
    <?php foreach ($rows as $row): ?>
        <section class="rounded-xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div><h2 class="text-lg font-semibold font-mono"><?= av_funding_admin_h((string) $row['phone_number']) ?></h2><p class="mt-1 text-xs text-slate-400">Record #<?= (int) $row['id'] ?> · User #<?= (int) $row['user_id'] ?> · <?= av_funding_admin_h((string) ($row['username'] ?? '')) ?></p><p class="mt-1 text-xs text-slate-500"><?= av_funding_admin_h((string) ($row['email'] ?? '')) ?></p></div>
                <span class="rounded-full border border-slate-700 px-3 py-1 text-xs"><?= av_funding_admin_h(ucwords(str_replace('_', ' ', (string) $row['status']))) ?></span>
            </div>
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-3">
                <div><dt class="text-xs text-slate-500">Requested</dt><dd><?= av_funding_admin_h((string) $row['requested_at']) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Latest KYC</dt><dd><?= av_funding_admin_h((string) ($row['kyc_status'] ?? 'not found')) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Active wallet reservation</dt><dd>#<?= (int) ($row['active_wallet_reservation_id'] ?? 0) ?></dd></div>
                <?php if (!empty($row['reviewed_at'])): ?><div><dt class="text-xs text-slate-500">Reviewed</dt><dd><?= av_funding_admin_h((string) $row['reviewed_at']) ?> · Admin #<?= (int) $row['reviewed_by'] ?></dd></div><?php endif; ?>
            </dl>
            <?php if (!empty($row['review_reason'])): ?><p class="mt-3 text-sm text-slate-300">Review reason: <?= av_funding_admin_h((string) $row['review_reason']) ?></p><?php endif; ?>
            <?php if ($row['status'] === 'pending_review' || $row['status'] === 'approved'): ?>
                <form method="post" class="mt-5 grid gap-3 border-t border-slate-800 pt-4 md:grid-cols-4">
                    <input type="hidden" name="csrf_token" value="<?= av_funding_admin_h($csrf) ?>"><input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
                    <label class="grid gap-1 text-xs text-slate-400 md:col-span-3">Review reason (required)<textarea name="reason" maxlength="4000" required rows="2" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"></textarea></label>
                    <div class="flex flex-col justify-end gap-2">
                        <?php if ($row['status'] === 'pending_review'): ?>
                            <button type="submit" name="decision" value="approved" class="rounded-lg bg-emerald-700 px-3 py-2 text-xs font-bold text-white">Approve phone</button>
                            <button type="submit" name="decision" value="rejected" class="rounded-lg bg-rose-800 px-3 py-2 text-xs font-bold text-white">Reject request</button>
                        <?php else: ?>
                            <button type="submit" name="decision" value="revoked" class="rounded-lg bg-rose-800 px-3 py-2 text-xs font-bold text-white">Revoke approval</button>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <?php if (!$rows): ?><p class="rounded-xl border border-slate-800 p-6 text-sm text-slate-400">No funding-phone records in this view.</p><?php endif; ?>
    </div>
</main>
</body></html>
