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
if (empty($_SESSION['wallet_reservation_admin_csrf'])) {
    $_SESSION['wallet_reservation_admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['wallet_reservation_admin_csrf'];
$message = '';
$messageType = 'error';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $reservationId = filter_var($_POST['reservation_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));

    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Security check failed. Refresh the page and try again.';
    } elseif (!$reservationId || !in_array($decision, ['approved', 'rejected'], true)
        || $reason === '' || mb_strlen($reason) > 4000) {
        $message = 'Choose an approval or rejection decision and provide a review reason.';
    } else {
        $conn->begin_transaction();
        try {
            $lock = $conn->prepare(
                "SELECT r.id, r.user_id, r.wallet_id, r.normalized_wallet_id, r.status, r.flags_json,
                        u.active_wallet_reservation_id, u.wallet_id AS existing_wallet_id
                 FROM wallet_id_reservations r
                 INNER JOIN users u ON u.id = r.user_id
                 WHERE r.id = ? AND r.reservation_type = 'customer_request'
                 FOR UPDATE"
            );
            $lock->bind_param('i', $reservationId);
            $lock->execute();
            $request = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$request || $request['status'] !== 'pending_review') {
                throw new RuntimeException('This wallet ID request is no longer pending review.');
            }

            $userId = (int) $request['user_id'];
            if ($decision === 'approved') {
                if ((int) ($request['active_wallet_reservation_id'] ?? 0) > 0) {
                    throw new RuntimeException('This account already has an active wallet ID reservation.');
                }

                $flags = json_decode((string) ($request['flags_json'] ?? ''), true);
                $kycSubmissionId = is_array($flags) ? (int) ($flags['kyc_submission_id'] ?? 0) : 0;
                $screeningId = is_array($flags) ? (int) ($flags['merchant_screening_id'] ?? 0) : 0;
                if ($kycSubmissionId < 1 || $screeningId < 1) {
                    throw new RuntimeException('The request is missing its KYC or screening reference. Reject it and ask the merchant to submit a new request.');
                }

                $kycStmt = $conn->prepare(
                    "SELECT id, status FROM merchant_kyc_submissions
                     WHERE user_id = ? ORDER BY version_no DESC LIMIT 1 FOR UPDATE"
                );
                $kycStmt->bind_param('i', $userId);
                $kycStmt->execute();
                $kyc = $kycStmt->get_result()->fetch_assoc();
                $kycStmt->close();
                if (!$kyc || $kyc['status'] !== 'approved' || (int) $kyc['id'] !== $kycSubmissionId) {
                    throw new RuntimeException('The latest KYC application is not the approved application linked to this request.');
                }

                $screenStmt = $conn->prepare(
                    "SELECT ms.id, ms.status
                     FROM merchant_name_screenings ms
                     INNER JOIN settlements s ON s.id = ms.settlement_id
                     WHERE s.user_id = ? AND ms.id = ?
                       AND ms.revision_no = (
                           SELECT MAX(ms2.revision_no)
                           FROM merchant_name_screenings ms2
                           WHERE ms2.settlement_id = ms.settlement_id
                       )
                     LIMIT 1 FOR UPDATE"
                );
                $screenStmt->bind_param('ii', $userId, $screeningId);
                $screenStmt->execute();
                $screening = $screenStmt->get_result()->fetch_assoc();
                $screenStmt->close();
                if (!$screening || $screening['status'] !== 'approved') {
                    throw new RuntimeException('The linked merchant-name screening is no longer the current approved revision.');
                }

                $updateReservation = $conn->prepare(
                    "UPDATE wallet_id_reservations
                     SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                     WHERE id = ? AND status = 'pending_review'"
                );
                $updateReservation->bind_param('isi', $adminId, $reason, $reservationId);
                $updateReservation->execute();
                if ($updateReservation->affected_rows !== 1) {
                    $updateReservation->close();
                    throw new RuntimeException('The wallet ID reservation could not be approved.');
                }
                $updateReservation->close();

                $activate = $conn->prepare(
                    "UPDATE users
                     SET wallet_id = ?, active_wallet_reservation_id = ?
                     WHERE id = ? AND (active_wallet_reservation_id IS NULL OR active_wallet_reservation_id = 0)"
                );
                $walletId = (string) $request['wallet_id'];
                $activate->bind_param('sii', $walletId, $reservationId, $userId);
                $activate->execute();
                if ($activate->affected_rows !== 1) {
                    $activate->close();
                    throw new RuntimeException('The approved reservation could not be activated on the merchant account.');
                }
                $activate->close();
            } else {
                $reject = $conn->prepare(
                    "UPDATE wallet_id_reservations
                     SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                     WHERE id = ? AND status = 'pending_review'"
                );
                $reject->bind_param('isi', $adminId, $reason, $reservationId);
                $reject->execute();
                if ($reject->affected_rows !== 1) {
                    $reject->close();
                    throw new RuntimeException('The wallet ID rejection could not be saved.');
                }
                $reject->close();
            }

            $conn->commit();

            $userStmt = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
            $userStmt->bind_param('i', $userId);
            $userStmt->execute();
            $user = $userStmt->get_result()->fetch_assoc() ?: [];
            $userStmt->close();
            if (!empty($user['email'])) {
                try {
                    $subject = $decision === 'approved'
                        ? 'AvenPay wallet ID approved and activated'
                        : 'AvenPay wallet ID request update';
                    $body = $decision === 'approved'
                        ? 'Your requested wallet ID has been approved and activated. It can now be used as your wallet PayBill reference, subject to AvenPay funding controls.'
                        : 'Your requested wallet ID was not approved. Review the reason below and submit a different request after addressing the issue.';
                    av_notify_lifecycle(
                        (string) $user['email'],
                        (string) ($user['username'] ?? 'Customer'),
                        $subject,
                        $subject,
                        $body,
                        ['Requested wallet ID' => (string) $request['wallet_id'], 'Decision' => $decision, 'Reason' => $reason, 'Request reference' => (string) $reservationId],
                        'default',
                        'View wallet ID',
                        'https://avenpay.co.ke/wallet-token.php',
                        'wallet-id-review:' . $reservationId . ':' . $decision
                    );
                } catch (Throwable $notifyError) {
                    error_log('AvenPay wallet reservation notification failed for request ' . $reservationId);
                }
            }

            $message = $decision === 'approved'
                ? 'Wallet ID approved and activated successfully.'
                : 'Wallet ID request rejected and audit decision saved.';
            $messageType = 'success';
        } catch (Throwable $e) {
            $conn->rollback();
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The wallet ID decision could not be saved. Check the application error log.';
            error_log('AvenPay wallet reservation review failed: ' . get_class($e));
        }
    }
}

$filter = (string) ($_GET['status'] ?? 'pending_review');
$validFilters = ['pending_review', 'approved', 'rejected', 'legacy_reserved', 'retired', 'all'];
if (!in_array($filter, $validFilters, true)) {
    $filter = 'pending_review';
}
$sql = "SELECT r.id, r.user_id, r.wallet_id, r.normalized_wallet_id, r.reservation_type,
               r.status, r.flags_json, r.created_at, r.reviewed_by, r.reviewed_at,
               r.review_reason, u.username, u.email
        FROM wallet_id_reservations r
        LEFT JOIN users u ON u.id = r.user_id";
if ($filter === 'all') {
    $result = $conn->query($sql . " ORDER BY r.created_at DESC, r.id DESC LIMIT 300");
} else {
    $stmt = $conn->prepare($sql . " WHERE r.status = ? ORDER BY r.created_at DESC, r.id DESC LIMIT 300");
    $stmt->bind_param('s', $filter);
    $stmt->execute();
    $result = $stmt->get_result();
}
$rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
if (isset($stmt) && $stmt instanceof mysqli_stmt) $stmt->close();

function av_wallet_reservation_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Wallet ID Reservations - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-6xl px-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">Wallet ID reservations</h1>
            <p class="mt-1 text-sm text-slate-400">Review customer requests. Approval activates the ID only after rechecking current KYC and merchant-name screening.</p>
        </div>
        <a href="/admin/dashboard.php" class="text-sm text-teal-300">Back to dashboard</a>
    </div>

    <?php if ($message !== ''): ?>
        <div class="mt-5 rounded-xl border p-3 text-sm <?= $messageType === 'success' ? 'border-emerald-700 bg-emerald-950 text-emerald-200' : 'border-rose-700 bg-rose-950 text-rose-200' ?>"><?= av_wallet_reservation_h($message) ?></div>
    <?php endif; ?>

    <nav class="mt-6 flex flex-wrap gap-2 text-xs">
        <?php foreach ($validFilters as $status): ?>
            <a class="rounded-lg border border-slate-700 px-3 py-2 <?= $filter === $status ? 'bg-teal-700 text-white' : 'text-slate-300' ?>"
               href="?status=<?= rawurlencode($status) ?>"><?= av_wallet_reservation_h(ucwords(str_replace('_', ' ', $status))) ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="mt-5 space-y-4">
    <?php if (!$rows): ?>
        <div class="rounded-xl border border-slate-800 bg-slate-900 p-6 text-sm text-slate-400">No wallet ID reservations in this view.</div>
    <?php endif; ?>
    <?php foreach ($rows as $row): ?>
        <section class="rounded-xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold font-mono"><?= av_wallet_reservation_h((string) $row['wallet_id']) ?></h2>
                    <p class="mt-1 text-xs text-slate-400">Request #<?= (int) $row['id'] ?> · User #<?= (int) $row['user_id'] ?> · <?= av_wallet_reservation_h((string) ($row['username'] ?? 'Account unavailable')) ?></p>
                    <p class="mt-1 text-xs text-slate-500"><?= av_wallet_reservation_h((string) ($row['email'] ?? '')) ?></p>
                </div>
                <span class="rounded-full border border-slate-700 px-3 py-1 text-xs"><?= av_wallet_reservation_h(ucwords(str_replace('_', ' ', (string) $row['status']))) ?></span>
            </div>
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                <div><dt class="text-xs text-slate-500">Reservation type</dt><dd><?= av_wallet_reservation_h((string) $row['reservation_type']) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Submitted</dt><dd><?= av_wallet_reservation_h((string) $row['created_at']) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Normalized ID</dt><dd class="font-mono"><?= av_wallet_reservation_h((string) $row['normalized_wallet_id']) ?></dd></div>
                <?php if (!empty($row['reviewed_at'])): ?>
                    <div><dt class="text-xs text-slate-500">Reviewed</dt><dd><?= av_wallet_reservation_h((string) $row['reviewed_at']) ?> · Admin #<?= (int) $row['reviewed_by'] ?></dd></div>
                <?php endif; ?>
            </dl>
            <?php if (!empty($row['review_reason'])): ?>
                <p class="mt-3 text-sm text-slate-300">Review reason: <?= av_wallet_reservation_h((string) $row['review_reason']) ?></p>
            <?php endif; ?>
            <?php if ($row['status'] === 'pending_review' && $row['reservation_type'] === 'customer_request'): ?>
                <form method="post" class="mt-5 grid gap-3 border-t border-slate-800 pt-4 md:grid-cols-4">
                    <input type="hidden" name="csrf_token" value="<?= av_wallet_reservation_h($csrf) ?>">
                    <input type="hidden" name="reservation_id" value="<?= (int) $row['id'] ?>">
                    <label class="grid gap-1 text-xs text-slate-400 md:col-span-3">Review reason (required)
                        <textarea name="reason" maxlength="4000" required rows="2" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"></textarea>
                    </label>
                    <div class="flex flex-col justify-end gap-2">
                        <button type="submit" name="decision" value="approved" class="rounded-lg bg-emerald-700 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-600">Approve &amp; activate</button>
                        <button type="submit" name="decision" value="rejected" class="rounded-lg bg-rose-800 px-3 py-2 text-xs font-bold text-white hover:bg-rose-700">Reject request</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
</main>
</body>
</html>
