<?php
declare(strict_types=1);

/**
 * AvenPay administrator authentication session helpers.
 *
 * First-factor authentication creates a restricted pending session.
 * A full administrator session is created only after MFA succeeds.
 */

require_once __DIR__ . '/security.php';

/**
 * Start a hardened administrator session.
 *
 * Must be called before session_start() in entry-point files.
 */
function av_admin_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => av_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Could not start the administrator session.');
    }
}

/**
 * Return or create the administrator-session CSRF token.
 */
function av_admin_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Administrator session is not active.');
    }

    if (
        empty($_SESSION['admin_csrf_token'])
        || !is_string($_SESSION['admin_csrf_token'])
    ) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['admin_csrf_token'];
}

/**
 * Validate an administrator-session CSRF token.
 */
function av_admin_csrf_valid($submittedToken): bool
{
    if (
        session_status() !== PHP_SESSION_ACTIVE
        || !is_string($submittedToken)
        || $submittedToken === ''
        || empty($_SESSION['admin_csrf_token'])
        || !is_string($_SESSION['admin_csrf_token'])
    ) {
        return false;
    }

    return hash_equals($_SESSION['admin_csrf_token'], $submittedToken);
}

/**
 * Start a restricted session after successful first-factor authentication.
 *
 * $mode must be "setup" for initial MFA enrollment or "challenge" for
 * an administrator who has already enrolled MFA.
 */
function av_admin_pending_start(int $adminId, string $mode): void
{
    if ($adminId < 1 || !in_array($mode, ['setup', 'challenge'], true)) {
        throw new InvalidArgumentException('Invalid administrator pending-session details.');
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Administrator session is not active.');
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Could not rotate the administrator session ID.');
    }

    unset(
        $_SESSION['admin_id'],
        $_SESSION['admin_username'],
        $_SESSION['admin_mfa_authenticated_at'],
        $_SESSION['admin_mfa_authenticated_admin_id'],
        $_SESSION['admin_pending_id'],
        $_SESSION['admin_pending_username'],
        $_SESSION['admin_pending_started_at'],
        $_SESSION['admin_pending_mode'],
        $_SESSION['admin_recovery_codes'],
        $_SESSION['admin_recovery_codes_confirmed']
    );

    $_SESSION['admin_pending_id'] = $adminId;
    $_SESSION['admin_pending_started_at'] = time();
    $_SESSION['admin_pending_mode'] = $mode;
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Return the pending administrator after checking its age and database row.
 *
 * Returns null if the session is missing, expired, invalid, or the account
 * no longer exists. The username and email are always read from the database.
 */
function av_admin_pending_get(mysqli $conn): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }

    $adminId = filter_var(
        $_SESSION['admin_pending_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $startedAt = filter_var(
        $_SESSION['admin_pending_started_at'] ?? null,
        FILTER_VALIDATE_INT
    );

    $mode = $_SESSION['admin_pending_mode'] ?? '';

    if (
        !$adminId
        || !$startedAt
        || !in_array($mode, ['setup', 'challenge'], true)
    ) {
        return null;
    }

    $maxAge = ($mode === 'setup') ? 1800 : 300;
    $age = time() - $startedAt;

    if ($age < 0 || $age > $maxAge) {
        av_admin_pending_clear();
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT id, username, email
         FROM admins
         WHERE id = ?
         LIMIT 1"
    );

    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $adminId);

    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }

    $stmt->bind_result($dbAdminId, $username, $email);
    $found = $stmt->fetch();
    $stmt->close();

    if (!$found) {
        av_admin_pending_clear();
        return null;
    }

    return [
        'id' => (int) $dbAdminId,
        'username' => (string) $username,
        'email' => (string) $email,
        'mode' => $mode,
        'started_at' => $startedAt,
    ];
}

/**
 * Clear all restricted administrator-session data.
 */
function av_admin_pending_clear(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    unset(
        $_SESSION['admin_pending_id'],
        $_SESSION['admin_pending_username'],
        $_SESSION['admin_pending_started_at'],
        $_SESSION['admin_pending_mode'],
        $_SESSION['admin_recovery_codes'],
        $_SESSION['admin_recovery_codes_confirmed']
    );
}

/**
 * Convert a pending first-factor session into a full MFA-authenticated
 * administrator session.
 *
 * The caller must only invoke this after successful MFA verification.
 */
function av_admin_session_finalize(int $adminId, string $username): void
{
    if (
        $adminId < 1
        || trim($username) === ''
        || session_status() !== PHP_SESSION_ACTIVE
    ) {
        throw new InvalidArgumentException('Invalid administrator session finalization.');
    }

    $pendingId = filter_var(
        $_SESSION['admin_pending_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$pendingId || (int) $pendingId !== $adminId) {
        throw new RuntimeException('Administrator pending session does not match.');
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Could not rotate the authenticated session ID.');
    }

    av_admin_pending_clear();

    unset(
        $_SESSION['admin_id'],
        $_SESSION['admin_username'],
        $_SESSION['admin_mfa_authenticated_at'],
        $_SESSION['admin_mfa_authenticated_admin_id']
    );

    $_SESSION['admin_id'] = $adminId;
    $_SESSION['admin_username'] = $username;
    $_SESSION['admin_mfa_authenticated_at'] = time();
    $_SESSION['admin_mfa_authenticated_admin_id'] = $adminId;
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Check whether the current full administrator session was established
 * through MFA and has not exceeded the maximum session age.
 */
function av_admin_session_is_mfa_authenticated(
    int $maxAge = 28800
): bool {
    if (
        session_status() !== PHP_SESSION_ACTIVE
        || $maxAge < 1
    ) {
        return false;
    }

    $adminId = filter_var(
        $_SESSION['admin_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $mfaAdminId = filter_var(
        $_SESSION['admin_mfa_authenticated_admin_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $authenticatedAt = filter_var(
        $_SESSION['admin_mfa_authenticated_at'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (
        !$adminId
        || !$mfaAdminId
        || (int) $adminId !== (int) $mfaAdminId
        || !$authenticatedAt
    ) {
        return false;
    }

    $age = time() - $authenticatedAt;

    return $age >= 0 && $age <= $maxAge;
}
