<?php
declare(strict_types=1);

/*
 * AvenPay customer notification inbox.
 * All reads and updates are scoped to the authenticated customer.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../lib/customer_mfa.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$userId = (int) $current_user_id;

function av_customer_notifications_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!av_customer_mfa_csrf_valid()) {
        http_response_code(400);
        exit('Security check failed. Refresh the page and try again.');
    }

    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'mark_read') {
            $notificationId = filter_var(
                $_POST['notification_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if (!$notificationId) {
                throw new RuntimeException('Invalid notification.');
            }

            $stmt = $conn->prepare(
                "UPDATE customer_notifications
                 SET is_read = 1, read_at = NOW()
                 WHERE id = ? AND user_id = ? AND is_read = 0"
            );
            $stmt->bind_param('ii', $notificationId, $userId);
            $stmt->execute();
            $stmt->close();

        } elseif ($action === 'mark_all_read') {
            $stmt = $conn->prepare(
                "UPDATE customer_notifications
                 SET is_read = 1, read_at = NOW()
                 WHERE user_id = ? AND is_read = 0"
            );
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();

        } else {
            throw new RuntimeException('Unknown notification action.');
        }

        header('Location: /user/notifications', true, 303);
        exit;

    } catch (Throwable $e) {
        error_log(
            'AvenPay customer notifications action failed for user '
            . $userId . ': ' . $e->getMessage()
        );
        $error = 'Your notification action could not be completed. Please try again.';
    }
}

$unreadCount = 0;
$notifications = [];

try {
    $countStmt = $conn->prepare(
        "SELECT COUNT(*) AS total
         FROM customer_notifications
         WHERE user_id = ? AND is_read = 0"
    );
    $countStmt->bind_param('i', $userId);
    $countStmt->execute();
    $countRow = $countStmt->get_result()->fetch_assoc();
    $countStmt->close();

    $unreadCount = (int) ($countRow['total'] ?? 0);

    $listStmt = $conn->prepare(
        "SELECT id, notification_type, title, message, link,
                is_read, created_at
         FROM customer_notifications
         WHERE user_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT 50"
    );
    $listStmt->bind_param('i', $userId);
    $listStmt->execute();
    $result = $listStmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $notifications[] = $row;
    }

    $listStmt->close();

} catch (Throwable $e) {
    error_log(
        'AvenPay customer notifications load failed for user '
        . $userId . ': ' . $e->getMessage()
    );
    http_response_code(503);
    exit('Notifications are temporarily unavailable. Please try again later.');
}

$csrf = av_customer_mfa_csrf_token();

require_once __DIR__ . '/../frame/header.php';
?>

<main class="max-w-5xl mx-auto px-4 py-6 space-y-6">

    <section class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <p class="text-sm font-semibold text-teal-700">ACCOUNT UPDATES</p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1">
                Notifications
            </h1>
            <p class="text-sm text-slate-500 mt-2">
                Important updates and activity related to your AvenPay account.
            </p>
        </div>

        <?php if ($unreadCount > 0): ?>
            <form method="post" action="/user/notifications">
                <input type="hidden" name="csrf_token"
                       value="<?= av_customer_notifications_h($csrf) ?>">
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit"
                        class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Mark all as read
                </button>
            </form>
        <?php endif; ?>
    </section>

    <?php if ($error !== ''): ?>
        <div role="alert"
             class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <?= av_customer_notifications_h($error) ?>
        </div>
    <?php endif; ?>

    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm overflow-hidden">
        <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-slate-100">
            <h2 class="font-bold text-slate-900">Recent notifications</h2>
            <span class="text-xs font-semibold text-slate-500">
                <?= $unreadCount ?> unread
            </span>
        </div>

        <?php if (!$notifications): ?>
            <div class="px-5 py-14 text-center">
                <div class="mx-auto mb-3 w-12 h-12 rounded-2xl bg-slate-100 flex items-center justify-center text-slate-400">
                    <?= outlineIcon('bell') ?>
                </div>
                <h3 class="font-bold text-slate-800">You're all caught up</h3>
                <p class="text-sm text-slate-500 mt-1">
                    New account notifications will appear here.
                </p>
            </div>
        <?php else: ?>
            <div class="divide-y divide-slate-100">
                <?php foreach ($notifications as $notification): ?>
                    <?php
                        $type = (string) $notification['notification_type'];
                        $typeClasses = [
                            'success' => 'bg-emerald-50 text-emerald-700',
                            'warning' => 'bg-amber-50 text-amber-700',
                            'error'   => 'bg-red-50 text-red-700',
                            'info'    => 'bg-sky-50 text-sky-700',
                        ];
                        $typeClass = $typeClasses[$type] ?? $typeClasses['info'];

                        $link = (string) ($notification['link'] ?? '');
                        $safeLink = (
                            $link !== ''
                            && str_starts_with($link, '/')
                            && !str_starts_with($link, '//')
                            && !str_contains($link, '\\')
                        ) ? $link : '';
                    ?>

                    <article class="px-5 py-4 <?= (int) $notification['is_read'] === 0 ? 'bg-teal-50/40' : 'bg-white' ?>">
                        <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-bold <?= $typeClass ?>">
                                        <?= av_customer_notifications_h(ucfirst($type)) ?>
                                    </span>

                                    <?php if ((int) $notification['is_read'] === 0): ?>
                                        <span class="inline-flex items-center gap-1 text-xs font-semibold text-teal-700">
                                            <span class="w-1.5 h-1.5 rounded-full bg-teal-600"></span>
                                            Unread
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <h3 class="font-bold text-slate-900 mt-2">
                                    <?= av_customer_notifications_h((string) $notification['title']) ?>
                                </h3>

                                <p class="text-sm text-slate-600 mt-1 whitespace-pre-line break-words">
                                    <?= av_customer_notifications_h((string) $notification['message']) ?>
                                </p>

                                <p class="text-xs text-slate-400 mt-3">
                                    <?= av_customer_notifications_h(
                                        date('d M Y · H:i', strtotime((string) $notification['created_at']))
                                    ) ?>
                                </p>

                                <?php if ($safeLink !== ''): ?>
                                    <a href="<?= av_customer_notifications_h($safeLink) ?>"
                                       class="inline-flex mt-3 text-sm font-semibold text-teal-700 hover:text-teal-800">
                                        View details →
                                    </a>
                                <?php endif; ?>
                            </div>

                            <?php if ((int) $notification['is_read'] === 0): ?>
                                <form method="post" action="/user/notifications" class="shrink-0">
                                    <input type="hidden" name="csrf_token"
                                           value="<?= av_customer_notifications_h($csrf) ?>">
                                    <input type="hidden" name="action" value="mark_read">
                                    <input type="hidden" name="notification_id"
                                           value="<?= (int) $notification['id'] ?>">
                                    <button type="submit"
                                            class="text-xs font-semibold text-slate-600 hover:text-teal-700">
                                        Mark as read
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <p class="text-xs text-slate-400 text-center">
        Showing your 50 most recent notifications.
    </p>

</main>

<?php require_once __DIR__ . '/../frame/footer.php'; ?>
