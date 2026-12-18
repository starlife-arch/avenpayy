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
require_once __DIR__ . '/../lib/ledger.php';
require_once __DIR__ . '/../lib/phone_verification.php';
require_once __DIR__ . '/../lib/notifications.php';

$adminId = (int) $_SESSION['admin_id'];
if ($adminId < 1) {
    http_response_code(403);
    exit('Administrator authentication required.');
}
if (empty($_SESSION['paybill_reconciliation_csrf'])) {
    $_SESSION['paybill_reconciliation_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['paybill_reconciliation_csrf'];
$message = '';
$messageType = 'error';

function av_recon_fee(mysqli $conn, float $amount): float {
    $stmt = $conn->prepare(
        "SELECT fee_type, fee_value FROM transaction_fees
         WHERE service_type = 'c2b_topup' AND is_active = 1
           AND ? >= min_amount AND ? <= max_amount
         LIMIT 1"
    );
    $stmt->bind_param('dd', $amount, $amount);
    $stmt->execute();
    $fee = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$fee) return 0.0;
    return round(
        $fee['fee_type'] === 'percentage'
            ? ($amount * (float) $fee['fee_value']) / 100
            : (float) $fee['fee_value'],
        2
    );
}


/**
 * Return true when this pulled receipt could be an AvenPay STK request.
 * Matching is intentionally conservative: a possible match blocks manual credit.
 */
function av_recon_has_stk_candidate(
    mysqli $conn,
    string $walletRef,
    string $senderPhone,
    float $amount,
    string $transactionTime
): bool {
    $digits = preg_replace('/[^0-9]/', '', $transactionTime);
    try {
        $timezone = new DateTimeZone('Africa/Nairobi');
        $rawTime = trim($transactionTime);
        if (strlen($digits) === 14) {
            $transactionDate = DateTimeImmutable::createFromFormat('!YmdHis', $digits, $timezone);
        } elseif (preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $rawTime)) {
            $transactionDate = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $rawTime, $timezone);
        } else {
            $transactionDate = false;
        }
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!$transactionDate || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
            throw new RuntimeException('Invalid M-Pesa transaction timestamp.');
        }
    } catch (Throwable $e) {
        throw new RuntimeException('Could not safely compare the PayBill transaction time against pending STK requests.');
    }

    $from = $transactionDate->modify('-48 hours')->format('Y-m-d H:i:s');
    $to = $transactionDate->modify('+10 minutes')->format('Y-m-d H:i:s');
    $minAmount = max(0, $amount - 0.01);
    $maxAmount = $amount + 0.01;

    $stmt = $conn->prepare(
        "SELECT id, phone_number
         FROM b2c_topup_transactions
         WHERE wallet_id = ?
           AND amount BETWEEN ? AND ?
           AND created_at BETWEEN ? AND ?
           AND LOWER(status) IN ('pending', 'completed', 'success')
         ORDER BY created_at DESC
         LIMIT 100
         FOR UPDATE"
    );
    $stmt->bind_param('sddss', $walletRef, $minAmount, $maxAmount, $from, $to);
    $stmt->execute();
    $result = $stmt->get_result();
    $candidateFound = false;
    while ($row = $result->fetch_assoc()) {
        $candidatePhone = av_phone_normalize_kenya((string) ($row['phone_number'] ?? ''));
        if ($candidatePhone !== null && hash_equals($senderPhone, $candidatePhone)) {
            $candidateFound = true;
            break;
        }
    }
    $stmt->close();
    return $candidateFound;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $reconciliationId = filter_var($_POST['reconciliation_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = (string) ($_POST['decision'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));

    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Security check failed. Refresh the page and try again.';
    } elseif (!$reconciliationId || !in_array($decision, ['approve_credit', 'reject'], true)
        || $reason === '' || mb_strlen($reason) > 4000) {
        $message = 'Choose a valid reconciliation action and provide a review reason.';
    } else {
        $conn->begin_transaction();
        try {
            $lock = $conn->prepare(
                "SELECT p.id, p.trans_id, p.user_id, p.wallet_id_received, p.sender_phone,
                        p.amount, p.credit_status, p.reason AS system_reason,
                        l.trans_type, l.trans_time
                 FROM paybill_reconciliation p
                 INNER JOIN paybill_logs l ON l.trans_id = p.trans_id
                 WHERE p.id = ? FOR UPDATE"
            );
            $lock->bind_param('i', $reconciliationId);
            $lock->execute();
            $item = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$item) {
                throw new RuntimeException('Reconciliation record not found.');
            }
            $currentStatus = (string) $item['credit_status'];
            if (!in_array($currentStatus, ['unmatched', 'ineligible', 'awaiting_review'], true)) {
                throw new RuntimeException('This reconciliation record has already been resolved or is not reviewable.');
            }

            if ($decision === 'reject') {
                $reject = $conn->prepare(
                    "UPDATE paybill_reconciliation
                     SET credit_status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                     WHERE id = ? AND credit_status = ?"
                );
                $reject->bind_param('isis', $adminId, $reason, $reconciliationId, $currentStatus);
                $reject->execute();
                if ($reject->affected_rows !== 1) {
                    $reject->close();
                    throw new RuntimeException('Reconciliation rejection was not saved.');
                }
                $reject->close();
                $conn->commit();
                $message = 'PayBill reconciliation record rejected. No wallet credit was made.';
                $messageType = 'success';
            } else {
                if (empty($item['user_id'])) {
                    throw new RuntimeException('This deposit is not linked to a customer account. It cannot be credited from this screen.');
                }
                $userId = (int) $item['user_id'];
                $walletRef = (string) ($item['wallet_id_received'] ?? '');
                $senderPhone = av_phone_normalize_kenya((string) ($item['sender_phone'] ?? ''));
                $amount = round((float) $item['amount'], 2);

                if ($walletRef === '' || $senderPhone === null || $amount <= 0) {
                    throw new RuntimeException('The deposit reference, sender phone, or amount is invalid.');
                }

                $userStmt = $conn->prepare(
                    "SELECT u.id, u.wallet_id, u.status AS account_status, u.active_wallet_reservation_id,
                            r.wallet_id AS reserved_wallet_id, r.status AS reservation_status
                     FROM users u
                     INNER JOIN wallet_id_reservations r
                       ON r.id = u.active_wallet_reservation_id
                      AND r.user_id = u.id
                     WHERE u.id = ? FOR UPDATE"
                );
                $userStmt->bind_param('i', $userId);
                $userStmt->execute();
                $user = $userStmt->get_result()->fetch_assoc();
                $userStmt->close();

                if (!$user || strtolower((string) ($user['account_status'] ?? '')) !== 'active') {
                    throw new RuntimeException('The customer account must be active before a manual PayBill reconciliation credit can be approved.');
                }
                if ($user['reservation_status'] !== 'approved'
                    || !hash_equals((string) $user['wallet_id'], (string) $user['reserved_wallet_id'])
                    || !hash_equals((string) $user['wallet_id'], $walletRef)) {
                    throw new RuntimeException('The customer no longer has an active approved reservation matching this PayBill reference.');
                }

                $normalizedType = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $item['trans_type']) ?? '');
                $isStkPayment = strpos($normalizedType, 'customerpaybillonline') !== false
                    || strpos($normalizedType, 'stk') !== false;

                if ($isStkPayment) {
                    $phoneState = av_phone_verification_state($conn, $userId);
                    $registeredPhone = av_phone_normalize_kenya((string) ($phoneState['phone'] ?? ''));
                    if (empty($phoneState['verified']) || $registeredPhone === null
                        || !hash_equals($registeredPhone, $senderPhone)) {
                        throw new RuntimeException("STK deposit sender does not match the customer's currently verified registered phone.");
                    }
                } else {
                    $fundingStmt = $conn->prepare(
                        "SELECT id FROM approved_funding_phones
                         WHERE user_id = ? AND phone_number = ? AND status = 'approved'
                         LIMIT 1 FOR UPDATE"
                    );
                    $fundingStmt->bind_param('is', $userId, $senderPhone);
                    $fundingStmt->execute();
                    $fundingPhone = $fundingStmt->get_result()->fetch_assoc();
                    $fundingStmt->close();
                    if (!$fundingPhone) {
                        throw new RuntimeException('Manual PayBill sender is not currently approved for this customer.');
                    }
                }

                // The exact receipt check below catches callbacks that have already
                // recorded this M-Pesa receipt. Also hold any plausible pending/completed
                // STK request matching this wallet, sender, amount and transaction time:
                // manual approval must not race a delayed STK callback.
                if (av_recon_has_stk_candidate(
                    $conn,
                    $walletRef,
                    $senderPhone,
                    $amount,
                    (string) $item['trans_time']
                )) {
                    throw new RuntimeException('This deposit may match an AvenPay STK request. Manual credit is blocked until the STK callback/receipt is reconciled.');
                }

                $existingTopupStmt = $conn->prepare(
                    "SELECT id FROM b2c_topup_transactions WHERE receipt_number = ? LIMIT 1 FOR UPDATE"
                );
                $existingTopupStmt->bind_param('s', $item['trans_id']);
                $existingTopupStmt->execute();
                $existingTopup = $existingTopupStmt->get_result()->fetch_assoc();
                $existingTopupStmt->close();
                if ($existingTopup) {
                    throw new RuntimeException('A top-up record already exists for this receipt. Automatic/manual duplicate credit is blocked; reconcile the existing top-up and ledger separately.');
                }

                $ledgerCheck = $conn->prepare(
                    "SELECT id FROM wallet_ledger
                     WHERE user_id = ? AND ref_type = 'pull' AND ref_id = ?
                       AND entry_type = 'topup_credit'
                     LIMIT 1 FOR UPDATE"
                );
                $ledgerCheck->bind_param('is', $userId, $item['trans_id']);
                $ledgerCheck->execute();
                $existingLedger = $ledgerCheck->get_result()->fetch_assoc();
                $ledgerCheck->close();
                if ($existingLedger) {
                    throw new RuntimeException('A wallet ledger credit already exists for this receipt. Duplicate credit is blocked.');
                }

                $fee = av_recon_fee($conn, $amount);
                $net = round($amount - $fee, 2);
                if ($net <= 0) {
                    throw new RuntimeException('The calculated net credit is not positive.');
                }

                $updateApproved = $conn->prepare(
                    "UPDATE paybill_reconciliation
                     SET credit_status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_reason = ?
                     WHERE id = ? AND credit_status = ?"
                );
                $updateApproved->bind_param('isis', $adminId, $reason, $reconciliationId, $currentStatus);
                $updateApproved->execute();
                if ($updateApproved->affected_rows !== 1) {
                    $updateApproved->close();
                    throw new RuntimeException('The reconciliation approval could not be recorded.');
                }
                $updateApproved->close();

                $checkoutId = 'PULL_' . (string) $item['trans_id'];
                $merchantRequestId = 'ADMIN_RECONCILIATION';
                $insertTopup = $conn->prepare(
                    "INSERT INTO b2c_topup_transactions
                     (user_id, wallet_id, checkout_request_id, merchant_request_id, phone_number,
                      amount, status, receipt_number, result_code, result_desc, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, 'completed', ?, 0, 'Admin-approved PayBill reconciliation', NOW())"
                );
                $insertTopup->bind_param('issssds', $userId, $walletRef, $checkoutId, $merchantRequestId, $senderPhone, $amount, $item['trans_id']);
                $insertTopup->execute();
                $insertTopup->close();

                $why = null;
                $applied = av_wallet_apply(
                    $conn,
                    $userId,
                    $net,
                    'topup_credit',
                    'pull',
                    (string) $item['trans_id'],
                    'Admin-approved PayBill reconciliation ' . (string) $item['trans_id'],
                    false,
                    $why
                );
                if (!$applied) {
                    throw new RuntimeException('Wallet ledger rejected the credit (' . ($why ?? 'unknown') . ').');
                }

                $finish = $conn->prepare(
                    "UPDATE paybill_reconciliation
                     SET credit_status = 'credited', credited_at = NOW(),
                         credit_attempts = credit_attempts + 1
                     WHERE id = ? AND credit_status = 'approved'"
                );
                $finish->bind_param('i', $reconciliationId);
                $finish->execute();
                if ($finish->affected_rows !== 1) {
                    $finish->close();
                    throw new RuntimeException('The final reconciliation state could not be saved.');
                }
                $finish->close();
                $conn->commit();

                try {
                    $profileStmt = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
                    $profileStmt->bind_param('i', $userId);
                    $profileStmt->execute();
                    $profile = $profileStmt->get_result()->fetch_assoc() ?: [];
                    $profileStmt->close();
                    if (!empty($profile['email'])) {
                        av_notify_lifecycle(
                            (string) $profile['email'],
                            (string) ($profile['username'] ?? 'Customer'),
                            'AvenPay PayBill deposit reconciled',
                            'Your PayBill wallet deposit was credited',
                            'AvenPay reviewed and credited your PayBill deposit.',
                            ['M-Pesa receipt' => (string) $item['trans_id'], 'Gross amount' => 'KES ' . number_format($amount, 2), 'Fee' => 'KES ' . number_format($fee, 2), 'Net credited' => 'KES ' . number_format($net, 2), 'Review reason' => $reason],
                            'default',
                            'View wallet',
                            'https://avenpay.co.ke/wallet-token.php',
                            'paybill-reconciliation-credit:' . $reconciliationId
                        );
                    }
                } catch (Throwable $notifyError) {
                    error_log('AvenPay PayBill reconciliation notification failed for record ' . $reconciliationId);
                }

                $message = 'PayBill deposit approved and credited to the wallet ledger.';
                $messageType = 'success';
            }
        } catch (Throwable $e) {
            $conn->rollback();
            $message = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The reconciliation action could not be completed. Check the application error log.';
            error_log('AvenPay PayBill reconciliation review failed: ' . get_class($e));
        }
    }
}

