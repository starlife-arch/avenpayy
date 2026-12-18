<?php
declare(strict_types=1);

require_once __DIR__ . '/../database_config/db.php';
require_once __DIR__ . '/../lib/notifications.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: /login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
if ($userId < 1) {
    http_response_code(401);
    exit('Authentication required.');
}

if (empty($_SESSION['merchant_kyc_csrf'])) {
    $_SESSION['merchant_kyc_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['merchant_kyc_csrf'];
$message = '';
$messageType = 'error';
$current = null;
$documents = [];

$stmt = $conn->prepare(
    "SELECT id, version_no, entity_type, legal_name, trading_name,
            business_activity, contact_email, contact_phone, status, submitted_at
     FROM merchant_kyc_submissions
     WHERE user_id = ?
     ORDER BY version_no DESC
     LIMIT 1"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$current = $stmt->get_result()->fetch_assoc() ?: null;
$stmt->close();

if ($current) {
    $docStmt = $conn->prepare(
        "SELECT document_type, original_filename, detected_mime, file_size_bytes, uploaded_at
         FROM merchant_kyc_documents
         WHERE submission_id = ?
         ORDER BY id ASC"
    );
    $submissionId = (int) $current['id'];
    $docStmt->bind_param('i', $submissionId);
    $docStmt->execute();
    $documents = $docStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $docStmt->close();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, (string) $_POST['csrf_token'])) {
        $message = 'Your security check expired. Refresh the page and try again.';
    } elseif ($current && in_array($current['status'], ['pending_review', 'approved'], true)) {
        $message = 'Your latest merchant application is already under review or approved.';
    } else {
        $entityType = trim((string) ($_POST['entity_type'] ?? ''));
        $legalName = trim((string) ($_POST['legal_name'] ?? ''));
        $tradingName = trim((string) ($_POST['trading_name'] ?? ''));
        $activity = trim((string) ($_POST['business_activity'] ?? ''));
        $contactEmail = strtolower(trim((string) ($_POST['contact_email'] ?? '')));
        $contactPhone = preg_replace('/\s+/', '', trim((string) ($_POST['contact_phone'] ?? '')));
        $allowedEntities = ['individual', 'sole_proprietor', 'registered_company'];

        if (!in_array($entityType, $allowedEntities, true)
            || $legalName === '' || mb_strlen($legalName) > 200
            || mb_strlen($tradingName) > 200
            || $activity === '' || mb_strlen($activity) > 500
            || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)
            || mb_strlen($contactEmail) > 255
            || !preg_match('/^\+?\d{10,15}$/', $contactPhone)) {
            $message = 'Please check the business type, legal name, activity, email and phone number.';
        } else {
            $uploadSpecs = [
                'identity_document' => 'Identity document',
                'business_registration' => 'Business registration',
                'business_profile' => 'Business profile',
                'kra_pin_certificate' => 'KRA PIN certificate',
                'proof_of_address' => 'Proof of address',
                'other' => 'Other supporting document',
            ];
            $upload = $_FILES['kyc_document'] ?? null;
            $uploadError = is_array($upload) ? (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            $documentType = trim((string) ($_POST['document_type'] ?? ''));
            if (!$upload || $uploadError !== UPLOAD_ERR_OK || !isset($upload['tmp_name'])
                || !is_uploaded_file((string) $upload['tmp_name'])
                || !isset($uploadSpecs[$documentType])) {
                $message = 'Upload one supporting document and select its document type.';
            } elseif ((int) ($upload['size'] ?? 0) < 1 || (int) $upload['size'] > 8 * 1024 * 1024) {
                $message = 'Each document must be smaller than 8 MB.';
            } else {
                $originalName = basename((string) ($upload['name'] ?? 'document'));
                $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                $allowedMime = [
                    'pdf' => ['application/pdf'],
                    'jpg' => ['image/jpeg'],
                    'jpeg' => ['image/jpeg'],
                    'png' => ['image/png'],
                ];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = (string) $finfo->file((string) $upload['tmp_name']);
                $pdfValid = $extension !== 'pdf'
                    || strncmp((string) file_get_contents((string) $upload['tmp_name'], false, null, 0, 5), '%PDF-', 5) === 0;
                $imageValid = !in_array($extension, ['jpg', 'jpeg', 'png'], true)
                    || @getimagesize((string) $upload['tmp_name']) !== false;

                if (!isset($allowedMime[$extension])
                    || !in_array($mime, $allowedMime[$extension], true)
                    || !$pdfValid || !$imageValid) {
                    $message = 'Only valid PDF, JPG and PNG documents are accepted.';
                } else {
                    $privateRoot = dirname(rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/')) . '/avenpay_private/kyc';
                    $userDirectory = $privateRoot . '/' . $userId;
                    $storageKey = bin2hex(random_bytes(24)) . '.' . $extension;
                    $target = $userDirectory . '/' . $storageKey;
                    $moved = false;

                    if (!is_dir($userDirectory) && !mkdir($userDirectory, 0700, true) && !is_dir($userDirectory)) {
                        $message = 'Secure document storage is unavailable. Please try again later.';
                    } else {
                        @chmod($privateRoot, 0700);
                        @chmod(dirname($userDirectory), 0700);
                        @chmod($userDirectory, 0700);
                        if (!move_uploaded_file((string) $upload['tmp_name'], $target)) {
                            $message = 'The document could not be stored securely.';
                        } else {
                            $moved = true;
                            @chmod($target, 0600);
                            $sha256 = hash_file('sha256', $target);
                            $safeOriginal = mb_substr($originalName, 0, 255);
                            $conn->begin_transaction();
                            try {
                                $versionNo = $current ? ((int) $current['version_no'] + 1) : 1;
                                $insert = $conn->prepare(
                                    "INSERT INTO merchant_kyc_submissions
                                     (user_id, version_no, entity_type, legal_name, trading_name,
                                      business_activity, contact_email, contact_phone, status)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending_review')"
                                );
                                $insert->bind_param(
                                    'iissssss',
                                    $userId,
                                    $versionNo,
                                    $entityType,
                                    $legalName,
                                    $tradingName,
                                    $activity,
                                    $contactEmail,
                                    $contactPhone
                                );
                                $insert->execute();
                                $newSubmissionId = (int) $conn->insert_id;
                                $insert->close();

                                $docInsert = $conn->prepare(
                                    "INSERT INTO merchant_kyc_documents
                                     (submission_id, document_type, original_filename, storage_key,
                                      detected_mime, file_size_bytes, sha256)
                                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                                );
                                $fileSize = (int) filesize($target);
                                $docInsert->bind_param(
                                    'issssis',
                                    $newSubmissionId,
                                    $documentType,
                                    $safeOriginal,
                                    $storageKey,
                                    $mime,
                                    $fileSize,
                                    $sha256
                                );
                                $docInsert->execute();
                                $docInsert->close();
                                $conn->commit();

                                $message = 'Your merchant verification application has been submitted for review.';
                                $messageType = 'success';
                                $stmt = $conn->prepare(
                                    "SELECT username, email FROM users WHERE id = ? LIMIT 1"
                                );
                                $stmt->bind_param('i', $userId);
                                $stmt->execute();
                                $user = $stmt->get_result()->fetch_assoc() ?: [];
                                $stmt->close();
                                if (!empty($user['email'])) {
                                    try {
                                        av_notify_lifecycle(
                                            (string) $user['email'],
                                            (string) ($user['username'] ?? 'Customer'),
                                            'AvenPay merchant verification received',
                                            'Your KYC application is under review',
                                            'We received your merchant verification application and supporting document. We will notify you when it is reviewed.',
                                            ['Application reference' => (string) $newSubmissionId],
                                            'default',
                                            'View verification status',
                                            'https://avenpay.co.ke/kyc/'
                                        );
                                    } catch (Throwable $notifyError) {
                                        error_log('AvenPay KYC submission notification failed for user ' . $userId);
                                    }
                                }
                                header('Location: /kyc/?submitted=1');
                                exit;
                            } catch (Throwable $e) {
                                $conn->rollback();
                                if ($moved && is_file($target)) {
                                    @unlink($target);
                                }
                                error_log('AvenPay KYC submission failed for user ' . $userId . ': ' . get_class($e));
                                $message = 'Your application could not be saved. Please try again later.';
                            }
                        }
                    }
                }
            }
        }
    }
}

if (isset($_GET['submitted']) && $_GET['submitted'] === '1') {
    $message = 'Your merchant verification application has been submitted for review.';
    $messageType = 'success';
    $stmt = $conn->prepare(
        "SELECT id, version_no, entity_type, legal_name, trading_name,
                business_activity, contact_email, contact_phone, status, submitted_at
         FROM merchant_kyc_submissions WHERE user_id = ? ORDER BY version_no DESC LIMIT 1"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Merchant Verification - AvenPay</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
<?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/header.php'; ?>
<main class="mx-auto max-w-3xl px-4 py-8">
    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h1 class="text-xl font-bold text-slate-900">Merchant verification</h1>
        <p class="mt-2 text-sm text-slate-600">Submit your merchant details and supporting documents. Wallet IDs are issued only after KYC approval and merchant-name screening.</p>
        <?php if ($message !== ''): ?>
            <div class="mt-5 rounded-xl border px-4 py-3 text-sm <?= $messageType === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800' ?>">
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>
        <?php if ($current && in_array($current['status'], ['pending_review', 'approved'], true)): ?>
            <div class="mt-6 rounded-xl border border-slate-200 bg-slate-50 p-4">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="font-semibold">Latest application #<?= (int) $current['id'] ?></h2>
                    <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800"><?= htmlspecialchars(str_replace('_', ' ', $current['status']), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <p class="mt-2 text-sm text-slate-600"><?= htmlspecialchars($current['legal_name'], ENT_QUOTES, 'UTF-8') ?></p>
                <p class="mt-1 text-xs text-slate-500">Submitted <?= htmlspecialchars($current['submitted_at'], ENT_QUOTES, 'UTF-8') ?></p>
                <div class="mt-4 space-y-2">
                    <?php foreach ($documents as $doc): ?>
                        <div class="text-xs text-slate-600"><?= htmlspecialchars($doc['document_type'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($doc['original_filename'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php else: ?>
            <form method="post" enctype="multipart/form-data" class="mt-6 grid gap-4 md:grid-cols-2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <label class="text-sm font-medium">Business type
                    <select name="entity_type" required class="mt-1 w-full rounded-lg border border-slate-300 p-3">
                        <option value="individual">Individual</option>
                        <option value="sole_proprietor">Sole proprietor</option>
                        <option value="registered_company">Registered company</option>
                    </select>
                </label>
                <label class="text-sm font-medium">Legal / registered name
                    <input name="legal_name" maxlength="200" required class="mt-1 w-full rounded-lg border border-slate-300 p-3">
                </label>
                <label class="text-sm font-medium">Trading name (optional)
                    <input name="trading_name" maxlength="200" class="mt-1 w-full rounded-lg border border-slate-300 p-3">
                </label>
                <label class="text-sm font-medium">Contact email
                    <input type="email" name="contact_email" maxlength="255" required class="mt-1 w-full rounded-lg border border-slate-300 p-3">
                </label>
                <label class="text-sm font-medium">Contact phone
                    <input name="contact_phone" maxlength="20" required placeholder="+2547XXXXXXXX" class="mt-1 w-full rounded-lg border border-slate-300 p-3">
                </label>
                <label class="text-sm font-medium md:col-span-2">Business activity
                    <textarea name="business_activity" maxlength="500" required rows="3" class="mt-1 w-full rounded-lg border border-slate-300 p-3"></textarea>
                </label>
                <label class="text-sm font-medium">Document type
                    <select name="document_type" required class="mt-1 w-full rounded-lg border border-slate-300 p-3">
                        <option value="identity_document">Identity document</option>
                        <option value="business_registration">Business registration certificate</option>
                        <option value="business_profile">Business profile</option>
                        <option value="kra_pin_certificate">KRA PIN certificate</option>
                        <option value="proof_of_address">Proof of address</option>
                        <option value="other">Other supporting document</option>
                    </select>
                </label>
                <label class="text-sm font-medium">Supporting document (PDF/JPG/PNG, max 8 MB)
                    <input type="file" name="kyc_document" accept=".pdf,.jpg,.jpeg,.png" required class="mt-1 block w-full rounded-lg border border-slate-300 p-2 text-sm">
                </label>
                <div class="md:col-span-2">
                    <button class="rounded-xl bg-teal-600 px-5 py-3 text-sm font-bold text-white hover:bg-teal-700" type="submit">Submit for verification</button>
                </div>
            </form>
        <?php endif; ?>
    </section>
</main>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/frame/footer.php'; ?>
</body>
</html>
