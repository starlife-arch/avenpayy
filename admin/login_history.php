<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/require_admin.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/database_config/db.php';

$page_title = 'Login History';

$accountType = (string)($_GET['type'] ?? 'all');
if (!in_array($accountType, ['all', 'customer', 'admin'], true)) {
    $accountType = 'all';
}

$search = trim((string)($_GET['q'] ?? ''));
$search = substr($search, 0, 150);

$page = max(1, min(10000, (int)($_GET['page'] ?? 1)));
$perPage = 50;
$offset = ($page - 1) * $perPage;

$rows = [];
$totalRows = 0;
$totalPages = 1;
$historyError = '';

try {
    $where = "WHERE (? = 'all' OR account_type = ?)
              AND (? = '' OR account_name LIKE CONCAT('%', ?, '%')
                   OR email LIKE CONCAT('%', ?, '%')
                   OR ip_address LIKE CONCAT('%', ?, '%'))";

    $count = $conn->prepare(
        "SELECT COUNT(*) AS total FROM login_history $where"
    );

    if (!$count) {
        throw new RuntimeException('Could not prepare login history count.');
    }

    $count->bind_param(
        'ssssss',
        $accountType,
        $accountType,
        $search,
        $search,
        $search,
        $search
    );

    $count->execute();
    $countResult = $count->get_result();
    $totalRows = (int)($countResult->fetch_assoc()['total'] ?? 0);
    $count->close();

    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $stmt = $conn->prepare(
        "SELECT id, account_type, account_name, email, ip_address,
                user_agent, device_type, device_model, browser, browser_version,
                operating_system, city, region, country, country_code, timezone, login_at
         FROM login_history
         $where
         ORDER BY id DESC
         LIMIT ? OFFSET ?"
    );

    if (!$stmt) {
        throw new RuntimeException('Could not prepare login history query.');
    }

    $stmt->bind_param(
        'ssssssii',
        $accountType,
        $accountType,
        $search,
        $search,
        $search,
        $search,
        $perPage,
        $offset
    );

    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }

    $stmt->close();
} catch (Throwable $e) {
    error_log('AvenPay login history could not be loaded: ' . $e->getMessage());
    $historyError = 'Login history is temporarily unavailable. Check that the login_history database table exists.';
}

$escape = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};

$queryUrl = static function (int $targetPage) use ($accountType, $search): string {
    return '/admin/login_history?' . http_build_query([
        'type' => $accountType,
        'q' => $search,
        'page' => $targetPage,
    ]);
};

include_once __DIR__ . '/admin-frame/header.php';
?>

