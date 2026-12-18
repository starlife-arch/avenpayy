<?php
// profile.php
session_start();
require_once 'database_config/db.php';
require_once __DIR__ . '/lib/customer_mfa.php';
require_once __DIR__ . '/lib/mailer.php';

// Access Control: Ensure user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];

// Fetch current user details
$userQuery = $conn->prepare("SELECT username, email, phone_number, status, created_at, b2c_withdrawal_pin, password FROM users WHERE id = ?");
$userQuery->bind_param("i", $user_id);
$userQuery->execute();
$userData = $userQuery->get_result()->fetch_assoc();
$userQuery->close();

$username   = htmlspecialchars($userData['username'] ?? 'User');
$email      = $userData['email'] ?? '';
$phone      = $userData['phone_number'] ?? '';
$status     = htmlspecialchars($userData['status'] ?? 'active');
$currentHashedPin = $userData['b2c_withdrawal_pin'] ?? null;
$hasPin     = !empty($currentHashedPin);
$passwordHash = (string)($userData['password'] ?? '');
$contactCsrfToken = av_customer_mfa_csrf_token();

// Handle AJAX Requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    // --- HANDLE PIN UPDATE / CHANGE ---
    if ($action === 'update_pin') {
        $currentPin = trim($_POST['current_withdrawal_pin'] ?? '');
        $pin        = trim($_POST['withdrawal_pin'] ?? '');
        $confirmPin = trim($_POST['confirm_withdrawal_pin'] ?? '');

        // If PIN is already set, require and verify current PIN
        if ($hasPin) {
            if (empty($currentPin) || !preg_match('/^\d{4}$/', $currentPin)) {
                echo json_encode(['status' => 'error', 'message' => 'Please enter your current 4-digit PIN.']);
                exit();
            }
            if (!password_verify($currentPin, $currentHashedPin)) {
                echo json_encode(['status' => 'error', 'message' => 'Current PIN is incorrect.']);
                exit();
            }
        }

        if (!preg_match('/^\d{4}$/', $pin)) {
            echo json_encode(['status' => 'error', 'message' => 'New PIN must be strictly 4 numeric digits.']);
            exit();
        }

        if ($pin !== $confirmPin) {
            echo json_encode(['status' => 'error', 'message' => 'New PIN confirmation does not match.']);
            exit();
        }

        $hashedPin = password_hash($pin, PASSWORD_BCRYPT);
        $stmt = $conn->prepare("UPDATE users SET b2c_withdrawal_pin = ? WHERE id = ?");
        $stmt->bind_param("si", $hashedPin, $user_id);

        if ($stmt->execute()) {
            echo json_encode(['status' => 'success', 'message' => 'Withdrawal PIN successfully updated!']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $conn->error]);
        }
        $stmt->close();
        exit();
    }

    // --- SECURE EMAIL CHANGE / BLOCK UNSUPPORTED PHONE CHANGE ---
    if ($action === 'update_contact') {
        if (!av_customer_mfa_csrf_valid()) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Your security token expired. Refresh the page and try again.']);
            exit();
        }

        $updateType = trim((string)($_POST['update_type'] ?? ''));

        if ($updateType === 'phone') {
            echo json_encode([
                'status' => 'error',
                'message' => 'Phone-number changes are temporarily unavailable until SMS verification is configured.'
            ]);
            exit();
        }

        if ($updateType !== 'email') {
            echo json_encode(['status' => 'error', 'message' => 'Invalid update type.']);
            exit();
        }

        av_rate_limit_or_die('contact_email_change', 3, 3600, (string)$user_id);

        $oldValue = trim((string)($_POST['old_value'] ?? ''));
        $newEmail = trim((string)($_POST['new_value'] ?? ''));
        $password = (string)($_POST['account_password'] ?? '');
        $totpCode = preg_replace('/\s+/', '', (string)($_POST['totp_code'] ?? ''));

        if (!hash_equals((string)$email, $oldValue)) {
            echo json_encode(['status' => 'error', 'message' => 'Current email confirmation does not match.']);
            exit();
        }

        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 255) {
            echo json_encode(['status' => 'error', 'message' => 'Enter a valid email address.']);
            exit();
        }

        if (strcasecmp($newEmail, (string)$email) === 0) {
            echo json_encode(['status' => 'error', 'message' => 'The new email address must be different from your current email.']);
            exit();
        }

        if ($password === '' || $passwordHash === '' || !password_verify($password, $passwordHash)) {
            echo json_encode(['status' => 'error', 'message' => 'Your account password is incorrect.']);
            exit();
        }

        if (!preg_match('/^\d{6}$/', $totpCode)) {
            echo json_encode(['status' => 'error', 'message' => 'Enter the current six-digit authenticator code.']);
            exit();
        }

        // Ensure the address is not already assigned to another account.
        $unique = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1");
        $unique->bind_param("si", $newEmail, $user_id);
        $unique->execute();
        $alreadyUsed = $unique->get_result()->fetch_assoc();
        $unique->close();

        if ($alreadyUsed) {
            echo json_encode(['status' => 'error', 'message' => 'That email address is already in use.']);
            exit();
        }

        av_customer_mfa_ensure_row($conn, (int)$user_id);
        $mfaState = av_customer_mfa_state($conn, (int)$user_id);

        if (
            !$mfaState ||
            empty($mfaState['totp_enabled_at']) ||
            empty($mfaState['totp_secret_encrypted'])
        ) {
            echo json_encode(['status' => 'error', 'message' => 'Enable your authenticator app before changing your email address.']);
            exit();
        }

        try {
            $secret = av_mfa_decrypt_secret((string)$mfaState['totp_secret_encrypted']);
            $matchedCounter = av_mfa_verify_totp($secret, $totpCode);
        } catch (Throwable $e) {
            error_log('AvenPay contact-change TOTP verification error: ' . $e->getMessage());
            $matchedCounter = null;
        }

        $lastCounter = $mfaState['last_totp_counter'] === null
            ? null
            : (int)$mfaState['last_totp_counter'];

        if ($matchedCounter === null || ($lastCounter !== null && $matchedCounter <= $lastCounter)) {
            echo json_encode(['status' => 'error', 'message' => 'Authenticator code is invalid or has already been used.']);
            exit();
        }

        // Atomically consume the TOTP counter to prevent replay.
        $consume = $conn->prepare(
            "UPDATE account_mfa
             SET last_totp_counter = ?
             WHERE account_type = 'customer'
               AND account_id = ?
               AND (last_totp_counter IS NULL OR last_totp_counter < ?)"
        );
        $counter = (int)$matchedCounter;
        $consume->bind_param("iii", $counter, $user_id, $counter);
        $consume->execute();
        $counterConsumed = $consume->affected_rows === 1;
        $consume->close();

        if (!$counterConsumed) {
            echo json_encode(['status' => 'error', 'message' => 'Authenticator code has already been used. Please wait for a new code.']);
            exit();
        }

        $tokenData = av_mfa_generate_email_token();
        $rawToken = $tokenData['token'];
        $tokenHash = $tokenData['hash'];

        try {
            $conn->begin_transaction();

            // Only one active pending contact-change request per account.
            $invalidate = $conn->prepare(
                "UPDATE customer_contact_change_tokens
                 SET used_at = NOW()
                 WHERE user_id = ? AND used_at IS NULL"
            );
            $invalidate->bind_param("i", $user_id);
            $invalidate->execute();
            $invalidate->close();

            $insert = $conn->prepare(
                "INSERT INTO customer_contact_change_tokens
                    (user_id, old_email, new_email, token_hash, expires_at)
                 VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))"
            );
            $insert->bind_param("isss", $user_id, $email, $newEmail, $tokenHash);
            $insert->execute();
            $insert->close();

            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('AvenPay contact-change request database error: ' . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'Unable to start the email-change request. Please try again.']);
            exit();
        }

        $appUrl = rtrim((string)av_env('APP_URL', ''), '/');
        if ($appUrl === '') {
            $invalidate = $conn->prepare(
                "UPDATE customer_contact_change_tokens SET used_at = NOW() WHERE token_hash = ? AND used_at IS NULL"
            );
            $invalidate->bind_param("s", $tokenHash);
            $invalidate->execute();
            $invalidate->close();

            error_log('AvenPay contact-change email not sent: APP_URL is missing.');
            echo json_encode(['status' => 'error', 'message' => 'Email verification is temporarily unavailable. Please contact support.']);
            exit();
        }

        $verifyUrl = $appUrl . '/user/verify-contact-email.php?token=' . rawurlencode($rawToken);
        $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');
        $safeName = htmlspecialchars((string)$username, ENT_QUOTES, 'UTF-8');
        $safeNewEmail = htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8');

        $html = '
            <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;color:#1f2937">
                <h2>AvenPay email change request</h2>
                <p>Hello ' . $safeName . ',</p>
                <p>A request was made to change the email address on your AvenPay account to <strong>' . $safeNewEmail . '</strong>.</p>
                <p>Your current email address will remain active until you verify the new address.</p>
                <p><a href="' . $safeUrl . '" style="display:inline-block;padding:12px 20px;background:#0d9488;color:#fff;text-decoration:none;border-radius:8px">Verify new email address</a></p>
                <p>This link expires in 30 minutes and can only be used once.</p>
                <p>If you did not make this request, you can ignore this email. Your current email address has not been changed.</p>
                <p>AvenPay Security</p>
            </div>';

        $mailError = null;
        $sent = av_send_mail(
            $newEmail,
            (string)$username,
            'Verify your new AvenPay email address',
            $html,
            $mailError,
            'security'
        );

        if (!$sent) {
            $invalidate = $conn->prepare(
                "UPDATE customer_contact_change_tokens SET used_at = NOW() WHERE token_hash = ? AND used_at IS NULL"
            );
            $invalidate->bind_param("s", $tokenHash);
            $invalidate->execute();
            $invalidate->close();

            error_log('AvenPay contact-change verification email failed: ' . (string)$mailError);
            echo json_encode(['status' => 'error', 'message' => 'We could not send the verification email. Please try again later.']);
            exit();
        }

        echo json_encode([
            'status' => 'success',
            'message' => 'Verification link sent to your new email address. Your current email remains active until you verify it.'
        ]);
        exit();
    }
}

