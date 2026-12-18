<?php
/**
 * AvenPay MFA foundation.
 *
 * Supports RFC 6238 TOTP, AES-256-GCM secret encryption,
 * hashed recovery codes and hashed email verification tokens.
 *
 * This library does not itself enforce account access.
 */

require_once __DIR__ . '/../database_config/env.php';

/**
 * Derive an MFA-specific encryption key from the existing VAULT_KEY.
 * Existing Daraja encryption formats are not changed.
 */
function av_mfa_derive_key(): string
{
    $configured = trim((string) av_env('VAULT_KEY', ''));

    if (!preg_match('/^[a-fA-F0-9]{64}$/', $configured)) {
        throw new RuntimeException('A valid VAULT_KEY is required for MFA.');
    }

    $masterKey = hex2bin($configured);

    if ($masterKey === false) {
        throw new RuntimeException('Unable to decode MFA master key.');
    }

    return hash_hmac(
        'sha256',
        'avenpay:mfa:encryption:v1',
        $masterKey,
        true
    );
}

/**
 * Encrypt an authenticator secret.
 * Format: v1.BASE64URL(nonce || tag || ciphertext)
 */
function av_mfa_encrypt_secret(string $secret): string
{
    if ($secret === '') {
        throw new InvalidArgumentException('Cannot encrypt an empty MFA secret.');
    }

    $key = av_mfa_derive_key();
    $nonce = random_bytes(12);
    $tag = '';

    $ciphertext = openssl_encrypt(
        $secret,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        'avenpay-mfa-v1',
        16
    );

    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException('MFA secret encryption failed.');
    }

    return 'v1.' . rtrim(
        strtr(base64_encode($nonce . $tag . $ciphertext), '+/', '-_'),
        '='
    );
}

/**
 * Decrypt an MFA authenticator secret.
 */
function av_mfa_decrypt_secret(string $encrypted): string
{
    if (!str_starts_with($encrypted, 'v1.')) {
        throw new RuntimeException('Unsupported MFA secret format.');
    }

    $encoded = substr($encrypted, 3);
    $encoded = strtr($encoded, '-_', '+/');

    $padding = strlen($encoded) % 4;
    if ($padding !== 0) {
        $encoded .= str_repeat('=', 4 - $padding);
    }

    $raw = base64_decode($encoded, true);

    if ($raw === false || strlen($raw) <= 28) {
        throw new RuntimeException('Invalid encrypted MFA secret.');
    }

    $nonce = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);

    $secret = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        av_mfa_derive_key(),
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        'avenpay-mfa-v1'
    );

    if ($secret === false) {
        throw new RuntimeException('MFA secret authentication failed.');
    }

    return $secret;
}

/**
 * Generate a random Base32 authenticator secret.
 */
function av_mfa_generate_secret(int $bytes = 20): string
{
    if ($bytes < 16 || $bytes > 64) {
        throw new InvalidArgumentException('MFA secret size must be 16–64 bytes.');
    }

    return av_mfa_base32_encode(random_bytes($bytes));
}

/**
 * Encode binary data as RFC 4648 Base32 without padding.
 */
function av_mfa_base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $output = '';

    for ($i = 0, $length = strlen($data); $i < $length; $i++) {
        $buffer = ($buffer << 8) | ord($data[$i]);
        $bits += 8;

        while ($bits >= 5) {
            $bits -= 5;
            $output .= $alphabet[($buffer >> $bits) & 31];
        }

        $buffer &= (1 << $bits) - 1;
    }

    if ($bits > 0) {
        $output .= $alphabet[($buffer << (5 - $bits)) & 31];
    }

    return $output;
}

/**
 * Decode an RFC 4648 Base32 secret.
 */
function av_mfa_base32_decode(string $encoded): string
{
    $encoded = strtoupper(preg_replace('/[\s=-]/', '', trim($encoded)));
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    if ($encoded === '' || !preg_match('/^[A-Z2-7]+$/', $encoded)) {
        throw new InvalidArgumentException('Invalid Base32 MFA secret.');
    }

    $buffer = 0;
    $bits = 0;
    $output = '';

    for ($i = 0, $length = strlen($encoded); $i < $length; $i++) {
        $value = strpos($alphabet, $encoded[$i]);

        if ($value === false) {
            throw new InvalidArgumentException('Invalid Base32 MFA secret.');
        }

        $buffer = ($buffer << 5) | $value;
        $bits += 5;

        if ($bits >= 8) {
            $bits -= 8;
            $output .= chr(($buffer >> $bits) & 255);
            $buffer &= (1 << $bits) - 1;
        }
    }

    return $output;
}