<style>
html,body{background:#f8fafc!important;color:#0f172a!important}
</style>

<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5 pb-4 border-b border-inherit">
    <div>
        <h1 class="text-sm font-black tracking-wide uppercase flex items-center gap-2">
            <i class="iclass fa-solid fa-shield-halved text-teal-600"></i>
            Login History
        </h1>
        <p class="text-[11px] text-slate-500 mt-1">
            Successful customer and administrator sign-ins after authenticator verification.
        </p>
    </div>
    <div class="text-xs text-slate-500">
        <?= number_format($totalRows) ?> recorded sign-ins
    </div>
</div>

<?php if ($historyError): ?>
    <div class="mb-4 p-3 bg-amber-50 border border-amber-200 text-amber-800 text-xs rounded-sm">
        <?= $escape($historyError) ?>
    </div>
<?php endif; ?>

<form method="get" action="/admin/login_history"
      class="flex flex-col sm:flex-row gap-2 mb-4">
    <select name="type"
            class="px-3 py-2 border border-slate-200 rounded-sm text-xs bg-white">
        <option value="all" <?= $accountType === 'all' ? 'selected' : '' ?>>All accounts</option>
        <option value="customer" <?= $accountType === 'customer' ? 'selected' : '' ?>>Customers</option>
        <option value="admin" <?= $accountType === 'admin' ? 'selected' : '' ?>>Administrators</option>
    </select>

    <input type="search" name="q" value="<?= $escape($search) ?>"
           maxlength="150"
           placeholder="Search name, email or IP address"
           class="flex-1 min-w-0 px-3 py-2 border border-slate-200 rounded-sm text-xs bg-white">

    <button type="submit"
            class="px-4 py-2 bg-teal-700 text-white rounded-sm text-xs font-bold">
        Search
    </button>

    <a href="/admin/login_history"
       class="px-4 py-2 bg-white border border-slate-200 text-slate-600 rounded-sm text-xs font-bold text-center">
        Reset
    </a>
</form>

<div class="dash-card rounded-sm overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
            <thead class="bg-slate-100 text-slate-600 uppercase">
                <tr>
                    <th class="p-3">Date</th>
                    <th class="p-3">Account</th>
                    <th class="p-3">IP Address</th>
                    <th class="p-3">Device</th>
                    <th class="p-3">Browser / OS</th>
                    <th class="p-3">Location / Details</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr class="border-t border-slate-200 align-top">
                    <td class="p-3 whitespace-nowrap">
                        <?= $escape($row['login_at']) ?>
                    </td>
                    <td class="p-3 min-w-[170px]">
                        <strong><?= $escape($row['account_name']) ?></strong>
                        <div class="text-slate-500 break-all">
                            <?= $escape($row['email']) ?>
                        </div>
                        <span class="inline-block mt-1 px-2 py-1 rounded-sm text-[10px] font-bold
                            <?= $row['account_type'] === 'admin'
                                ? 'bg-violet-50 text-violet-700'
                                : 'bg-sky-50 text-sky-700' ?>">
                            <?= $escape(strtoupper($row['account_type'])) ?>
                        </span>
                    </td>
                    <td class="p-3 whitespace-nowrap">
                        <?= $escape($row['ip_address']) ?>
                    </td>
                    <td class="p-3">
                        <?= $escape(ucfirst($row['device_type'])) ?>
                        <?php if (!empty($row['device_model'])): ?>
                            <div class="text-slate-500 mt-1"><?= $escape($row['device_model']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="p-3 min-w-[130px]">
                        <?= $escape($row['browser']) ?>
                        <?php if (!empty($row['browser_version'])): ?>
                            <?= $escape($row['browser_version']) ?>
                        <?php endif; ?>
                        <div class="text-slate-500">
                            <?= $escape($row['operating_system']) ?>
                        </div>
                    </td>
                    <td class="p-3 min-w-[170px]">
                        <?php
                            $locationParts = array_filter([
                                $row['city'] ?? '',
                                $row['region'] ?? '',
                                $row['country'] ?? ''
                            ]);
                        ?>
                        <div class="font-semibold">
                            <?= $escape($locationParts ? implode(', ', $locationParts) : 'Location unavailable') ?>
                        </div>
                        <?php if (!empty($row['timezone'])): ?>
                            <div class="text-slate-500 mt-1"><?= $escape($row['timezone']) ?></div>
                        <?php endif; ?>
                        <details class="mt-2">
                            <summary class="cursor-pointer text-teal-700 font-bold">
                                User agent
                            </summary>
                            <div class="mt-2 max-w-xs break-all text-[10px] text-slate-500">
                                <?= $escape($row['user_agent']) ?>
                            </div>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if (!$rows): ?>
                <tr>
                    <td colspan="6" class="p-8 text-center text-slate-500">
                        No login records found for these filters.
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="flex flex-col sm:flex-row justify-between items-center gap-3 p-3 border-t border-slate-200">
        <div class="text-[10px] text-slate-500">
            Showing <?= $totalRows ? ($offset + 1) : 0 ?>
            –<?= min($offset + count($rows), $totalRows) ?>
            of <?= number_format($totalRows) ?> records. 50 per page.
        </div>

        <div class="flex items-center gap-2 text-xs">
            <?php if ($page > 1): ?>
                <a href="<?= $escape($queryUrl($page - 1)) ?>"
                   class="px-3 py-2 border border-slate-200 rounded-sm bg-white">
                    Previous
                </a>
            <?php endif; ?>

            <span class="text-slate-500">
                Page <?= $page ?> / <?= $totalPages ?>
            </span>

            <?php if ($page < $totalPages): ?>
                <a href="<?= $escape($queryUrl($page + 1)) ?>"
                   class="px-3 py-2 border border-slate-200 rounded-sm bg-white">
                    Next
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>