// Masking helper functions
function maskEmailShort($email) {
    if (empty($email)) return 'N/A';
    $parts = explode('@', $email);
    if (count($parts) !== 2) return $email;
    $name = $parts[0];
    $len = strlen($name);
    if ($len <= 3) {
        $masked = substr($name, 0, 1) . '***';
    } else {
        $masked = substr($name, 0, 2) . '****' . substr($name, -1);
    }
    return $masked . '@' . $parts[1];
}

function maskPhoneShort($phone) {
    if (empty($phone)) return 'N/A';
    $len = strlen($phone);
    if ($len <= 6) return '****';
    return substr($phone, 0, 3) . '****' . substr($phone, -3);
}

$maskedEmail = maskEmailShort($email);
$maskedPhone = maskPhoneShort($phone);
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
    <title>My Profile - AvenPay</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        .glass-card { background: rgba(248, 250, 252, 0.98); border: 1px solid rgba(15, 23, 42, 0.1); }
        input { transition: all 0.2s; }
        input:focus { border-color: #0bcf9e; outline: none; }

        /* Hole Digits UI Styling */
        .pin-hole {
            width: 44px;
            height: 48px;
            border-radius: 12px;
            border: 2px solid rgba(15, 23, 42, 0.12);
            background: rgba(248, 250, 252, 0.95);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            font-weight: 800;
            color: #10b981;
            transition: all 0.2s ease;
            position: relative;
        }

        .pin-hole.active-highlight {
            border-color: #10b981;
            box-shadow: 0 0 14px rgba(16, 185, 129, 0.35);
            background: rgba(16, 185, 129, 0.08);
        }

        .pin-hole.has-cursor::before {
            content: '';
            width: 2px;
            height: 20px;
            background-color: #10b981;
            animation: blink-cursor 1s infinite;
            position: absolute;
        }

        @keyframes blink-cursor {
            0%, 50% { opacity: 1; }
            50.1%, 100% { opacity: 0; }
        }

        .pin-hole.filled-dot::after {
            content: '';
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background-color: #10b981;
        }

        @keyframes pulse-ring {
            0% { transform: scale(0.95); opacity: 0.8; }
            50% { transform: scale(1.05); opacity: 1; }
            100% { transform: scale(0.95); opacity: 0.8; }
        }

        .processing-pulse {
            animation: pulse-ring 1.2s infinite ease-in-out;
        }
    </style>
</head>
<body class="bg-slate-50 text-slate-800 font-sans antialiased min-h-screen flex flex-col justify-between">

    <!-- FLOATING TOAST NOTIFICATION -->
    <div id="copyToast" class="fixed bottom-16 right-6 z-50 transform translate-y-10 opacity-0 transition-all duration-300 bg-white border border-emerald-500/30 text-emerald-700 px-3 py-1.5 rounded-lg shadow-xl flex items-center gap-1.5 text-[10px] font-medium">
        <i id="toastIcon" class="iclass fa-solid fa-circle-check text-emerald-600 text-[10px]"></i>
        <span id="toastText">Success!</span>
    </div>

    <!-- HEADER INCLUSION -->
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/header.php'; ?>

    <!-- MAIN CONTENT BODY -->
    <main class="flex-1 flex items-center justify-center p-4 my-6">
        <div class="w-full max-w-lg glass-card rounded-2xl p-6 shadow-2xl border border-slate-200 space-y-6">
            
            <!-- HEADER TITLE -->
            <div class="flex items-center space-x-3 pb-4 border-b border-slate-200">
                <div class="w-12 h-12 rounded-2xl bg-teal-500/10 border border-teal-500/30 flex items-center justify-center text-teal-600 font-black text-lg">
                    <?= strtoupper(substr($username, 0, 1)) ?>
                </div>
                <div>
                    <h1 class="text-base font-bold text-slate-900 tracking-wide"><?= $username ?></h1>
                    <p class="text-xs text-slate-500">Account Overview & Security Profile</p>
                </div>
            </div>

            <!-- USER INFORMATION DISPLAY -->
            <div class="space-y-3">
                <h2 class="text-xs font-bold uppercase tracking-wider text-slate-500">Personal Details</h2>
                
                <div class="grid grid-cols-1 gap-2.5">
                    <div class="p-3 rounded-xl bg-white border border-slate-200 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <i class="iclass fa-solid fa-user text-teal-600 w-4 text-center"></i>
                            <span class="text-xs text-slate-500">Username</span>
                        </div>
                        <span class="text-xs font-semibold text-slate-800 font-mono"><?= $username ?></span>
                    </div>

                    <div class="p-3 rounded-xl bg-white border border-slate-200 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <i class="iclass fa-solid fa-envelope text-teal-600 w-4 text-center"></i>
                            <span class="text-xs text-slate-500">Email Address</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="text-xs font-semibold text-slate-800 font-mono"><?= $maskedEmail ?></span>
                            <button onclick="openUpdateModal('email')" class="text-[11px] text-teal-600 hover:underline cursor-pointer">Change</button>
                        </div>
                    </div>

                    <div class="p-3 rounded-xl bg-white border border-slate-200 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <i class="iclass fa-solid fa-phone text-emerald-600 w-4 text-center"></i>
                            <span class="text-xs text-slate-500">Phone Number</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="text-xs font-semibold text-slate-800 font-mono"><?= $maskedPhone ?></span>
                            <button onclick="openUpdateModal('phone')" class="text-[11px] text-teal-600 hover:underline cursor-pointer">Change</button>
                        </div>
                    </div>

                    <div class="p-3 rounded-xl bg-white border border-slate-200 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <i class="iclass fa-solid fa-shield-halved text-amber-600 w-4 text-center"></i>
                            <span class="text-xs text-slate-500">Account Status</span>
                        </div>
                        <span class="text-[10px] bg-emerald-500/10 border border-emerald-500/30 text-emerald-600 px-2 py-0.5 rounded-md font-bold uppercase"><?= $status ?></span>
                    </div>
                </div>
            </div>

            <!-- WITHDRAWAL PIN SECTION -->
            <div class="pt-4 border-t border-slate-200 space-y-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h2 class="text-xs font-bold uppercase tracking-wider text-slate-600 flex items-center gap-2">
                            <i class="iclass fa-solid fa-key text-emerald-600"></i> B2C Withdrawal PIN
                        </h2>
                        <p class="text-[10px] text-slate-500 mt-0.5">Required for withdrawal authorizations.</p>
                    </div>
                    
                    <div class="flex items-center gap-2">
                        <span class="text-[10px] <?= $hasPin ? 'text-emerald-400 bg-emerald-500/10 border border-emerald-500/30' : 'text-amber-400 bg-amber-500/10 border border-amber-500/30' ?> px-2 py-0.5 rounded-md font-semibold">
                            <?= $hasPin ? 'Active' : 'Not Set' ?>
                        </span>
                        <?php if ($hasPin): ?>
                            <!-- BUTTON TO OPEN CHANGE PIN CARD -->
                            <button onclick="openPinModal()" class="bg-slate-100 hover:bg-slate-200 border border-slate-300 text-teal-600 hover:text-teal-700 px-3 py-1 rounded-lg text-xs font-semibold transition cursor-pointer flex items-center gap-1.5">
                                <i class="iclass fa-solid fa-pen-to-square"></i> Change PIN
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- INITIAL PIN SET FORM (ONLY VISIBLE IF NO PIN IS SET YET) -->
                <?php if (!$hasPin): ?>
                    <form id="initialPinForm" onsubmit="saveWithdrawalPin(event)" autocomplete="off" class="space-y-4">
                        <input type="text" name="prevent_autofill_user" autocomplete="username" value="" style="display:none !important;" />
                        <input type="password" name="prevent_autofill_pass" autocomplete="current-password" value="" style="display:none !important;" />

                        <input type="password" id="rawPinInput" maxlength="4" inputmode="numeric" autocomplete="one-time-code" class="sr-only">
                        <input type="password" id="rawConfirmPinInput" maxlength="4" inputmode="numeric" autocomplete="one-time-code" class="sr-only">

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="space-y-1.5">
                                <label class="block text-[11px] text-slate-500">Enter 4-Digit PIN</label>
                                <div onclick="unlockAndFocus('rawPinInput', 'pinHole')" class="flex items-center gap-2 cursor-pointer">
                                    <div id="pinHole0" class="pin-hole active-highlight has-cursor"></div>
                                    <div id="pinHole1" class="pin-hole"></div>
                                    <div id="pinHole2" class="pin-hole"></div>
                                    <div id="pinHole3" class="pin-hole"></div>
                                </div>
                            </div>

                            <div class="space-y-1.5">
                                <label class="block text-[11px] text-slate-500">Confirm 4-Digit PIN</label>
                                <div onclick="unlockAndFocus('rawConfirmPinInput', 'confirmHole')" class="flex items-center gap-2 cursor-pointer">
                                    <div id="confirmHole0" class="pin-hole"></div>
                                    <div id="confirmHole1" class="pin-hole"></div>
                                    <div id="confirmHole2" class="pin-hole"></div>
                                    <div id="confirmHole3" class="pin-hole"></div>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="w-full bg-emerald-600 hover:bg-emerald-500 text-white py-2.5 rounded-xl font-semibold text-xs transition flex items-center justify-center gap-2 cursor-pointer shadow-lg shadow-emerald-950/50">
                            <i class="iclass fa-solid fa-floppy-disk"></i> Save Withdrawal PIN
                        </button>
                    </form>
                <?php endif; ?>
            </div>

        </div>
    </main>

    <!-- DEDICATED CHANGE PIN MODAL CARD -->
    <div id="changePinModal" class="fixed inset-0 bg-slate-50/95 z-50 flex items-center justify-center hidden p-4">
        <div class="w-full max-w-md glass-card rounded-2xl p-6 border border-slate-200 space-y-5">
            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                <div class="flex items-center gap-2">
                    <i class="iclass fa-solid fa-shield-keyhole text-emerald-600"></i>
                    <h3 class="text-sm font-bold text-slate-900 uppercase tracking-wider">Change Withdrawal PIN</h3>
                </div>
                <button onclick="closePinModal()" class="text-slate-500 hover:text-rose-600 text-xs cursor-pointer"><i class="iclass fa-solid fa-xmark text-base"></i></button>
            </div>

            <!-- IN-POPUP ERROR NOTICE -->
            <div id="pinModalError" class="hidden p-3 rounded-xl bg-rose-950/60 border border-rose-500/40 text-rose-700 text-xs flex items-center gap-2">
                <i class="iclass fa-solid fa-triangle-exclamation text-rose-600 shrink-0"></i>
                <span id="pinModalErrorText">Error message here</span>
            </div>

            <form id="changePinForm" onsubmit="saveWithdrawalPin(event)" autocomplete="off" class="space-y-4">
                <input type="text" name="prevent_autofill_user" autocomplete="username" value="" style="display:none !important;" />
                <input type="password" name="prevent_autofill_pass" autocomplete="current-password" value="" style="display:none !important;" />

                <input type="password" id="modalRawCurrentPinInput" maxlength="4" inputmode="numeric" autocomplete="one-time-code" class="sr-only">
                <input type="password" id="modalRawPinInput" maxlength="4" inputmode="numeric" autocomplete="one-time-code" class="sr-only">
                <input type="password" id="modalRawConfirmPinInput" maxlength="4" inputmode="numeric" autocomplete="one-time-code" class="sr-only">

                <!-- CURRENT PIN -->
                <div class="p-3 rounded-xl bg-white border border-slate-200 space-y-1.5">
                    <label class="block text-[11px] font-semibold text-amber-600">Current 4-Digit PIN</label>
                    <div onclick="unlockAndFocus('modalRawCurrentPinInput', 'mCurrentHole')" class="flex items-center gap-2 cursor-pointer">
                        <div id="mCurrentHole0" class="pin-hole active-highlight has-cursor"></div>
                        <div id="mCurrentHole1" class="pin-hole"></div>
                        <div id="mCurrentHole2" class="pin-hole"></div>
                        <div id="mCurrentHole3" class="pin-hole"></div>
                    </div>
                </div>

                <!-- NEW PIN & CONFIRM PIN -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                    <div class="space-y-1.5">
                        <label class="block text-[11px] text-slate-500">New 4-Digit PIN</label>
                        <div onclick="unlockAndFocus('modalRawPinInput', 'mPinHole')" class="flex items-center gap-2 cursor-pointer">
                            <div id="mPinHole0" class="pin-hole"></div>
                            <div id="mPinHole1" class="pin-hole"></div>
                            <div id="mPinHole2" class="pin-hole"></div>
                            <div id="mPinHole3" class="pin-hole"></div>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <label class="block text-[11px] text-slate-500">Confirm New PIN</label>
                        <div onclick="unlockAndFocus('modalRawConfirmPinInput', 'mConfirmHole')" class="flex items-center gap-2 cursor-pointer">
                            <div id="mConfirmHole0" class="pin-hole"></div>
                            <div id="mConfirmHole1" class="pin-hole"></div>
                            <div id="mConfirmHole2" class="pin-hole"></div>
                            <div id="mConfirmHole3" class="pin-hole"></div>
                        </div>
                    </div>
                </div>

                <button type="submit" class="w-full bg-emerald-600 hover:bg-emerald-500 text-white py-2.5 rounded-xl font-semibold text-xs transition flex items-center justify-center gap-2 cursor-pointer shadow-lg shadow-emerald-950/50">
                    <i class="iclass fa-solid fa-floppy-disk"></i> Confirm & Update PIN
                </button>
            </form>
        </div>
    </div>

    <!-- PROCESSING OVERLAY MODAL FOR PIN SAVING -->
    <div id="processingModal" class="fixed inset-0 bg-slate-50/90 z-50 flex items-center justify-center hidden p-4">
        <div class="glass-card rounded-2xl p-6 border border-slate-200 flex flex-col items-center justify-center space-y-3 w-64 text-center">
            <div class="w-14 h-14 rounded-full bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-center text-emerald-600 text-xl processing-pulse">
                <i class="iclass fa-solid fa-shield-halved"></i>
            </div>
            <span class="text-xs font-bold text-slate-900">Updating Withdrawal PIN...</span>
            <span class="text-[10px] text-slate-500">Applying changes to your account</span>
        </div>
    </div>

    <!-- UPDATE MODAL FOR EMAIL / PHONE -->
    <div id="updateModal" class="fixed inset-0 bg-slate-50/95 z-50 flex items-center justify-center hidden p-4">
        <div class="w-full max-w-sm glass-card rounded-2xl p-6 border border-slate-200 space-y-4">
            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                <h3 id="modalTitle" class="text-sm font-bold text-slate-900 uppercase tracking-wider">Update Details</h3>
                <button onclick="closeUpdateModal()" class="text-slate-500 hover:text-rose-600 text-xs cursor-pointer"><i class="iclass fa-solid fa-xmark"></i></button>
            </div>

            <!-- IN-POPUP ERROR NOTICE -->
            <div id="updateModalError" class="hidden p-3 rounded-xl bg-rose-950/60 border border-rose-500/40 text-rose-700 text-xs flex items-center gap-2">
                <i class="iclass fa-solid fa-triangle-exclamation text-rose-600 shrink-0"></i>
                <span id="updateModalErrorText">Error message here</span>
            </div>

            <form onsubmit="submitContactUpdate(event)" autocomplete="off" class="space-y-3">
                <input type="hidden" id="updateType" name="update_type">
                <input type="hidden" id="contactCsrfToken" value="<?= htmlspecialchars($contactCsrfToken, ENT_QUOTES, 'UTF-8') ?>">

                <div>
                    <label id="oldLabel" class="block text-[11px] text-slate-500 mb-1">Confirm Previous Value</label>
                    <input type="text" id="oldValueInput" autocomplete="off" required class="w-full bg-white border border-slate-300 rounded-xl px-3.5 py-2 text-slate-700 text-xs font-mono">
                </div>

                <div>
                    <label id="newLabel" class="block text-[11px] text-slate-500 mb-1">Enter New Value</label>
                    <input type="text" id="newValueInput" autocomplete="off" required class="w-full bg-white border border-slate-300 rounded-xl px-3.5 py-2 text-teal-600 text-xs font-mono font-bold">
                </div>

                <div id="emailSecurityFields" class="space-y-3">
                    <div>
                        <label class="block text-[11px] text-slate-500 mb-1">Account Password</label>
                        <input type="password" id="contactPassword" autocomplete="current-password" class="w-full bg-white border border-slate-300 rounded-xl px-3.5 py-2 text-slate-700 text-xs">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-500 mb-1">Six-Digit Authenticator Code</label>
                        <input type="text" id="contactTotp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" class="w-full bg-white border border-slate-300 rounded-xl px-3.5 py-2 text-slate-700 text-xs font-mono">
                    </div>
                    <p class="text-[10px] text-slate-500">Your new email will only become active after you verify the link sent to it.</p>
                </div>

                <button type="submit" class="w-full bg-teal-600 hover:bg-teal-500 text-white py-2.5 rounded-xl font-semibold text-xs transition cursor-pointer shadow-lg">
                    Confirm & Update
                </button>
            </form>
        </div>
    </div>

    <!-- FOOTER INCLUSION -->
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/footer.php'; ?>

    <!-- JAVASCRIPT CONTROLLERS -->
    <script>
        function showToast(message, isError = false) {
            const toast = document.getElementById('copyToast');
            const toastText = document.getElementById('toastText');
            const toastIcon = document.getElementById('toastIcon');

            toastText.innerText = message;
            if (isError) {
                toast.className = "fixed bottom-16 right-6 z-50 transform translate-y-0 opacity-100 transition-all duration-300 bg-white border border-rose-500/40 text-rose-700 px-3 py-1.5 rounded-lg shadow-xl flex items-center gap-1.5 text-[10px] font-medium";
                toastIcon.className = "iclass fa-solid fa-circle-exclamation text-rose-600 text-[10px]";
            } else {
                toast.className = "fixed bottom-16 right-6 z-50 transform translate-y-0 opacity-100 transition-all duration-300 bg-white border border-emerald-500/30 text-emerald-700 px-3 py-1.5 rounded-lg shadow-xl flex items-center gap-1.5 text-[10px] font-medium";
                toastIcon.className = "iclass fa-solid fa-circle-check text-emerald-600 text-[10px]";
            }

            setTimeout(() => {
                toast.classList.remove('translate-y-0', 'opacity-100');
                toast.classList.add('translate-y-10', 'opacity-0');
            }, 4000);
        }

        // --- PIN HOLE DIGIT SYSTEM ---
        function unlockAndFocus(inputId, holePrefix) {
            const input = document.getElementById(inputId);
            if (input) {
                input.focus();
            }
        }

        function setupPinInput(inputId, holePrefix) {
            const input = document.getElementById(inputId);
            if (!input) return;

            input.addEventListener('input', function() {
                let val = this.value.replace(/\D/g, '').slice(0, 4);
                this.value = val;

                for (let i = 0; i < 4; i++) {
                    const hole = document.getElementById(holePrefix + i);
                    if (!hole) continue;

                    hole.classList.remove('active-highlight', 'has-cursor', 'filled-dot');
                    if (i < val.length) {
                        hole.innerText = '';
                        hole.classList.add('filled-dot');
                    } else {
                        hole.innerText = '';
                        if (i === val.length) {
                            hole.classList.add('active-highlight', 'has-cursor');
                        }
                    }
                }
            });

            input.addEventListener('focus', function() {
                let val = this.value;
                let activeIdx = Math.min(val.length, 3);
                const hole = document.getElementById(holePrefix + activeIdx);
                if (hole) {
                    hole.classList.add('active-highlight', 'has-cursor');
                }
            });

            input.addEventListener('blur', function() {
                for (let i = 0; i < 4; i++) {
                    const hole = document.getElementById(holePrefix + i);
                    if (hole) hole.classList.remove('active-highlight', 'has-cursor');
                }
            });
        }

        // Initialize Pin Inputs on Load
        document.addEventListener('DOMContentLoaded', () => {
            setupPinInput('rawPinInput', 'pinHole');
            setupPinInput('rawConfirmPinInput', 'confirmHole');
            setupPinInput('modalRawCurrentPinInput', 'mCurrentHole');
            setupPinInput('modalRawPinInput', 'mPinHole');
            setupPinInput('modalRawConfirmPinInput', 'mConfirmHole');
        });

        // Modal Controls
        function openPinModal() {
            document.getElementById('changePinModal').classList.remove('hidden');
        }
        function closePinModal() {
            document.getElementById('changePinModal').classList.add('hidden');
            document.getElementById('pinModalError').classList.add('hidden');
        }

        function openUpdateModal(type) {
            if (type === 'phone') {
                showToast('Phone-number changes are temporarily unavailable until SMS verification is configured.', true);
                return;
            }

            document.getElementById('updateModal').classList.remove('hidden');
            document.getElementById('updateType').value = type;
            document.getElementById('updateModalError').classList.add('hidden');
            document.getElementById('oldValueInput').value = '';
            document.getElementById('newValueInput').value = '';
            document.getElementById('contactPassword').value = '';
            document.getElementById('contactTotp').value = '';

            document.getElementById('modalTitle').innerText = 'Update Email Address';
            document.getElementById('oldLabel').innerText = 'Confirm Current Email Address';
            document.getElementById('newLabel').innerText = 'Enter New Email Address';
            document.getElementById('newValueInput').type = 'email';
            document.getElementById('emailSecurityFields').classList.remove('hidden');
            document.getElementById('contactPassword').required = true;
            document.getElementById('contactTotp').required = true;
        }

        function closeUpdateModal() {
            document.getElementById('updateModal').classList.add('hidden');
        }

        // AJAX SUBMISSIONS
        function saveWithdrawalPin(event) {
            event.preventDefault();
            const isModal = !document.getElementById('changePinModal').classList.contains('hidden');
            
            let currentPin = '', pin = '', confirmPin = '';
            if (isModal) {
                currentPin = document.getElementById('modalRawCurrentPinInput').value;
                pin = document.getElementById('modalRawPinInput').value;
                confirmPin = document.getElementById('modalRawConfirmPinInput').value;
            } else {
                pin = document.getElementById('rawPinInput').value;
                confirmPin = document.getElementById('rawConfirmPinInput').value;
            }

            if (pin.length !== 4 || confirmPin.length !== 4) {
                if (isModal) {
                    document.getElementById('pinModalError').classList.remove('hidden');
                    document.getElementById('pinModalErrorText').innerText = 'PINs must be exactly 4 digits.';
                } else {
                    showToast('PINs must be exactly 4 digits.', true);
                }
                return;
            }

            if (pin !== confirmPin) {
                if (isModal) {
                    document.getElementById('pinModalError').classList.remove('hidden');
                    document.getElementById('pinModalErrorText').innerText = 'New PIN and confirmation do not match.';
                } else {
                    showToast('New PIN and confirmation do not match.', true);
                }
                return;
            }

            document.getElementById('processingModal').classList.remove('hidden');

            const formData = new URLSearchParams();
            formData.append('action', 'update_pin');
            formData.append('current_withdrawal_pin', currentPin);
            formData.append('withdrawal_pin', pin);
            formData.append('confirm_withdrawal_pin', confirmPin);

            fetch('profile.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                document.getElementById('processingModal').classList.add('hidden');
                if (data.status === 'success') {
                    showToast(data.message);
                    setTimeout(() => location.reload(), 1200);
                } else {
                    if (isModal) {
                        document.getElementById('pinModalError').classList.remove('hidden');
                        document.getElementById('pinModalErrorText').innerText = data.message;
                    } else {
                        showToast(data.message, true);
                    }
                }
            })
            .catch(err => {
                document.getElementById('processingModal').classList.add('hidden');
                showToast('A network error occurred.', true);
            });
        }

        function submitContactUpdate(event) {
            event.preventDefault();

            const formData = new URLSearchParams();
            formData.append('action', 'update_contact');
            formData.append('update_type', document.getElementById('updateType').value);
            formData.append('old_value', document.getElementById('oldValueInput').value);
            formData.append('new_value', document.getElementById('newValueInput').value);
            formData.append('account_password', document.getElementById('contactPassword').value);
            formData.append('totp_code', document.getElementById('contactTotp').value);
            formData.append('csrf_token', document.getElementById('contactCsrfToken').value);

            fetch('profile.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: formData.toString()
            })
            .then(async res => {
                const data = await res.json();
                if (!res.ok && !data.message) {
                    throw new Error('Request failed. Please try again.');
                }
                return data;
            })
            .then(data => {
                if (data.status === 'success') {
                    closeUpdateModal();
                    showToast(data.message);
                } else {
                    document.getElementById('updateModalError').classList.remove('hidden');
                    document.getElementById('updateModalErrorText').innerText = data.message;
                }
            })
            .catch(err => {
                document.getElementById('updateModalError').classList.remove('hidden');
                document.getElementById('updateModalErrorText').innerText = err.message || 'A network error occurred.';
            });
        }
    </script>
</body>
</html>