/**
 * Generate a six-digit RFC 6238 TOTP code.
 */
function av_mfa_totp_code(string $base32Secret, ?int $timestamp = null): string
{
    $timestamp = $timestamp ?? time();
    $counter = intdiv($timestamp, 30);

    if ($counter < 0) {
        throw new InvalidArgumentException('Invalid TOTP timestamp.');
    }

    $key = av_mfa_base32_decode($base32Secret);

    $counterBytes = pack(
        'N2',
        intdiv($counter, 4294967296),
        $counter % 4294967296
    );

    $hash = hash_hmac('sha1', $counterBytes, $key, true);
    $offset = ord($hash[19]) & 0x0f;

    $binary =
        ((ord($hash[$offset]) & 0x7f) << 24) |
        ((ord($hash[$offset + 1]) & 0xff) << 16) |
        ((ord($hash[$offset + 2]) & 0xff) << 8) |
        (ord($hash[$offset + 3]) & 0xff);

    return sprintf('%06d', $binary % 1000000);
}

/**
 * Verify a TOTP code.
 *
 * Returns the matching time counter on success, or null on failure.
 * The caller must persist the returned counter and reject replay.
 */
function av_mfa_verify_totp(
    string $base32Secret,
    string $submittedCode,
    ?int $timestamp = null,
    int $window = 1
): ?int {
    $submittedCode = trim($submittedCode);

    if (!preg_match('/^[0-9]{6}$/', $submittedCode)) {
        return null;
    }

    if ($window < 0 || $window > 2) {
        throw new InvalidArgumentException('Invalid TOTP verification window.');
    }

    $timestamp = $timestamp ?? time();
    $currentCounter = intdiv($timestamp, 30);

    for ($offset = -$window; $offset <= $window; $offset++) {
        $counter = $currentCounter + $offset;

        if ($counter < 0) {
            continue;
        }

        $expected = av_mfa_totp_code(
            $base32Secret,
            $counter * 30
        );

        if (hash_equals($expected, $submittedCode)) {
            return $counter;
        }
    }

    return null;
}

/**
 * Create an authenticator-app provisioning URI.
 */
function av_mfa_provisioning_uri(
    string $secret,
    string $accountLabel,
    string $issuer = 'AvenPay'
): string {
    $accountLabel = trim($accountLabel);
    $issuer = trim($issuer);

    if ($accountLabel === '' || $issuer === '') {
        throw new InvalidArgumentException('MFA account label and issuer are required.');
    }

    $label = rawurlencode($issuer . ':' . $accountLabel);

    return 'otpauth://totp/' . $label
        . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=6&period=30';
}

/**
 * Generate one-time recovery codes.
 * Display the plaintext codes only once to the account holder.
 */
function av_mfa_generate_recovery_codes(int $count = 10): array
{
    if ($count < 5 || $count > 20) {
        throw new InvalidArgumentException('Recovery code count must be 5–20.');
    }

    $codes = [];
    $hashes = [];

    for ($i = 0; $i < $count; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(8)));
        $code = implode('-', str_split($raw, 4));

        $codes[] = $code;
        $hashes[] = av_mfa_recovery_code_hash($code);
    }

    return [
        'codes' => $codes,
        'hashes' => $hashes
    ];
}

/**
 * Hash a recovery code using the separate MFA-derived key.
 */
function av_mfa_recovery_code_hash(string $code): string
{
    $normalized = strtoupper(
        preg_replace('/[\s-]/', '', trim($code))
    );

    if (!preg_match('/^[A-F0-9]{16}$/', $normalized)) {
        throw new InvalidArgumentException('Invalid recovery code format.');
    }

    return hash_hmac(
        'sha256',
        'avenpay:mfa:recovery:v1:' . $normalized,
        av_mfa_derive_key()
    );
}

/**
 * Generate a high-entropy email verification token.
 * Store only the returned hash in the database.
 */
function av_mfa_generate_email_token(): array
{
    $token = bin2hex(random_bytes(32));

    return [
        'token' => $token,
        'hash' => hash('sha256', $token)
    ];
}

/**
 * Validate an account type used by MFA database operations.
 */
function av_mfa_validate_account_type(string $accountType): string
{
    if (!in_array($accountType, ['customer', 'admin'], true)) {
        throw new InvalidArgumentException('Invalid MFA account type.');
    }

    return $accountType;
}
