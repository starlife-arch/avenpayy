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
if (empty($_SESSION['merchant_screening_csrf'])) {
    $_SESSION['merchant_screening_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['merchant_screening_csrf'];
$message = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $screeningId = filter_var($_POST['screening_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));

    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Security check failed. Refresh the page.';
    } elseif (!$screeningId || !in_array($decision, ['approved', 'rejected'], true) || $reason === '' || mb_strlen($reason) > 4000) {
        $message = 'Choose an approval or rejection decision and provide a review reason.';
    } else {
        try {
            $conn->begin_transaction();

            $lock = $conn->prepare(
                "SELECT s.settlement_id, s.merchant_name_snapshot, s.status, st.user_id
                 FROM merchant_name_screenings s
                 LEFT JOIN settlements st ON st.id = s.settlement_id
                 WHERE s.id = ? FOR UPDATE"
            );
            $lock->bind_param('i', $screeningId);
            $lock->execute();
            $screening = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$screening || $screening['status'] !== 'pending_review') {
                throw new RuntimeException('This screening is no longer pending review.');
            }

            $update = $conn->prepare(
                "UPDATE merchant_name_screenings
                 SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                 WHERE id = ? AND status = 'pending_review'"
            );
            $update->bind_param('sisi', $decision, $adminId, $reason, $screeningId);
            $update->execute();
            if ($update->affected_rows !== 1) {
                $update->close();
                throw new RuntimeException('The screening decision was not saved.');
            }
            $update->close();
            $conn->commit();

            // Notify the account owner after the audit decision is committed.
            if (!empty($screening['user_id'])) {
                $userId = (int) $screening['user_id'];
                $userStmt = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
                $userStmt->bind_param('i', $userId);
                $userStmt->execute();
                $user = $userStmt->get_result()->fetch_assoc() ?: [];
                $userStmt->close();

                if (!empty($user['email'])) {
                    try {
                        $subject = $decision === 'approved'
                            ? 'AvenPay merchant name screening approved'
                            : 'AvenPay merchant name screening update';
                        $intro = $decision === 'approved'
                            ? 'The submitted settlement merchant name has passed screening. This decision does not activate the settlement or approve a wallet ID.'
                            : 'The submitted settlement merchant name was not approved. Review the reason below and contact AvenPay Support if you need assistance.';
                        av_notify_lifecycle(
                            (string) $user['email'],
                            (string) ($user['username'] ?? 'Customer'),
                            $subject,
                            $subject,
                            $intro,
                            ['Merchant name' => (string) $screening['merchant_name_snapshot'], 'Decision' => $decision, 'Reason' => $reason],
                            'default',
                            'View settlements',
                            'https://avenpay.co.ke/settlement.php',
                            'merchant-name-screening:' . $screeningId . ':' . $decision
                        );
                    } catch (Throwable $notifyError) {
                        error_log('AvenPay merchant screening notification failed for record ' . $screeningId);
                    }
                }
            }

            $message = 'Merchant-name screening decision saved.';
        } catch (Throwable $e) {
            $conn->rollback();
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The screening decision could not be saved.';
            error_log('AvenPay merchant-name screening review failed: ' . get_class($e));
        }
    }
}

$filter = (string) ($_GET['status'] ?? 'pending_review');
$validFilters = ['pending_review', 'approved', 'rejected', 'superseded', 'all'];
if (!in_array($filter, $validFilters, true)) {
    $filter = 'pending_review';
}

$sql = "SELECT s.*, st.user_id, st.type AS settlement_type, st.shortcode, st.account_number,
               u.username, u.email
        FROM merchant_name_screenings s
        LEFT JOIN settlements st ON st.id = s.settlement_id
        LEFT JOIN users u ON u.id = st.user_id";
if ($filter !== 'all') {
    $stmt = $conn->prepare($sql . " WHERE s.status = ? ORDER BY s.screened_at DESC, s.id DESC LIMIT 250");
    $stmt->bind_param('s', $filter);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $result = $conn->query($sql . " ORDER BY s.screened_at DESC, s.id DESC LIMIT 250");
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function av_screening_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Merchant Name Screening - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-6xl px-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">Merchant-name screening</h1>
            <p class="mt-1 text-sm text-slate-400">Review merchant names submitted through settlement accounts.</p>
        </div>
        <a href="/admin/dashboard.php" class="text-sm text-teal-300">Back to dashboard</a>
    </div>

    <?php if ($message !== ''): ?>
        <div class="mt-5 rounded-xl border border-slate-700 bg-slate-900 p-3 text-sm"><?= av_screening_h($message) ?></div>
    <?php endif; ?>

    <nav class="mt-6 flex flex-wrap gap-2 text-xs">
        <?php foreach ($validFilters as $status): ?>
            <a class="rounded-lg border border-slate-700 px-3 py-2 <?= $filter === $status ? 'bg-teal-700 text-white' : 'text-slate-300' ?>"
               href="?status=<?= rawurlencode($status) ?>"><?= av_screening_h(ucwords(str_replace('_', ' ', $status))) ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="mt-5 space-y-4">
    <?php if (!$rows): ?>
        <div class="rounded-xl border border-slate-800 bg-slate-900 p-6 text-sm text-slate-400">No screening records in this view.</div>
    <?php endif; ?>

    <?php foreach ($rows as $row): ?>
        <section class="rounded-xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold"><?= av_screening_h((string) $row['merchant_name_snapshot']) ?></h2>
                    <p class="mt-1 text-xs text-slate-400">
                        Screening #<?= (int) $row['id'] ?> · Settlement #<?= (int) $row['settlement_id'] ?> · Revision <?= (int) $row['revision_no'] ?>
                    </p>
                </div>
                <span class="rounded-full border border-slate-700 px-3 py-1 text-xs"><?= av_screening_h(ucwords(str_replace('_', ' ', (string) $row['status']))) ?></span>
            </div>

            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                <div><dt class="text-xs text-slate-500">Account owner</dt><dd><?= av_screening_h((string) ($row['username'] ?? 'Account no longer available')) ?><?= !empty($row['user_id']) ? ' · User #' . (int) $row['user_id'] : '' ?></dd></div>
                <div><dt class="text-xs text-slate-500">Settlement route</dt><dd><?= av_screening_h((string) ($row['settlement_type'] ?? '')) ?> · <?= av_screening_h((string) ($row['shortcode'] ?? '')) ?> · <?= av_screening_h((string) ($row['account_number'] ?? '')) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Normalized name</dt><dd class="break-all"><?= av_screening_h((string) $row['normalized_name']) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Screened</dt><dd><?= av_screening_h((string) $row['screened_at']) ?></dd></div>
            </dl>

            <?php if (!empty($row['review_reason'])): ?>
                <p class="mt-3 text-sm text-slate-300">Review note: <?= av_screening_h((string) $row['review_reason']) ?></p>
            <?php endif; ?>

            <?php if ($row['status'] === 'pending_review'): ?>
                <form method="post" class="mt-5 grid gap-3 border-t border-slate-800 pt-4">
                    <input type="hidden" name="csrf_token" value="<?= av_screening_h($csrf) ?>">
                    <input type="hidden" name="screening_id" value="<?= (int) $row['id'] ?>">
                    <label class="grid gap-1 text-xs text-slate-400">
                        Review reason (required)
                        <textarea name="reason" required maxlength="4000" rows="2" class="rounded-lg border border-slate-700 bg-slate-950 p-3 text-sm text-white"></textarea>
                    </label>
                    <div class="flex flex-wrap gap-2">
                        <button name="decision" value="approved" class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white">Approve name</button>
                        <button name="decision" value="rejected" class="rounded-lg bg-rose-800 px-4 py-2 text-xs font-bold text-white">Reject name</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
</main>
</body>
</html>
