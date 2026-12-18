<?php
session_start();
require_once __DIR__ . '/database_config/db.php';
require_once __DIR__ . '/lib/notifications.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: /login.php');
    exit;
}

$user_id = (int) $_SESSION['user_id'];
if ($user_id < 1) {
    http_response_code(401);
    exit('Authentication required.');
}
if (empty($_SESSION['wallet_token_csrf'])) {
    $_SESSION['wallet_token_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['wallet_token_csrf'];
$message = '';
$messageType = 'error';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $requestedWalletId = strtoupper(trim((string) ($_POST['wallet_id'] ?? '')));

    if ($postedToken === '' || !hash_equals($csrfToken, $postedToken)) {
        $message = 'Security check failed. Refresh the page and try again.';
    } elseif (!preg_match('/^[A-Z0-9]{6,50}$/D', $requestedWalletId)) {
        $message = 'Choose a wallet ID using 6 to 50 letters or numbers only.';
    } else {
        $transactionStarted = false;
        try {
            $conn->begin_transaction();
            $transactionStarted = true;

            $userLock = $conn->prepare(
                "SELECT active_wallet_reservation_id FROM users WHERE id = ? FOR UPDATE"
            );
            $userLock->bind_param('i', $user_id);
            $userLock->execute();
            $lockedUser = $userLock->get_result()->fetch_assoc();
            $userLock->close();

            if (!$lockedUser) {
                throw new RuntimeException('Account not found.');
            }
            if ((int) ($lockedUser['active_wallet_reservation_id'] ?? 0) > 0) {
                throw new RuntimeException('Your account already has an active wallet ID.');
            }

            $kycStmt = $conn->prepare(
                "SELECT id, status FROM merchant_kyc_submissions
                 WHERE user_id = ? ORDER BY version_no DESC LIMIT 1 FOR UPDATE"
            );
            $kycStmt->bind_param('i', $user_id);
            $kycStmt->execute();
            $kyc = $kycStmt->get_result()->fetch_assoc();
            $kycStmt->close();

            if (!$kyc || $kyc['status'] !== 'approved') {
                throw new RuntimeException('Your latest merchant KYC application must be approved first.');
            }

            $screenStmt = $conn->prepare(
                "SELECT ms.id, ms.merchant_name_snapshot
                 FROM settlements s
                 INNER JOIN merchant_name_screenings ms
                    ON ms.settlement_id = s.id
                   AND ms.revision_no = (
                       SELECT MAX(ms2.revision_no)
                       FROM merchant_name_screenings ms2
                       WHERE ms2.settlement_id = s.id
                   )
                 WHERE s.user_id = ? AND ms.status = 'approved'
                 ORDER BY ms.reviewed_at DESC, ms.id DESC
                 LIMIT 1 FOR UPDATE"
            );
            $screenStmt->bind_param('i', $user_id);
            $screenStmt->execute();
            $screening = $screenStmt->get_result()->fetch_assoc();
            $screenStmt->close();

            if (!$screening) {
                throw new RuntimeException('At least one current settlement merchant name must pass screening first.');
            }

            $pendingStmt = $conn->prepare(
                "SELECT id FROM wallet_id_reservations
                 WHERE user_id = ? AND status = 'pending_review'
                 LIMIT 1 FOR UPDATE"
            );
            $pendingStmt->bind_param('i', $user_id);
            $pendingStmt->execute();
            $pending = $pendingStmt->get_result()->fetch_assoc();
            $pendingStmt->close();

            if ($pending) {
                throw new RuntimeException('You already have a wallet ID request awaiting review.');
            }

            $flags = json_encode([
                'source' => 'customer_wallet_token_page',
                'kyc_submission_id' => (int) $kyc['id'],
                'merchant_screening_id' => (int) $screening['id']
            ], JSON_UNESCAPED_SLASHES);

            $insert = $conn->prepare(
                "INSERT INTO wallet_id_reservations
                    (user_id, wallet_id, normalized_wallet_id, reservation_type, status, flags_json)
                 VALUES (?, ?, ?, 'customer_request', 'pending_review', ?)"
            );
            $insert->bind_param('isss', $user_id, $requestedWalletId, $requestedWalletId, $flags);
            if (!$insert->execute()) {
                throw new RuntimeException('The wallet ID request could not be saved.');
            }
            $reservationId = (int) $insert->insert_id;
            $insert->close();
            $conn->commit();
            $transactionStarted = false;

            $message = 'Your wallet ID request has been submitted for administrator review.';
            $messageType = 'success';

            try {
                $userStmt = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
                $userStmt->bind_param('i', $user_id);
                $userStmt->execute();
                $user = $userStmt->get_result()->fetch_assoc() ?: [];
                $userStmt->close();
                if (!empty($user['email'])) {
                    av_notify_lifecycle(
                        (string) $user['email'],
                        (string) ($user['username'] ?? 'Customer'),
                        'AvenPay wallet ID request received',
                        'Your wallet ID request is under review',
                        'We received your requested wallet ID. It will not become active until an administrator approves it.',
                        ['Requested wallet ID' => $requestedWalletId, 'Request reference' => (string) $reservationId],
                        'default',
                        'View wallet ID status',
                        'https://avenpay.co.ke/wallet-token.php',
                        'wallet-id-request:' . $reservationId
                    );
                }
            } catch (Throwable $notifyError) {
                error_log('AvenPay wallet reservation notification failed for request ' . $reservationId);
            }
        } catch (Throwable $e) {
            if ($transactionStarted) {
                $conn->rollback();
            }
            if ($e instanceof mysqli_sql_exception && (int) $e->getCode() === 1062) {
                $message = 'That wallet ID is already reserved. Choose another ID.';
            } elseif ($e instanceof RuntimeException) {
                $message = $e->getMessage();
            } else {
                $message = 'The wallet ID request could not be saved. Please try again.';
                error_log('AvenPay wallet ID request failed for user ' . $user_id . ': ' . get_class($e));
            }
        }
    }
}

$userQuery = $conn->prepare(
    "SELECT wallet_id, active_wallet_reservation_id, username, email
     FROM users WHERE id = ? LIMIT 1"
);
$userQuery->bind_param('i', $user_id);
$userQuery->execute();
$userData = $userQuery->get_result()->fetch_assoc();
$userQuery->close();

if (!$userData) {
    http_response_code(404);
    exit('Account not found.');
}

$legacyWalletId = trim((string) ($userData['wallet_id'] ?? ''));
$activeWalletId = '';
$activeReservationId = (int) ($userData['active_wallet_reservation_id'] ?? 0);

if ($activeReservationId > 0) {
    $reservationStmt = $conn->prepare(
        "SELECT wallet_id FROM wallet_id_reservations
         WHERE id = ? AND user_id = ? AND status = 'approved'
         LIMIT 1"
    );
    $reservationStmt->bind_param('ii', $activeReservationId, $user_id);
    $reservationStmt->execute();
    $reservation = $reservationStmt->get_result()->fetch_assoc();
    $reservationStmt->close();

    if (
        $reservation
        && $legacyWalletId !== ''
        && hash_equals(strtoupper(trim((string) $reservation['wallet_id'])), strtoupper($legacyWalletId))
    ) {
        $activeWalletId = $legacyWalletId;
    }
}
$currentWalletId = $activeWalletId;

$latestKyc = null;
$kycStmt = $conn->prepare(
    "SELECT id, status FROM merchant_kyc_submissions
     WHERE user_id = ? ORDER BY version_no DESC LIMIT 1"
);
$kycStmt->bind_param('i', $user_id);
$kycStmt->execute();
$latestKyc = $kycStmt->get_result()->fetch_assoc() ?: null;
$kycStmt->close();
$kycApproved = $latestKyc && $latestKyc['status'] === 'approved';

$approvedScreening = null;
$screenStmt = $conn->prepare(
    "SELECT ms.id, ms.merchant_name_snapshot
     FROM settlements s
     INNER JOIN merchant_name_screenings ms
        ON ms.settlement_id = s.id
       AND ms.revision_no = (
           SELECT MAX(ms2.revision_no)
           FROM merchant_name_screenings ms2
           WHERE ms2.settlement_id = s.id
       )
     WHERE s.user_id = ? AND ms.status = 'approved'
     ORDER BY ms.reviewed_at DESC, ms.id DESC
     LIMIT 1"
);
$screenStmt->bind_param('i', $user_id);
$screenStmt->execute();
$approvedScreening = $screenStmt->get_result()->fetch_assoc() ?: null;
$screenStmt->close();

$pendingReservation = null;
$pendingStmt = $conn->prepare(
    "SELECT id, wallet_id, created_at FROM wallet_id_reservations
     WHERE user_id = ? AND status = 'pending_review'
     ORDER BY created_at DESC LIMIT 1"
);
$pendingStmt->bind_param('i', $user_id);
$pendingStmt->execute();
$pendingReservation = $pendingStmt->get_result()->fetch_assoc() ?: null;
$pendingStmt->close();

$canRequestWalletId = $currentWalletId === ''
    && $kycApproved
    && $approvedScreening !== null
    && $pendingReservation === null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" href="/brand/avenpay-icon.svg?v=3" sizes="any">
    <link rel="icon" href="/icon.png?v=3" type="image/png">
    <link rel="apple-touch-icon" href="/icon.png?v=3">
    <meta name="theme-color" content="#ffffff">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Wallet Token - AvenPay</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        .glass-card { background: rgba(248, 250, 252, 0.98); border: 1px solid rgba(15, 23, 42, 0.1); }
    </style>
</head>
<body class="bg-slate-50 text-slate-800 font-sans antialiased min-h-screen flex flex-col justify-between">

    <div id="copyToast" class="fixed bottom-16 right-6 z-50 transform translate-y-10 opacity-0 transition-all duration-300 bg-white border border-emerald-500/30 text-emerald-700 px-3 py-1.5 rounded-lg shadow-xl flex items-center gap-1.5 text-[10px] font-medium">
        <i id="toastIcon" class="iclass fa-solid fa-circle-check text-emerald-600 text-[10px]"></i>
        <span id="toastText">Token copied!</span>
    </div>

    <?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/header.php'; ?>

    <main class="flex-1 flex items-center justify-center p-4 my-6">
        <div class="w-full max-w-lg glass-card rounded-2xl p-6 shadow-2xl border border-slate-200">
            
            <div class="flex items-center space-x-3 mb-4 border-b border-slate-200 pb-4">
                <div class="w-10 h-10 rounded-xl bg-teal-500/10 border border-teal-500/30 flex items-center justify-center text-teal-600">
                    <i class="iclass fa-solid fa-id-card text-lg"></i>
                </div>
                <div>
                    <h1 class="text-base font-bold text-slate-900 tracking-wide">Wallet Token</h1>
                    <p class="text-xs text-slate-500">Choose a unique wallet ID for your AvenPay account</p>
                </div>
            </div>

            <div class="mb-5 p-3 rounded-xl bg-teal-50 border border-teal-200 text-teal-900 text-xs space-y-1.5">
                <div class="flex items-start space-x-2">
                    <i class="iclass fa-solid fa-circle-info mt-0.5 text-teal-600"></i>
                    <span><strong>C2B Transactions:</strong> Money settled through this token credits directly to your B2C wallet account balance.</span>
                </div>
                <div class="flex items-start space-x-2">
                    <i class="iclass fa-solid fa-circle-info mt-0.5 text-teal-600"></i>
                    <span><strong>B2C Transactions:</strong> Used for assigning and processing withdrawals/disbursements from your account.</span>
                </div>
            </div>

            <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-3">
                <div>
                    <p class="text-xs font-bold text-slate-800">Manual PayBill funding phones</p>
                    <p class="mt-1 text-[11px] text-slate-500">Request approval for additional sender numbers before using them to fund your wallet.</p>
                </div>
                <a href="/user/funding-phones.php" class="rounded-lg bg-teal-700 px-3 py-2 text-[11px] font-bold text-white hover:bg-teal-800">Manage funding phones</a>
            </div>

            <?php if ($message !== ''): ?>
                <div class="mb-4 rounded-xl border px-3 py-3 text-xs font-semibold <?= $messageType === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800' ?>" role="status">
                    <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($currentWalletId !== ''): ?>
                <div class="p-4 rounded-xl bg-white border border-slate-200 flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <span class="block text-[11px] text-slate-500 font-medium">Your Wallet ID</span>
                        <span id="activeTokenDisplay" class="text-base font-mono font-bold text-teal-700 break-all"><?= htmlspecialchars($currentWalletId, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <button type="button" onclick="copyActiveToken()" title="Copy Wallet ID" class="shrink-0 w-9 h-9 rounded-lg bg-slate-100 border border-slate-300 text-slate-600 hover:text-teal-700 flex items-center justify-center transition text-xs cursor-pointer">
                        <i id="copyIcon" class="iclass fa-regular fa-copy"></i>
                    </button>
                </div>
                <div class="mt-4 text-center">
                    <p class="text-[11px] text-slate-500 italic">This wallet ID is permanently assigned to your account and cannot be changed or regenerated.</p>
                </div>
            <?php else: ?>
                <?php if ($pendingReservation): ?>
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-900">
                        <p class="text-sm font-bold">Wallet ID request awaiting review</p>
                        <p class="mt-2 text-xs">Requested ID: <strong><?= htmlspecialchars((string) $pendingReservation['wallet_id'], ENT_QUOTES, 'UTF-8') ?></strong></p>
                        <p class="mt-1 text-xs">Request #<?= (int) $pendingReservation['id'] ?> · <?= htmlspecialchars((string) $pendingReservation['created_at'], ENT_QUOTES, 'UTF-8') ?></p>
                        <p class="mt-2 text-xs">The requested ID is not active and cannot receive PayBill funds until it is approved.</p>
                    </div>
                <?php elseif ($canRequestWalletId): ?>
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900">
                        <p class="text-sm font-bold">KYC and merchant-name screening approved</p>
                        <p class="mt-2 text-xs">Choose a unique wallet ID. It will remain inactive until administrator approval.</p>
                    </div>
                    <form method="post" class="mt-4 space-y-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <label class="block text-xs font-semibold text-slate-600">
                            Requested wallet ID
                            <input type="text" name="wallet_id" minlength="6" maxlength="50" pattern="[A-Za-z0-9]{6,50}" autocomplete="off" required
                                   class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-3 font-mono text-sm uppercase tracking-wider text-slate-900"
                                   placeholder="e.g. AVENPAY2026">
                        </label>
                        <p class="text-[11px] text-slate-500">Use 6–50 letters or numbers. The ID must be globally unique.</p>
                        <button type="submit" class="w-full rounded-xl bg-teal-600 px-4 py-3 text-xs font-bold text-white hover:bg-teal-700">Submit wallet ID request</button>
                    </form>
                <?php else: ?>
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-900">
                        <p class="text-sm font-bold">Merchant verification required</p>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-xs">
                            <li><?= $kycApproved ? 'Merchant KYC approved' : 'Merchant KYC approval is required' ?></li>
                            <li><?= $approvedScreening ? 'A current settlement merchant name is approved' : 'A current settlement merchant name must pass screening' ?></li>
                        </ul>
                        <a href="/kyc/" class="mt-4 inline-flex items-center justify-center rounded-xl bg-teal-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-teal-700">
                            View merchant verification
                        </a>
                    </div>
                <?php endif; ?>
            <?php endif; ?>


        </div>
    </main>

    <?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/footer.php'; ?>

    <script>
        const activeToken = <?= json_encode($currentWalletId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        async function copyActiveToken() {
            if (!activeToken) return;

            let copied = false;
            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(activeToken);
                    copied = true;
                }
            } catch (error) {
                copied = false;
            }

            // Fallback for browsers or permission policies that block Clipboard API.
            if (!copied) {
                const field = document.createElement('textarea');
                field.value = activeToken;
                field.setAttribute('readonly', '');
                field.style.position = 'fixed';
                field.style.opacity = '0';
                field.style.pointerEvents = 'none';
                document.body.appendChild(field);
                field.focus();
                field.select();
                field.setSelectionRange(0, field.value.length);
                try {
                    copied = document.execCommand('copy');
                } catch (error) {
                    copied = false;
                }
                field.remove();
            }

            const icon = document.getElementById('copyIcon');
            if (copied) {
                icon.className = 'iclass fa-solid fa-check text-emerald-600';
                showToast('Wallet ID copied to clipboard!', 'success');
            } else {
                icon.className = 'iclass fa-regular fa-copy';
                showToast('Copy was blocked. Select the Wallet ID and copy it manually.', 'error');
            }
            setTimeout(() => {
                icon.className = 'iclass fa-regular fa-copy';
            }, 2000);
        }

        function showToast(message, type = 'success') {
            const toast = document.getElementById('copyToast');
            const toastText = document.getElementById('toastText');
            const toastIcon = document.getElementById('toastIcon');

            toastText.innerText = message;
            if (type === 'success') {
                toast.className = "fixed bottom-16 right-6 z-50 transform opacity-100 transition-all duration-300 bg-white border border-emerald-500/30 text-emerald-700 px-3 py-1.5 rounded-lg shadow-xl flex items-center gap-1.5 text-[10px] font-medium";
                toastIcon.className = "iclass fa-solid fa-circle-check text-emerald-600 text-[10px]";
            } else {
                toast.className = "fixed bottom-16 right-6 z-50 transform opacity-100 transition-all duration-300 bg-white border border-rose-500/30 text-rose-700 px-3 py-1.5 rounded-lg shadow-xl flex items-center gap-1.5 text-[10px] font-medium";
                toastIcon.className = "iclass fa-solid fa-triangle-exclamation text-rose-600 text-[10px]";
            }

            setTimeout(() => {
                toast.classList.add('translate-y-10', 'opacity-0');
            }, 5000);
        }
    </script>
</body>
</html>