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
if (empty($_SESSION['merchant_kyc_admin_csrf'])) {
    $_SESSION['merchant_kyc_admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['merchant_kyc_admin_csrf'];
$message = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submissionId = filter_var($_POST['submission_id'] ?? null, FILTER_VALIDATE_INT);
    $action = (string) ($_POST['action'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $allowed = ['approved', 'rejected', 'resubmission_required', 'additional_information_requested'];

    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Security check failed. Refresh the page.';
    } elseif (!$submissionId || !in_array($action, $allowed, true) || $reason === '' || mb_strlen($reason) > 4000) {
        $message = 'Select a valid review decision and provide a reason.';
    } else {
        $conn->begin_transaction();
        try {
            $lock = $conn->prepare(
                "SELECT user_id, status FROM merchant_kyc_submissions WHERE id = ? FOR UPDATE"
            );
            $lock->bind_param('i', $submissionId);
            $lock->execute();
            $submission = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$submission || !in_array($submission['status'], ['pending_review', 'resubmission_required'], true)) {
                throw new RuntimeException('This application is no longer available for review.');
            }

            if ($action === 'approved') {
                $documentStmt = $conn->prepare(
                    "SELECT COUNT(*) AS document_count
                     FROM merchant_kyc_documents
                     WHERE submission_id = ?"
                );
                $documentStmt->bind_param('i', $submissionId);
                $documentStmt->execute();
                $documentCount = (int) ($documentStmt->get_result()->fetch_assoc()['document_count'] ?? 0);
                $documentStmt->close();

                if ($documentCount < 1) {
                    throw new RuntimeException('This KYC application has no supporting documents. Request the required documents before approving it.');
                }
            }

            $newStatus = $action === 'additional_information_requested'
                ? 'resubmission_required'
                : $action;
            $update = $conn->prepare(
                "UPDATE merchant_kyc_submissions SET status = ? WHERE id = ?"
            );
            $update->bind_param('si', $newStatus, $submissionId);
            $update->execute();
            if ($update->affected_rows !== 1) {
                $update->close();
                throw new RuntimeException('The application status was not updated.');
            }
            $update->close();

            $review = $conn->prepare(
                "INSERT INTO merchant_kyc_reviews (submission_id, admin_id, action, reason)
                 VALUES (?, ?, ?, ?)"
            );
            $review->bind_param('iiss', $submissionId, $adminId, $action, $reason);
            $review->execute();
            $review->close();
            $conn->commit();

            $userStmt = $conn->prepare(
                "SELECT u.email, u.username, k.legal_name
                 FROM users u JOIN merchant_kyc_submissions k ON k.user_id = u.id
                 WHERE k.id = ? LIMIT 1"
            );
            $userStmt->bind_param('i', $submissionId);
            $userStmt->execute();
            $user = $userStmt->get_result()->fetch_assoc() ?: [];
            $userStmt->close();
            if (!empty($user['email'])) {
                try {
                    $subject = $newStatus === 'approved'
                        ? 'AvenPay merchant verification approved'
                        : 'AvenPay merchant verification update';
                    $body = $newStatus === 'approved'
                        ? 'Your merchant KYC application has been approved. Merchant-name screening and wallet reservation are separate steps before a wallet ID can be activated.'
                        : 'Your merchant KYC application needs attention. Sign in to AvenPay and review the latest status or contact support.';
                    av_notify_lifecycle(
                        (string) $user['email'],
                        (string) ($user['username'] ?? 'Customer'),
                        $subject,
                        $subject,
                        $body,
                        ['Review decision' => $action, 'Reason' => $reason, 'Application reference' => (string) $submissionId],
                        'default',
                        'View merchant verification',
                        'https://avenpay.co.ke/kyc/'
                    );
                } catch (Throwable $notifyError) {
                    error_log('AvenPay KYC review notification failed for submission ' . $submissionId);
                }
            }
            $message = 'Application review saved.';
        } catch (Throwable $e) {
            $conn->rollback();
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The review could not be saved. Check the application error log.';
            error_log('AvenPay merchant KYC review failed: ' . get_class($e));
        }
    }
}

$filter = (string) ($_GET['status'] ?? 'pending_review');
$validFilters = ['pending_review', 'approved', 'rejected', 'resubmission_required', 'all'];
if (!in_array($filter, $validFilters, true)) $filter = 'pending_review';
if ($filter === 'all') {
    $query = $conn->query(
        "SELECT k.*, (SELECT COUNT(*) FROM merchant_kyc_documents d WHERE d.submission_id = k.id) AS document_count
         FROM merchant_kyc_submissions k ORDER BY k.submitted_at DESC LIMIT 200"
    );
} else {
    $list = $conn->prepare(
        "SELECT k.*, (SELECT COUNT(*) FROM merchant_kyc_documents d WHERE d.submission_id = k.id) AS document_count
         FROM merchant_kyc_submissions k WHERE k.status = ? ORDER BY k.submitted_at ASC LIMIT 200"
    );
    $list->bind_param('s', $filter);
    $list->execute();
    $query = $list->get_result();
}
$rows = $query ? $query->fetch_all(MYSQLI_ASSOC) : [];
if (isset($list) && $list instanceof mysqli_stmt) $list->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Merchant KYC Review - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-6xl px-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div><h1 class="text-2xl font-bold">Merchant KYC review</h1><p class="mt-1 text-sm text-slate-400">Review identity and business documents before approving a merchant.</p></div>
        <a href="/admin/dashboard.php" class="text-sm text-teal-300">Back to dashboard</a>
    </div>
    <?php if ($message !== ''): ?><div class="mt-5 rounded-xl border border-teal-700 bg-teal-950 p-3 text-sm text-teal-200"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <nav class="mt-6 flex flex-wrap gap-2 text-xs">
        <?php foreach ($validFilters as $status): ?><a class="rounded-lg border border-slate-700 px-3 py-2 <?= $filter === $status ? 'bg-teal-700 text-white' : 'text-slate-300' ?>" href="?status=<?= rawurlencode($status) ?>"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $status)), ENT_QUOTES, 'UTF-8') ?></a><?php endforeach; ?>
    </nav>
    <div class="mt-5 space-y-4">
    <?php foreach ($rows as $row):
        $docStmt = $conn->prepare("SELECT id, document_type, original_filename, detected_mime, file_size_bytes FROM merchant_kyc_documents WHERE submission_id = ? ORDER BY id");
        $sid = (int) $row['id']; $docStmt->bind_param('i', $sid); $docStmt->execute(); $docs = $docStmt->get_result()->fetch_all(MYSQLI_ASSOC); $docStmt->close();
    ?>
        <section class="rounded-xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap justify-between gap-3">
                <div><h2 class="font-bold"><?= htmlspecialchars($row['legal_name'], ENT_QUOTES, 'UTF-8') ?></h2><p class="mt-1 text-xs text-slate-400">Application #<?= $sid ?> · User #<?= (int) $row['user_id'] ?> · Version <?= (int) $row['version_no'] ?></p></div>
                <span class="h-fit rounded-full bg-slate-800 px-3 py-1 text-xs"><?= htmlspecialchars(str_replace('_', ' ', $row['status']), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <dl class="mt-4 grid gap-3 text-sm md:grid-cols-2">
                <div><dt class="text-xs text-slate-500">Entity type</dt><dd><?= htmlspecialchars($row['entity_type'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt class="text-xs text-slate-500">Trading name</dt><dd><?= htmlspecialchars((string) $row['trading_name'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt class="text-xs text-slate-500">Contact</dt><dd><?= htmlspecialchars($row['contact_email'] . ' · ' . $row['contact_phone'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt class="text-xs text-slate-500">Submitted</dt><dd><?= htmlspecialchars($row['submitted_at'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div class="md:col-span-2"><dt class="text-xs text-slate-500">Business activity</dt><dd><?= htmlspecialchars($row['business_activity'], ENT_QUOTES, 'UTF-8') ?></dd></div>
            </dl>
            <div class="mt-4"><h3 class="text-xs font-bold uppercase tracking-wide text-slate-400">Supporting documents</h3>
                <?php foreach ($docs as $doc): ?><a class="mt-2 mr-3 inline-block text-sm text-teal-300 underline" href="/admin/merchant_kyc_document.php?id=<?= (int) $doc['id'] ?>"><?= htmlspecialchars($doc['document_type'] . ' — ' . $doc['original_filename'], ENT_QUOTES, 'UTF-8') ?></a><?php endforeach; ?>
                <?php if (!$docs): ?><p class="mt-2 text-xs text-rose-300">No documents uploaded.</p><?php endif; ?>
            </div>
            <?php if (in_array($row['status'], ['pending_review', 'resubmission_required'], true)): ?>
            <form method="post" class="mt-5 grid gap-3 border-t border-slate-800 pt-4 md:grid-cols-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="submission_id" value="<?= $sid ?>">
                <select name="action" required class="rounded-lg border border-slate-700 bg-slate-950 p-2 text-sm">
                    <option value="">Review decision</option><option value="approved">Approve KYC</option><option value="rejected">Reject</option><option value="resubmission_required">Require resubmission</option><option value="additional_information_requested">Request information</option>
                </select>
                <input name="reason" required maxlength="4000" placeholder="Reason / review notes" class="rounded-lg border border-slate-700 bg-slate-950 p-2 text-sm md:col-span-2">
                <button class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-bold text-white" type="submit">Save review</button>
            </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <?php if (!$rows): ?><p class="rounded-xl border border-slate-800 p-6 text-sm text-slate-400">No applications in this view.</p><?php endif; ?>
    </div>
</main>
</body></html>