$filter = (string) ($_GET['status'] ?? 'ineligible');
$filters = ['unmatched', 'ineligible', 'awaiting_review', 'approved', 'credited', 'rejected', 'all'];
if (!in_array($filter, $filters, true)) $filter = 'ineligible';
$sql = "SELECT p.id, p.trans_id, p.user_id, p.wallet_id_received, p.sender_phone,
               p.amount, p.credit_status, p.reason, p.reviewed_by, p.reviewed_at,
               p.review_reason, p.created_at, p.credited_at, l.trans_type, l.trans_time,
               u.username, u.email
        FROM paybill_reconciliation p
        INNER JOIN paybill_logs l ON l.trans_id = p.trans_id
        LEFT JOIN users u ON u.id = p.user_id";
if ($filter === 'all') {
    $result = $conn->query($sql . " ORDER BY p.created_at DESC, p.id DESC LIMIT 300");
} else {
    $stmt = $conn->prepare($sql . " WHERE p.credit_status = ? ORDER BY p.created_at DESC, p.id DESC LIMIT 300");
    $stmt->bind_param('s', $filter);
    $stmt->execute();
    $result = $stmt->get_result();
}
$rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
if (isset($stmt) && $stmt instanceof mysqli_stmt) $stmt->close();

function av_paybill_recon_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>PayBill Reconciliation - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
<main class="mx-auto max-w-7xl px-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div><h1 class="text-2xl font-bold">PayBill reconciliation</h1><p class="mt-1 text-sm text-slate-400">Unmatched or ineligible deposits are not credited automatically. Manual approval rechecks the active wallet reservation and sender-phone policy before crediting.</p></div>
        <a href="/admin/dashboard.php" class="text-sm text-teal-300">Back to dashboard</a>
    </div>
    <?php if ($message !== ''): ?><div class="mt-5 rounded-xl border p-3 text-sm <?= $messageType === 'success' ? 'border-emerald-700 bg-emerald-950 text-emerald-200' : 'border-rose-700 bg-rose-950 text-rose-200' ?>"><?= av_paybill_recon_h($message) ?></div><?php endif; ?>
    <nav class="mt-6 flex flex-wrap gap-2 text-xs">
        <?php foreach ($filters as $status): ?><a class="rounded-lg border border-slate-700 px-3 py-2 <?= $filter === $status ? 'bg-teal-700 text-white' : 'text-slate-300' ?>" href="?status=<?= rawurlencode($status) ?>"><?= av_paybill_recon_h(ucwords(str_replace('_', ' ', $status))) ?></a><?php endforeach; ?>
    </nav>
    <div class="mt-5 space-y-4">
    <?php foreach ($rows as $row): ?>
        <section class="rounded-xl border border-slate-800 bg-slate-900 p-5">
            <div class="flex flex-wrap justify-between gap-3">
                <div><h2 class="font-mono text-lg font-bold"><?= av_paybill_recon_h((string) $row['trans_id']) ?></h2><p class="mt-1 text-xs text-slate-400">User #<?= (int) ($row['user_id'] ?? 0) ?> · <?= av_paybill_recon_h((string) ($row['username'] ?? 'Unmatched')) ?> · <?= av_paybill_recon_h((string) ($row['email'] ?? '')) ?></p></div>
                <span class="h-fit rounded-full border border-slate-700 px-3 py-1 text-xs"><?= av_paybill_recon_h(ucwords(str_replace('_', ' ', (string) $row['credit_status']))) ?></span>
            </div>
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-xs text-slate-500">Wallet reference</dt><dd class="font-mono"><?= av_paybill_recon_h((string) $row['wallet_id_received']) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Sender</dt><dd><?= av_paybill_recon_h((string) $row['sender_phone']) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Amount</dt><dd>KES <?= number_format((float) $row['amount'], 2) ?></dd></div>
                <div><dt class="text-xs text-slate-500">Transaction type / date</dt><dd><?= av_paybill_recon_h((string) $row['trans_type']) ?> · <?= av_paybill_recon_h((string) $row['trans_time']) ?></dd></div>
            </dl>
            <?php if (!empty($row['reason'])): ?><p class="mt-3 text-sm text-amber-200">System reason: <?= av_paybill_recon_h((string) $row['reason']) ?></p><?php endif; ?>
            <?php if (!empty($row['review_reason'])): ?><p class="mt-2 text-sm text-slate-300">Admin review: <?= av_paybill_recon_h((string) $row['review_reason']) ?></p><?php endif; ?>
            <?php if (in_array($row['credit_status'], ['unmatched', 'ineligible', 'awaiting_review'], true)): ?>
                <form method="post" class="mt-5 grid gap-3 border-t border-slate-800 pt-4 md:grid-cols-4">
                    <input type="hidden" name="csrf_token" value="<?= av_paybill_recon_h($csrf) ?>"><input type="hidden" name="reconciliation_id" value="<?= (int) $row['id'] ?>">
                    <label class="grid gap-1 text-xs text-slate-400 md:col-span-3">Review reason (required)<textarea name="reason" maxlength="4000" required rows="2" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white"></textarea></label>
                    <div class="flex flex-col justify-end gap-2">
                        <?php if (!empty($row['user_id'])): ?><button type="submit" name="decision" value="approve_credit" class="rounded-lg bg-emerald-700 px-3 py-2 text-xs font-bold text-white">Recheck &amp; approve credit</button><?php endif; ?>
                        <button type="submit" name="decision" value="reject" class="rounded-lg bg-rose-800 px-3 py-2 text-xs font-bold text-white">Reject deposit</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <?php if (!$rows): ?><p class="rounded-xl border border-slate-800 p-6 text-sm text-slate-400">No reconciliation records in this view.</p><?php endif; ?>
    </div>
</main>
</body></html>
