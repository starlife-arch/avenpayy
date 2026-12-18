<?php
declare(strict_types=1);

require_once __DIR__ . '/../user/auth.php';
require_once __DIR__ . '/../lib/phone_verification.php';
require_once __DIR__ . '/../lib/notifications.php';

$userId = (int) $current_user_id;
if (empty($_SESSION['approved_funding_phone_csrf'])) {
    $_SESSION['approved_funding_phone_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['approved_funding_phone_csrf'];
$message = '';
$messageType = 'error';

$eligibility = $conn->prepare(
    "SELECT u.active_wallet_reservation_id,
            r.status AS reservation_status,
            (SELECT k.status FROM merchant_kyc_submissions k
             WHERE k.user_id = u.id ORDER BY k.version_no DESC LIMIT 1) AS kyc_status
     FROM users u
     LEFT JOIN wallet_id_reservations r
       ON r.id = u.active_wallet_reservation_id AND r.user_id = u.id
     WHERE u.id = ? LIMIT 1"
);
$eligibility->bind_param('i', $userId);
$eligibility->execute();
$account = $eligibility->get_result()->fetch_assoc() ?: [];
$eligibility->close();

$canManage = (int) ($account['active_wallet_reservation_id'] ?? 0) > 0
    && ($account['reservation_status'] ?? '') === 'approved'
    && ($account['kyc_status'] ?? '') === 'approved';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $phone = av_phone_normalize_kenya((string) ($_POST['phone_number'] ?? ''));
    if ($postedCsrf === '' || !hash_equals($csrf, $postedCsrf)) {
        $message = 'Security check failed. Refresh the page and try again.';
    } elseif (!$canManage) {
        $message = 'An approved merchant KYC application and active approved wallet ID are required.';
    } elseif ($phone === null) {
        $message = 'Enter a valid Kenyan mobile number, for example 0712345678.';
    } else {
        try {
            $stmt = $conn->prepare(
                "INSERT INTO approved_funding_phones (user_id, phone_number, status)
                 VALUES (?, ?, 'pending_review')"
            );
            $stmt->bind_param('is', $userId, $phone);
            $stmt->execute();
            $requestId = (int) $stmt->insert_id;
            $stmt->close();
            $message = 'Funding phone submitted. It cannot fund your wallet until AvenPay approves it.';
            $messageType = 'success';
            try {
                $who = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
                $who->bind_param('i', $userId);
                $who->execute();
                $profile = $who->get_result()->fetch_assoc() ?: [];
                $who->close();
                if (!empty($profile['email'])) {
                    av_notify_lifecycle(
                        (string) $profile['email'],
                        (string) ($profile['username'] ?? 'Customer'),
                        'AvenPay funding phone submitted',
                        'Your funding phone is awaiting review',
                        'We received your request. The number is not approved and PayBill deposits from it will not be credited automatically until review is completed.',
                        ['Phone number' => $phone, 'Request reference' => (string) $requestId],
                        'default',
                        'View funding phones',
                        'https://avenpay.co.ke/user/funding-phones.php',
                        'funding-phone-request:' . $requestId
                    );
                }
            } catch (Throwable $notifyError) {
                error_log('AvenPay funding phone submission notification failed.');
            }
        } catch (mysqli_sql_exception $e) {
            if ((int) $e->getCode() === 1062) {
                $message = 'This phone number already has a funding-phone record on your account. Contact support if it needs review again.';
            } else {
                $message = 'The funding phone request could not be saved. Please try again.';
                error_log('AvenPay funding phone request failed: ' . (int) $e->getCode());
            }
        }
    }
}

$list = $conn->prepare(
    "SELECT id, phone_number, status, requested_at, reviewed_at, review_reason
     FROM approved_funding_phones WHERE user_id = ?
     ORDER BY requested_at DESC, id DESC"
);
$list->bind_param('i', $userId);
$list->execute();
$phones = $list->get_result()->fetch_all(MYSQLI_ASSOC);
$list->close();

function av_funding_phone_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Approved Funding Phones - AvenPay</title>
<script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/header.php'; ?>
<main class="mx-auto max-w-3xl px-4 py-8">
    <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h1 class="text-xl font-bold">Approved funding phones</h1>
        <p class="mt-2 text-sm text-slate-600">Only phone numbers explicitly approved by AvenPay may be used for manual PayBill wallet funding. A submitted or pending number is not approved.</p>
        <?php if ($message !== ''): ?>
            <div class="mt-4 rounded-lg border p-3 text-sm <?= $messageType === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800' ?>"><?= av_funding_phone_h($message) ?></div>
        <?php endif; ?>
        <?php if (!$canManage): ?>
            <div class="mt-5 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Approved merchant KYC and an active approved wallet ID are required before requesting additional funding phones.</div>
        <?php else: ?>
            <form method="post" class="mt-5 flex flex-col gap-3 sm:flex-row">
                <input type="hidden" name="csrf_token" value="<?= av_funding_phone_h($csrf) ?>">
                <label class="flex-1 text-sm font-medium">Kenyan mobile number
                    <input name="phone_number" required maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0712345678" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-3">
                </label>
                <button class="self-end rounded-lg bg-teal-700 px-5 py-3 text-sm font-bold text-white" type="submit">Request approval</button>
            </form>
            <p class="mt-2 text-xs text-slate-500">AvenPay may request supporting evidence before approval. Do not use a number you are not authorized to use.</p>
        <?php endif; ?>
        <div class="mt-7 border-t border-slate-200 pt-5">
            <h2 class="font-semibold">Your funding-phone records</h2>
            <div class="mt-3 space-y-3">
                <?php foreach ($phones as $phone): ?>
                    <article class="rounded-lg border border-slate-200 p-4">
                        <div class="flex flex-wrap justify-between gap-2">
                            <strong class="font-mono"><?= av_funding_phone_h((string) $phone['phone_number']) ?></strong>
                            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs"><?= av_funding_phone_h(ucwords(str_replace('_', ' ', (string) $phone['status']))) ?></span>
                        </div>
                        <p class="mt-2 text-xs text-slate-500">Requested <?= av_funding_phone_h((string) $phone['requested_at']) ?><?= !empty($phone['reviewed_at']) ? ' · Reviewed ' . av_funding_phone_h((string) $phone['reviewed_at']) : '' ?></p>
                        <?php if (!empty($phone['review_reason'])): ?><p class="mt-2 text-sm text-slate-600"><?= av_funding_phone_h((string) $phone['review_reason']) ?></p><?php endif; ?>
                        <?php if ($phone['status'] !== 'approved'): ?><p class="mt-2 text-xs text-amber-700">This number is not authorized to credit wallet deposits.</p><?php endif; ?>
                    </article>
                <?php endforeach; ?>
                <?php if (!$phones): ?><p class="text-sm text-slate-500">No funding phones have been submitted.</p><?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/footer.php'; ?>
</body>
</html>
