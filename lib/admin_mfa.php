<?php
/**
 * AvenPay administrator MFA operations.
 *
 * This file provides MFA operations only. It does not create authenticated
 * admin sessions or enforce global admin access.
 */

require_once __DIR__ . '/mfa.php';
require_once __DIR__ . '/mailer.php';

/**
 * Ensure that an administrator has an account_mfa record.
 */
function av_admin_mfa_ensure_row(mysqli $conn, int $adminId): void
{
    if ($adminId < 1) {
        throw new InvalidArgumentException('Invalid administrator ID.');
    }

    $stmt = $conn->prepare(
        "INSERT INTO account_mfa (account_type, account_id)
         VALUES ('admin', ?)
         ON DUPLICATE KEY UPDATE account_id = VALUES(account_id)"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare administrator MFA record.');
    }

    $stmt->bind_param('i', $adminId);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Could not create administrator MFA record.');
    }

    $stmt->close();
}

/**
 * Retrieve the MFA state of an administrator.
 */
function av_admin_mfa_state(mysqli $conn, int $adminId): array
{
    if ($adminId < 1) {
        throw new InvalidArgumentException('Invalid administrator ID.');
    }

    av_admin_mfa_ensure_row($conn, $adminId);

    $stmt = $conn->prepare(
        "SELECT email_verified_at, totp_secret_encrypted,
                totp_enabled_at, last_totp_counter
         FROM account_mfa
         WHERE account_type = 'admin' AND account_id = ?
         LIMIT 1"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare administrator MFA lookup.');
    }

    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $stmt->bind_result($emailVerifiedAt, $encryptedSecret, $totpEnabledAt, $lastCounter);

    $found = $stmt->fetch();
    $stmt->close();

    if (!$found) {
        throw new RuntimeException('Administrator MFA record was not found.');
    }

    return [
        'email_verified_at' => $emailVerifiedAt,
        'totp_secret_encrypted' => $encryptedSecret,
        'totp_enabled_at' => $totpEnabledAt,
        'last_totp_counter' => $lastCounter,
        'email_verified' => !empty($emailVerifiedAt),
        'totp_enabled' => !empty($totpEnabledAt) && !empty($encryptedSecret),
        'ready' => !empty($emailVerifiedAt)
            && !empty($totpEnabledAt)
            && !empty($encryptedSecret),
    ];
}

/**
 * Send a verification email to the administrator's registered email address.
 *
 * Returns true only if the email was successfully sent.
 */
