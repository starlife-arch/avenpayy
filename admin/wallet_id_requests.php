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
if (empty($_SESSION['wallet_reservation_admin_csrf'])) {
    $_SESSION['wallet_reservation_admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['wallet_reservation_admin_csrf'];
$message = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $reservationId = filter_var($_POST['reservation_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);

    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Security check failed. Refresh the page.';
    } elseif (!$reservationId || !in_array($decision, ['approved', 'rejected'], true) || $reason === '' || $reasonLength > 4000) {
        $message = 'Choose an approval or rejection decision and provide a review reason.';
    } else {
        $transactionStarted = false;
        try {
            $conn->begin_transaction();
            $transactionStarted = true;

            $lock = $conn->prepare(
                "SELECT id, user_id, wallet_id, status
                 FROM wallet_id_reservations
                 WHERE id = ? AND reservation_type = 'customer_request'
                 FOR UPDATE"
            );
            $lock->bind_param('i', $reservationId);
            $lock->execute();
            $reservation = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$reservation || $reservation['status'] !== 'pending_review') {
                throw new RuntimeException('This wallet ID request is no longer pending review.');
            }

            $userId = (int) $reservation['user_id'];
            $userLock = $conn->prepare(
                "SELECT wallet_id, active_wallet_reservation_id
                 FROM users WHERE id = ? FOR UPDATE"
            );
            $userLock->bind_param('i', $userId);
            $userLock->execute();
            $user = $userLock->get_result()->fetch_assoc();
            $userLock->close();

            if (!$user) {
                throw new RuntimeException('The account no longer exists. The request cannot be approved.');
            }

            if ($decision === 'approved') {
                if ((int) ($user['active_wallet_reservation_id'] ?? 0) > 0) {
                    throw new RuntimeException('This account already has an active wallet ID.');
                }

                // Approval must be tied to the exact KYC and merchant-name
                // screening revisions that were current when this request was made.
                $flags = json_decode((string) ($reservation['flags_json'] ?? ''), true);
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
            }

            $updateReservation = $conn->prepare(
                "UPDATE wallet_id_reservations
                 SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                 WHERE id = ? AND status = 'pending_review'"
            );
            $updateReservation->bind_param('sisi', $decision, $adminId, $reason, $reservationId);
            $updateReservation->execute();
            if ($updateReservation->affected_rows !== 1) {
                $updateReservation->close();
                throw new RuntimeException('The wallet ID review decision was not saved.');
            }
            $updateReservation->close();

            if ($decision === 'approved') {
                // The DB safeguards require an approved reservation before the active pointer can be set.
                $walletId = (string) $reservation['wallet_id'];
                $activate = $conn->prepare(
                    "UPDATE users
                     SET wallet_id = ?, active_wallet_reservation_id = ?
                     WHERE id = ? AND (active_wallet_reservation_id IS NULL OR active_wallet_reservation_id = 0)"
                );
                $activate->bind_param('sii', $walletId, $reservationId, $userId);
                $activate->execute();
                if ($activate->affected_rows !== 1) {
                    $activate->close();
                    throw new RuntimeException('The wallet ID could not be activated. No account change was committed.');
                }
                $activate->close();
            }

            $conn->commit();
            $transactionStarted = false;

            try {
                $userStmt = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
                $userStmt->bind_param('i', $userId);
                $userStmt->execute();
                $account = $userStmt->get_result()->fetch_assoc() ?: [];
                $userStmt->close();

                if (!empty($account['email'])) {
                    $subject = $decision === 'approved'
                        ? 'AvenPay wallet ID approved'
                        : 'AvenPay wallet ID request update';
                    $intro = $decision === 'approved'
                        ? 'Your wallet ID request has been approved and activated. You can now use it as your PayBill account reference.'
                        : 'Your wallet ID request was not approved. Review the reason below and submit a different request if appropriate.';
                    av_notify_lifecycle(
                        (string) $account['email'],
                        (string) ($account['username'] ?? 'Customer'),
                        $subject,
                        $subject,
                        $intro,
                        ['Wallet ID' => (string) $reservation['wallet_id'], 'Decision' => $decision, 'Reason' => $reason],
                        'default',
                        'View wallet ID',
                        'https://avenpay.co.ke/wallet-token.php',
                        'wallet-id-review:' . $reservationId . ':' . $decision
                    );
                }
            } catch (Throwable $notifyError) {
                error_log('AvenPay wallet ID review notification failed for request ' . $reservationId);
            }

            $message = $decision === 'approved'
                ? 'Wallet ID approved and activated.'
                : 'Wallet ID request rejected.';
        } catch (Throwable $e) {
            if ($transactionStarted) {
                $conn->rollback();
            }
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The wallet ID review could not be completed.';
            error_log('AvenPay wallet ID review failed for request ' . $reservationId . ': ' . get_class($e));
        }
    }
}

$filter = (string) ($_GET['status'] ?? 'pending_review');
$validFilters = ['pending_review', 'approved', 'rejected', 'all'];
if (!in_array($filter, $validFilters, true)) {
    $filter = 'pending_review';
}

$sql = "SELECT r.*, u.username, u.email, k.legal_name, k.status AS kyc_status
        FROM wallet_id_reservations r
        LEFT JOIN users u ON u.id = r.user_id
        LEFT JOIN merchant_kyc_submissions k
          ON k.id = (
              SELECT k2.id FROM merchant_kyc_submissions k2
              WHERE k2.user_id = r.user_id
              ORDER BY k2.version_no DESC LIMIT 1
          )
        WHERE r.reservation_type = 'customer_request'";
if ($filter !== 'all') {
    $stmt = $conn->prepare($sql . " AND r.status = ? ORDER BY r.created_at DESC, r.id DESC LIMIT 250");
    $stmt->bind_param('s', $filter);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $result = $conn->query($sql . " ORDER BY r.created_at DESC, r.id DESC LIMIT 250");
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function av_wallet_review_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Wallet ID Requests - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-6xl px-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">Wallet ID requests</h1>
            <p class="mt-1 text-sm text-slate-400">Approve a wallet ID only after current KYC and merchant-name screening pass.</p>
        </div>
        <a href="/admin/dashboard.php" class="text-sm text-teal-300">Back to dashboard</a>
    </div>

    <?php if ($message !== ''): ?>
        <div class="mt-5 rounded-xl border border-slate-700 bg-slate-900 p-3 text-sm"><?= av_wallet_review_h($message) ?></div>
    <?php endif; ?>

    <nav class="mt-6 flex flex-wrap gap-2 text-xs">
        <?php foreach ($validFilters as $status): ?>
            <a class="rounded-lg border border-slate-700 px-3 py-2 <?= $filter === $status ? 'bg-teal-700 text-white' : 'text-slate-300' ?>"
               href="?status=<?= rawurlencode($status) ?>"><?= av_wallet_review_h(ucwords(str_replace('_', ' ', $status))) ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="mt-5 space-y-4">
    <?php if (!$rows): ?>
        <div class="rounded-xl border border-slate-800 bg-slate-900 p-6 text-sm text-slate-400">No wallet ID requests in this view.</div>
    <?php endif; ?>

    <?php foreach ($rows as $row): ?>
        <section class="rounded-xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold font-mono"><?= av_wallet_review_h((string) $row['wallet_id']) ?></h2>
                    <p class="mt-1 text-xs text-slate-400">Request #<?= (int) $row['id'] ?> · User #<?= (int) $row['user_id'] ?> · <?= av_wallet_review_h((string) $row['created_at']) ?></p>
                </div>
                <span class="rounded-full border border-slate-700 px-3 py-1 text-xs"><?= av_wallet_review_h(ucwords(str_replace('_', ' ', (string) $row['status']))) ?></span>
            </div>

            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                <div><dt class="text-xs text-slate-500">Account owner</dt><dd><?= av_wallet_review_h((string) ($row['username'] ?? 'Account no longer available')) ?> · <?= av_wallet_review_h((string) ($row['email'] ?? '')) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Legal name</dt><dd><?= av_wallet_review_h((string) ($row['legal_name'] ?? '')) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Latest KYC status</dt><dd><?= av_wallet_review_h((string) ($row['kyc_status'] ?? 'not available')) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Reviewed</dt><dd><?= av_wallet_review_h((string) ($row['reviewed_at'] ?? 'Not reviewed')) ?><?= !empty($row['reviewed_by']) ? ' · Admin #' . (int) $row['reviewed_by'] : '' ?></dd></div>
            </dl>

            <?php if (!empty($row['review_reason'])): ?>
                <p class="mt-3 text-sm text-slate-300">Review reason: <?= av_wallet_review_h((string) $row['review_reason']) ?></p>
            <?php endif; ?>

            <?php if ($row['status'] === 'pending_review'): ?>
                <form method="post" class="mt-5 grid gap-3 border-t border-slate-800 pt-4">
                    <input type="hidden" name="csrf_token" value="<?= av_wallet_review_h($csrf) ?>">
                    <input type="hidden" name="reservation_id" value="<?= (int) $row['id'] ?>">
                    <label class="grid gap-1 text-xs text-slate-400">
                        Review reason (required)
                        <textarea name="reason" required maxlength="4000" rows="2" class="rounded-lg border border-slate-700 bg-slate-950 p-3 text-sm text-white"></textarea>
                    </label>
                    <div class="flex flex-wrap gap-2">
                        <button name="decision" value="approved" class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white">Approve and activate</button>
                        <button name="decision" value="rejected" class="rounded-lg bg-rose-800 px-4 py-2 text-xs font-bold text-white">Reject request</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
</main>
</body>
</html>
