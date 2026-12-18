<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/require_admin.php';
require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/notifications.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$adminId = (int) ($_SESSION['admin_id'] ?? 0);
if ($adminId < 1) {
    http_response_code(403);
    exit('Administrator authentication required.');
}

if (empty($_SESSION['paybill_suspension_csrf'])) {
    $_SESSION['paybill_suspension_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['paybill_suspension_csrf'];
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');
    $reason = trim((string) ($_POST['review_reason'] ?? ''));

    if (!hash_equals($csrf, $postedCsrf) || !$eventId || !in_array($decision, ['restore', 'keep_suspended'], true) || $reason === '' || strlen($reason) > 4000) {
        http_response_code(400);
        exit('Invalid review request. Provide a valid decision and review reason.');
    }

    try {
        $conn->begin_transaction();

        $eventStmt = $conn->prepare(
            "SELECT id, user_id, review_status, suspension_applied FROM paybill_account_suspensions
             WHERE id = ? LIMIT 1 FOR UPDATE"
        );
        $eventStmt->bind_param('i', $eventId);
        $eventStmt->execute();
        $event = $eventStmt->get_result()->fetch_assoc();
        $eventStmt->close();

        if (!$event || $event['review_status'] !== 'pending_review') {
            throw new RuntimeException('This suspension has already been reviewed or does not exist.');
        }

        $userId = (int) $event['user_id'];
        $userStmt = $conn->prepare("SELECT username, email, status FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
        $userStmt->bind_param('i', $userId);
        $userStmt->execute();
        $user = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();

        if (!$user) {
            throw new RuntimeException('The associated customer account no longer exists.');
        }

        $reviewStatus = $decision === 'restore' ? 'restored' : 'confirmed_suspension';

        if ($decision === 'restore') {
            if ((int) ($event['suspension_applied'] ?? 0) !== 1) {
                throw new RuntimeException('This PayBill event did not suspend an active account. It cannot be used to restore an account that was already suspended for another reason.');
            }

            $pendingCountStmt = $conn->prepare(
                "SELECT COUNT(*) AS pending_count FROM paybill_account_suspensions
                 WHERE user_id = ? AND review_status = 'pending_review'"
            );
            $pendingCountStmt->bind_param('i', $userId);
            $pendingCountStmt->execute();
            $pendingCount = (int) ($pendingCountStmt->get_result()->fetch_assoc()['pending_count'] ?? 0);
            $pendingCountStmt->close();
            if ($pendingCount > 1) {
                throw new RuntimeException('Review every pending PayBill suspension event for this account before restoring access.');
            }

            $restoreStmt = $conn->prepare(
                "UPDATE users SET status = 'active' WHERE id = ? AND LOWER(status) = 'suspended' LIMIT 1"
            );
            $restoreStmt->bind_param('i', $userId);
            $restoreStmt->execute();
            $restored = $restoreStmt->affected_rows;
            $restoreStmt->close();
            if ($restored !== 1) {
                throw new RuntimeException('Account is not suspended; review the account status before restoring.');
            }
        }

        $reviewStmt = $conn->prepare(
            "UPDATE paybill_account_suspensions
             SET review_status = ?, reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
             WHERE id = ? AND review_status = 'pending_review'"
        );
        $reviewStmt->bind_param('sisi', $reviewStatus, $adminId, $reason, $eventId);
        $reviewStmt->execute();
        if ($reviewStmt->affected_rows !== 1) {
            $reviewStmt->close();
            throw new RuntimeException('The suspension review could not be saved.');
        }
        $reviewStmt->close();

        $conn->commit();

        $subject = $decision === 'restore'
            ? 'Your AvenPay account has been restored after review'
            : 'AvenPay account suspension review completed';
        $intro = $decision === 'restore'
            ? 'An AvenPay administrator reviewed the funding alert and restored account access.'
            : 'An AvenPay administrator reviewed the funding alert and confirmed that the account will remain suspended.';
        av_notify_lifecycle(
            (string) $user['email'],
            (string) $user['username'],
            $subject,
            $subject,
            $intro,
            ['Account status' => $decision === 'restore' ? 'Active' : 'Suspended', 'Review reference' => (string) $eventId],
            'security',
            'Contact AvenPay Support',
            'https://avenpay.co.ke/contact',
            'paybill-suspension-review-' . $eventId
        );

        $message = 'Funding suspension review recorded successfully.';
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        http_response_code(409);
        exit(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
}

$rows = [];
$result = $conn->query(
    "SELECT s.id, s.user_id, s.trans_id, s.sender_phone, s.wallet_id_received,
            s.reason, s.created_at, u.username, u.email, u.status AS account_status
     FROM paybill_account_suspensions s
     INNER JOIN users u ON u.id = s.user_id
     WHERE s.review_status = 'pending_review'
     ORDER BY s.created_at ASC
     LIMIT 200"
);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
}

function avSuspensionEscape($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$page_title = 'PayBill Account Suspensions';
require_once __DIR__ . '/admin-frame/header.php';
?>
<div class="space-y-5 pb-10">
    <div class="bg-white dark:bg-[#0f172a] border border-slate-200 dark:border-white/10 rounded p-5">
        <h1 class="text-base font-bold text-slate-900 dark:text-slate-100">PayBill Account Suspension Reviews</h1>
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Accounts are suspended automatically when a manual PayBill deposit arrives from a phone not approved for that merchant. No wallet credit is made. Restore only after independently verifying the sender and merchant authority.</p>
        <?php if ($message !== ''): ?><p class="mt-3 text-xs font-semibold text-emerald-700"><?= avSuspensionEscape($message) ?></p><?php endif; ?>
    </div>

    <?php if (!$rows): ?>
        <div class="bg-white dark:bg-[#0f172a] border border-slate-200 dark:border-white/10 rounded p-5 text-sm text-slate-500">No pending PayBill suspension reviews.</div>
    <?php endif; ?>

    <?php foreach ($rows as $row): ?>
        <section class="bg-white dark:bg-[#0f172a] border border-slate-200 dark:border-white/10 rounded p-5 space-y-3">
            <div class="flex flex-wrap justify-between gap-2">
                <h2 class="font-bold text-sm">Account #<?= (int) $row['user_id'] ?> · <?= avSuspensionEscape($row['username']) ?></h2>
                <span class="text-xs font-semibold text-rose-600"><?= avSuspensionEscape(ucfirst((string) $row['account_status'])) ?></span>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-2 text-xs text-slate-600 dark:text-slate-300">
                <div>Email: <?= avSuspensionEscape($row['email']) ?></div>
                <div>Received: <?= avSuspensionEscape($row['created_at']) ?></div>
                <div>PayBill receipt: <?= avSuspensionEscape($row['trans_id']) ?></div>
                <div>Sender phone: <?= avSuspensionEscape($row['sender_phone'] ?: 'Unavailable') ?></div>
                <div>Wallet reference: <?= avSuspensionEscape($row['wallet_id_received'] ?: 'Unavailable') ?></div>
                <div>Suspension event: #<?= (int) $row['id'] ?></div>
            </div>
            <p class="text-xs text-slate-600 dark:text-slate-300"><?= avSuspensionEscape($row['reason']) ?></p>
            <form method="post" class="space-y-2">
                <input type="hidden" name="csrf_token" value="<?= avSuspensionEscape($csrf) ?>">
                <input type="hidden" name="event_id" value="<?= (int) $row['id'] ?>">
                <label class="block text-xs font-semibold" for="review_reason_<?= (int) $row['id'] ?>">Mandatory review reason</label>
                <textarea id="review_reason_<?= (int) $row['id'] ?>" name="review_reason" required maxlength="4000" rows="2" class="w-full rounded border border-slate-300 dark:border-slate-700 bg-transparent p-2 text-xs"></textarea>
                <div class="flex flex-wrap gap-2">
                    <button name="decision" value="restore" class="rounded bg-emerald-600 px-4 py-2 text-xs font-bold text-white" onclick="return confirm('Restore this account after completing independent verification?')">Restore account</button>
                    <button name="decision" value="keep_suspended" class="rounded bg-rose-600 px-4 py-2 text-xs font-bold text-white" onclick="return confirm('Confirm that this account must remain suspended?')">Keep suspended</button>
                </div>
            </form>
        </section>
    <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/admin-frame/footer.php'; ?>