function av_admin_mfa_send_email_verification(mysqli $conn, int $adminId): bool
{
    if ($adminId < 1) {
        throw new InvalidArgumentException('Invalid administrator ID.');
    }

    $stmt = $conn->prepare(
        "SELECT username, email FROM admins WHERE id = ? LIMIT 1"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare administrator lookup.');
    }

    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $stmt->bind_result($username, $email);
    $found = $stmt->fetch();
    $stmt->close();

    if (!$found || !filter_var((string) $email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Administrator email address is unavailable or invalid.');
    }

    av_admin_mfa_ensure_row($conn, $adminId);
    $state = av_admin_mfa_state($conn, $adminId);

    if ($state['email_verified']) {
        throw new RuntimeException('Administrator email is already verified.');
    }

    $generated = av_mfa_generate_email_token();
    $token = $generated['token'];
    $tokenHash = $generated['hash'];

    $stmt = $conn->prepare(
        "UPDATE admin_mfa_email_tokens
         SET used_at = NOW()
         WHERE admin_id = ? AND purpose = 'verify_email' AND used_at IS NULL"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare old-token invalidation.');
    }

    $stmt->bind_param('i', $adminId);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Could not invalidate previous verification links.');
    }

    $stmt->close();

    $stmt = $conn->prepare(
        "INSERT INTO admin_mfa_email_tokens
            (admin_id, token_hash, purpose, expires_at)
         VALUES (?, ?, 'verify_email', DATE_ADD(NOW(), INTERVAL 30 MINUTE))"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare verification token.');
    }

    $stmt->bind_param('is', $adminId, $tokenHash);

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Could not create verification token.');
    }

    $stmt->close();

    $baseUrl = rtrim((string) av_env('APP_URL', 'https://avenpay.co.ke'), '/');
    $verificationUrl = $baseUrl . '/admin/mfa-verify?token=' . rawurlencode($token);

    $safeName = htmlspecialchars((string) $username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUrl = htmlspecialchars($verificationUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;color:#222">
            <h2>AvenPay administrator email verification</h2>
            <p>Hello ' . $safeName . ',</p>
            <p>A request was made to verify this email address for an AvenPay administrator account.</p>
            <p>
                <a href="' . $safeUrl . '"
                   style="display:inline-block;padding:12px 20px;background:#111;color:#fff;text-decoration:none;border-radius:6px">
                    Verify administrator email
                </a>
            </p>
            <p>This link expires in 30 minutes and can only be used once.</p>
            <p>If you did not request this, you can ignore this email and contact AvenPay Support.</p>
        </div>
    ';

    $mailError = null;
    $sent = av_send_mail(
        (string) $email,
        (string) $username,
        'Verify your AvenPay administrator email',
        $html,
        $mailError,
        'security'
    );

    if (!$sent) {
        $stmt = $conn->prepare(
            "UPDATE admin_mfa_email_tokens
             SET used_at = NOW()
             WHERE token_hash = ? AND used_at IS NULL"
        );

        if ($stmt) {
            $stmt->bind_param('s', $tokenHash);
            $stmt->execute();
            $stmt->close();
        }

        error_log('Admin MFA verification email could not be sent for admin ID ' . $adminId);
        return false;
    }

    return true;
}

/**
 * Verify and consume a single-use administrator email token.
 */
function av_admin_mfa_verify_email_token(mysqli $conn, string $token): bool
{
    $token = trim($token);

    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return false;
    }

    $tokenHash = hash('sha256', $token);

    try {
        $conn->begin_transaction();

        $stmt = $conn->prepare(
            "SELECT id, admin_id
             FROM admin_mfa_email_tokens
             WHERE token_hash = ?
               AND purpose = 'verify_email'
               AND used_at IS NULL
               AND expires_at > NOW()
             LIMIT 1
             FOR UPDATE"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare email-token verification.');
        }

        $stmt->bind_param('s', $tokenHash);
        $stmt->execute();
        $stmt->bind_result($tokenId, $adminId);
        $found = $stmt->fetch();
        $stmt->close();

        if (!$found || (int) $adminId < 1) {
            $conn->rollback();
            return false;
        }

        // Confirm the administrator still exists while this transaction is locked.
        $adminCheck = $conn->prepare(
            "SELECT id FROM admins WHERE id = ? LIMIT 1 FOR UPDATE"
        );

        if (!$adminCheck) {
            throw new RuntimeException('Could not verify administrator account.');
        }

        $adminCheck->bind_param('i', $adminId);
        $adminCheck->execute();
        $adminCheck->store_result();
        $adminExists = ($adminCheck->num_rows === 1);
        $adminCheck->close();

        if (!$adminExists) {
            $conn->rollback();
            return false;
        }

        $stmt = $conn->prepare(
            "UPDATE admin_mfa_email_tokens
             SET used_at = NOW()
             WHERE id = ? AND used_at IS NULL"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare token consumption.');
        }

        $stmt->bind_param('i', $tokenId);

        if (!$stmt->execute() || $stmt->affected_rows !== 1) {
            $stmt->close();
            throw new RuntimeException('Could not consume email token.');
        }

        $stmt->close();

        $stmt = $conn->prepare(
            "INSERT INTO account_mfa
                (account_type, account_id, email_verified_at)
             VALUES ('admin', ?, NOW())
             ON DUPLICATE KEY UPDATE email_verified_at = COALESCE(email_verified_at, NOW())"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare email verification update.');
        }

        $stmt->bind_param('i', $adminId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Could not update administrator email verification.');
        }

        $stmt->close();
        $conn->commit();

        return true;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        error_log('Admin MFA email verification failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Begin authenticator enrollment.
 *
 * Returns the secret and provisioning URI for the enrollment page.
 * The caller must protect this output and must never log the secret.
 */
function av_admin_mfa_begin_enrollment(mysqli $conn, int $adminId): array
{
    if ($adminId < 1) {
        throw new InvalidArgumentException('Invalid administrator ID.');
    }

    $stmt = $conn->prepare(
        "SELECT username, email FROM admins WHERE id = ? LIMIT 1"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare administrator lookup.');
    }

    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $stmt->bind_result($username, $email);
    $found = $stmt->fetch();
    $stmt->close();

    if (!$found) {
        throw new RuntimeException('Administrator account was not found.');
    }

    $state = av_admin_mfa_state($conn, $adminId);

    if (!$state['email_verified']) {
        throw new RuntimeException('Verify the administrator email before enrolling an authenticator.');
    }

    if ($state['totp_enabled']) {
        throw new RuntimeException('An authenticator is already enabled for this administrator.');
    }

    // Reuse an existing pending secret; never silently replace it.
    if (!empty($state['totp_secret_encrypted'])) {
        $secret = av_mfa_decrypt_secret((string) $state['totp_secret_encrypted']);
    } else {
        $secret = av_mfa_base32_encode(av_mfa_generate_secret());
        $encryptedSecret = av_mfa_encrypt_secret($secret);

        $stmt = $conn->prepare(
            "UPDATE account_mfa
             SET totp_secret_encrypted = ?
             WHERE account_type = 'admin' AND account_id = ?
               AND email_verified_at IS NOT NULL
               AND totp_enabled_at IS NULL
               AND totp_secret_encrypted IS NULL"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare authenticator enrollment.');
        }

        $stmt->bind_param('si', $encryptedSecret, $adminId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Could not save the pending authenticator secret.');
        }

        $saved = ($stmt->affected_rows === 1);
        $stmt->close();

        // Another setup request may have won the race. Reuse its secret.
        if (!$saved) {
            $latest = av_admin_mfa_state($conn, $adminId);

            if (empty($latest['totp_secret_encrypted']) || $latest['totp_enabled']) {
                throw new RuntimeException('Could not establish a pending authenticator secret.');
            }

            $secret = av_mfa_decrypt_secret((string) $latest['totp_secret_encrypted']);
        }
    }

    $label = (string) $email;
    $uri = av_mfa_provisioning_uri($secret, $label, 'AvenPay');

    return [
        'secret' => $secret,
        'provisioning_uri' => $uri,
    ];
}

/**
 * Confirm authenticator enrollment and create fresh recovery codes.
 *
 * Recovery codes are returned once in plaintext. Only their hashes are stored.
 */
function av_admin_mfa_complete_enrollment(
    mysqli $conn,
    int $adminId,
    string $submittedCode
): array {
    if ($adminId < 1) {
        throw new InvalidArgumentException('Invalid administrator ID.');
    }

    $state = av_admin_mfa_state($conn, $adminId);

    if (!$state['email_verified'] || $state['totp_enabled']) {
        throw new RuntimeException('Administrator is not eligible for authenticator enrollment.');
    }

    if (empty($state['totp_secret_encrypted'])) {
        throw new RuntimeException('Start authenticator enrollment before confirming it.');
    }

    $secret = av_mfa_decrypt_secret((string) $state['totp_secret_encrypted']);
    $counter = av_mfa_verify_totp($secret, $submittedCode);

    if ($counter === null) {
        throw new RuntimeException('The authenticator code is invalid or expired.');
    }

    $recovery = av_mfa_generate_recovery_codes(10);

    try {
        $conn->begin_transaction();

        $stmt = $conn->prepare(
            "SELECT totp_enabled_at, last_totp_counter, totp_secret_encrypted
             FROM account_mfa
             WHERE account_type = 'admin' AND account_id = ?
             LIMIT 1
             FOR UPDATE"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not lock administrator MFA record.');
        }

        $stmt->bind_param('i', $adminId);
        $stmt->execute();
        $stmt->bind_result($enabledAt, $lastCounter, $currentEncrypted);
        $found = $stmt->fetch();
        $stmt->close();

        if (!$found || !empty($enabledAt)
            || !hash_equals((string) $currentEncrypted, (string) $state['totp_secret_encrypted'])
            || ($lastCounter !== null && (int) $lastCounter >= $counter)) {
            throw new RuntimeException('Authenticator enrollment changed or the code was already used.');
        }

        $stmt = $conn->prepare(
            "UPDATE account_mfa
             SET totp_enabled_at = NOW(), last_totp_counter = ?
             WHERE account_type = 'admin'
               AND account_id = ?
               AND totp_enabled_at IS NULL"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare authenticator activation.');
        }

        $stmt->bind_param('ii', $counter, $adminId);

        if (!$stmt->execute() || $stmt->affected_rows !== 1) {
            $stmt->close();
            throw new RuntimeException('Could not activate authenticator.');
        }

        $stmt->close();

        $stmt = $conn->prepare(
            "DELETE FROM mfa_recovery_codes
             WHERE account_type = 'admin' AND account_id = ?"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare recovery-code replacement.');
        }

        $stmt->bind_param('i', $adminId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Could not replace recovery codes.');
        }

        $stmt->close();

        $stmt = $conn->prepare(
            "INSERT INTO mfa_recovery_codes (account_type, account_id, code_hash)
             VALUES ('admin', ?, ?)"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare recovery-code storage.');
        }

        foreach ($recovery['hashes'] as $hash) {
            $stmt->bind_param('is', $adminId, $hash);

            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Could not store all recovery codes.');
            }
        }

        $stmt->close();
        $conn->commit();

        return [
            'recovery_codes' => $recovery['codes'],
        ];
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        throw $e;
    }
}

/**
 * Consume one unused recovery code.
 */
function av_admin_mfa_consume_recovery_code(
    mysqli $conn,
    int $adminId,
    string $submittedCode
): bool {
    if ($adminId < 1 || trim($submittedCode) === '') {
        return false;
    }

    $hash = av_mfa_recovery_code_hash($submittedCode);

    try {
        $conn->begin_transaction();

        $stmt = $conn->prepare(
            "SELECT id
             FROM mfa_recovery_codes
             WHERE account_type = 'admin'
               AND account_id = ?
               AND code_hash = ?
               AND used_at IS NULL
             LIMIT 1
             FOR UPDATE"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare recovery-code lookup.');
        }

        $stmt->bind_param('is', $adminId, $hash);
        $stmt->execute();
        $stmt->bind_result($recoveryId);
        $found = $stmt->fetch();
        $stmt->close();

        if (!$found) {
            $conn->rollback();
            return false;
        }

        $stmt = $conn->prepare(
            "UPDATE mfa_recovery_codes
             SET used_at = NOW()
             WHERE id = ? AND used_at IS NULL"
        );

        if (!$stmt) {
            throw new RuntimeException('Could not prepare recovery-code consumption.');
        }

        $stmt->bind_param('i', $recoveryId);

        if (!$stmt->execute() || $stmt->affected_rows !== 1) {
            $stmt->close();
            throw new RuntimeException('Could not consume recovery code.');
        }

        $stmt->close();
        $conn->commit();

        return true;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        error_log('Admin MFA recovery-code verification failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Verify a login challenge using TOTP or a one-time recovery code.
 *
 * Successful TOTP verification advances last_totp_counter to prevent replay.
 * Successful recovery-code verification consumes that code.
 */
function av_admin_mfa_verify_login_code(
    mysqli $conn,
    int $adminId,
    string $submittedCode
): bool {
    if ($adminId < 1 || trim($submittedCode) === '') {
        return false;
    }

    try {
        $state = av_admin_mfa_state($conn, $adminId);

        if (!$state['ready']) {
            return false;
        }

        $secret = av_mfa_decrypt_secret((string) $state['totp_secret_encrypted']);
        $counter = av_mfa_verify_totp($secret, $submittedCode);

        if ($counter !== null) {
            $stmt = $conn->prepare(
                "UPDATE account_mfa
                 SET last_totp_counter = ?
                 WHERE account_type = 'admin'
                   AND account_id = ?
                   AND totp_enabled_at IS NOT NULL
                   AND (last_totp_counter IS NULL OR last_totp_counter < ?)"
            );

            if (!$stmt) {
                return false;
            }

            $stmt->bind_param('iii', $counter, $adminId, $counter);
            $ok = $stmt->execute() && $stmt->affected_rows === 1;
            $stmt->close();

            if ($ok) {
                return true;
            }
        }

        return av_admin_mfa_consume_recovery_code($conn, $adminId, $submittedCode);
    } catch (Throwable $e) {
        error_log('Admin MFA login verification failed for admin ID ' . $adminId);
        return false;
    }
}
