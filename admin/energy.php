<?php
session_start();
if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit;
}
require '../config.php';
require_once __DIR__ . '/../lib/energy.php';

$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'price') {
            $unit = (float) ($_POST['unit_price'] ?? 0);
            $each = (int) ($_POST['energy_per_pen'] ?? 0);
            $period = energy_period((string) ($_POST['period'] ?? '15minutes'));
            if ($unit <= 0) throw new RuntimeException('单价必须大于 0');
            if ($each < 30000) throw new RuntimeException('单笔能量至少 30000');
            energy_set($pdo, 'unit_price', (string) $unit);
            energy_set($pdo, 'energy_per_pen', (string) $each);
            energy_set($pdo, 'period', $period);
            $notice = '价格已保存。机器人下发按这个默认值计算。';
        } elseif ($action === 'api') {
            $base = trim((string) ($_POST['api_base'] ?? ''));
            $path = trim((string) ($_POST['api_path'] ?? ''));
            $parts = parse_url($base);
            if (($parts['scheme'] ?? '') !== 'https') throw new RuntimeException('微度地址必须是 https');
            if (stripos($path, '.html') !== false || stripos($base, 'api_v2.html') !== false) {
                throw new RuntimeException('这是对接文档网址，不是接口。根地址填 https://weidubot.cc ，下单路径填 /api/v2/buy_energy 。Key 和 Secret 用弹窗里那一对，Secret 不能留空。');
            }
            if ($path === '' || $path[0] !== '/' || strpos($path, '..') !== false) throw new RuntimeException('接口路径无效');
            energy_set($pdo, 'api_base', $base);
            energy_set($pdo, 'api_path', $path);
            energy_set($pdo, 'api_key', trim((string) ($_POST['api_key'] ?? '')));
            $secret = trim((string) ($_POST['api_secret'] ?? ''));
            if ($secret !== '') energy_set($pdo, 'api_secret', $secret);
            energy_set($pdo, 'live', isset($_POST['live']) ? '1' : '0');
            $notice = isset($_POST['live']) ? '实盘已打开。下发会请求微度。' : '接口已保存。当前仍是模拟派发。';
        } elseif ($action === 'balance') {
            $info = preg_replace('#/[^/]+$#', '/user_info', energy_get($pdo, 'api_path', '/api/v2/buy_energy'));
            $json = energy_weidu($pdo, 'GET', $info ?: '/api/v2/user_info');
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $notice = '微度余额 TRX ' . ($data['balance_trx'] ?? '—') . ' · USDT ' . ($data['balance_usdt'] ?? '—');
        } elseif ($action === 'user') {
            $id = preg_replace('/\D/', '', (string) ($_POST['telegram_id'] ?? ''));
            $quota = (int) ($_POST['quota'] ?? 0);
            if (!preg_match('/^\d{5,20}$/', $id)) throw new RuntimeException('Telegram ID 应为 5–20 位数字');
            if ($quota < 0) throw new RuntimeException('剩余额度不能为负');
            $note = function_exists('mb_substr') ? mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 40) : substr(trim((string) ($_POST['note'] ?? '')), 0, 40);
            $enabled = isset($_POST['enabled']) ? 1 : 0;
            energy_install($pdo);
            $prev = $pdo->prepare('SELECT quota FROM flash_whitelist WHERE telegram_id = ?');
            $prev->execute([$id]);
            $oldQuota = $prev->fetchColumn();
            $had = $oldQuota !== false;
            $oldQuota = $had ? (int) $oldQuota : 0;
            $pdo->prepare('INSERT INTO flash_whitelist (telegram_id, note, quota, enabled) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE note = VALUES(note), quota = VALUES(quota), enabled = VALUES(enabled)')
                ->execute([$id, $note, $quota, $enabled]);
            $notice = '用户已保存。同一 ID 再次保存会覆盖备注、剩余额度和状态，已用次数保留。';
            if ($enabled === 1 && $quota > $oldQuota) {
                $added = $quota - $oldQuota;
                $sent = energy_tg('sendMessage', [
                    'chat_id' => $id,
                    'parse_mode' => 'HTML',
                    'text' => "额度已到账\n本次增加 <b>{$added}</b> 笔\n当前剩余 <b>{$quota}</b> 笔\n发送波场地址即可查询并下发能量。",
                ]);
                $notice = $sent
                    ? "已增加 {$added} 笔，并已通知该用户。"
                    : "已增加 {$added} 笔，但机器人消息没发出。请让对方先打开机器人并点过开始。";
            }
        } elseif ($action === 'remove') {
            $id = preg_replace('/\D/', '', (string) ($_POST['telegram_id'] ?? ''));
            $pdo->prepare('DELETE FROM flash_whitelist WHERE telegram_id = ?')->execute([$id]);
            $notice = '已移除';
        }
    } catch (Throwable $e) {
        $error = energy_clean($e->getMessage());
    }
}

$unit = energy_get($pdo, 'unit_price', '2');
$each = energy_get($pdo, 'energy_per_pen', '65000');
$period = energy_period(energy_get($pdo, 'period', '15minutes'));
$apiBase = energy_get($pdo, 'api_base', 'https://weidubot.cc');
$apiPath = energy_get($pdo, 'api_path', '/api/v2/buy_energy');
$apiKey = energy_get($pdo, 'api_key', '');
$live = energy_get($pdo, 'live', '0') === '1';
$users = $pdo->query('SELECT telegram_id, note, quota, used_count, enabled FROM flash_whitelist ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$perPage = 20;
$orderTotal = (int) $pdo->query('SELECT COUNT(*) FROM flash_orders')->fetchColumn();
$orderPages = max(1, (int) ceil($orderTotal / $perPage));
$orderPage = max(1, (int) ($_GET['page'] ?? 1));
if ($orderPage > $orderPages) $orderPage = $orderPages;
$orderOffset = ($orderPage - 1) * $perPage;
$orders = $pdo->query('SELECT o.telegram_id, o.address, o.pens, o.energy, o.price_trx, o.status, o.upstream, o.created_at, u.username, u.first_name
    FROM flash_orders o
    LEFT JOIN users u ON u.id = o.telegram_id
    ORDER BY o.id DESC
    LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $orderOffset)->fetchAll(PDO::FETCH_ASSOC);
$statusText = ['ok' => '成功', 'failed' => '失败', 'simulated' => '模拟'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>闪租</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="bg-gray-100 min-h-screen">
<?php include 'nav.php'; ?>
<div class="max-w-5xl mx-auto px-4 py-8">
    <h1 class="text-2xl font-bold text-gray-800">闪租</h1>
    <p class="text-sm text-gray-500 mt-2">用户在机器人里发送波场地址即可查询。只有白名单能下发。默认 1 笔 2 TRX、65000 能量、15 分钟。</p>

    <?php if ($notice): ?><div class="mt-4 rounded-xl bg-green-50 border border-green-200 text-green-800 px-4 py-3 text-sm"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="mt-4 rounded-xl bg-red-50 border border-red-200 text-red-800 px-4 py-3 text-sm"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="grid md:grid-cols-2 gap-4 mt-6">
        <form method="post" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
            <input type="hidden" name="action" value="price">
            <h2 class="font-semibold text-gray-800">价格</h2>
            <p class="text-xs text-gray-500 mt-1 mb-4">下 2 笔按两倍扣 TRX 和额度。</p>
            <label class="block text-xs text-gray-500 mb-1">单价 TRX</label>
            <input name="unit_price" value="<?= htmlspecialchars($unit) ?>" class="w-full mb-3 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="block text-xs text-gray-500 mb-1">单笔能量</label>
            <input name="energy_per_pen" value="<?= htmlspecialchars($each) ?>" class="w-full mb-3 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="block text-xs text-gray-500 mb-1">时长</label>
            <select name="period" class="w-full mb-4 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
                <?php foreach (['15minutes' => '15 分钟', '1h' => '1 小时', '1day' => '1 天', '3day' => '3 天'] as $val => $label): ?>
                    <option value="<?= $val ?>" <?= $period === $val ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
            <button class="px-4 py-2.5 bg-indigo-600 text-white rounded-xl text-sm">保存价格</button>
        </form>

        <form method="post" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
            <input type="hidden" name="action" value="api">
            <h2 class="font-semibold text-gray-800">微度接口</h2>
            <p class="text-xs text-gray-500 mt-1 mb-4">根地址填 https://weidubot.cc ，路径填 /api/v2/buy_energy 。api_v2.html 是文档，不能当接口。Key、Secret 用微度弹窗里的那一对，Secret 留空表示不改。</p>
            <label class="block text-xs text-gray-500 mb-1">接口根地址</label>
            <input name="api_base" value="<?= htmlspecialchars($apiBase) ?>" class="w-full mb-3 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="block text-xs text-gray-500 mb-1">下单路径</label>
            <input name="api_path" value="<?= htmlspecialchars($apiPath) ?>" class="w-full mb-3 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="block text-xs text-gray-500 mb-1">API Key</label>
            <input name="api_key" value="<?= htmlspecialchars($apiKey) ?>" autocomplete="off" class="w-full mb-3 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="block text-xs text-gray-500 mb-1">Secret</label>
            <input name="api_secret" type="password" value="" placeholder="留空则不修改" autocomplete="off" class="w-full mb-3 px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="flex items-center gap-2 text-sm text-gray-700 mb-4"><input type="checkbox" name="live" <?= $live ? 'checked' : '' ?>> 实盘下发</label>
            <button class="px-4 py-2.5 bg-indigo-600 text-white rounded-xl text-sm">保存接口</button>
        </form>
    </div>

    <form method="post" class="mt-4">
        <input type="hidden" name="action" value="balance">
        <button class="px-4 py-2.5 bg-white border border-gray-200 rounded-xl text-sm">查询微度余额</button>
    </form>

    <form method="post" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 mt-4">
        <input type="hidden" name="action" value="user">
        <h2 class="font-semibold text-gray-800">白名单额度</h2>
        <p class="text-xs text-gray-500 mt-1 mb-4">不是白名单的用户，机器人里点下发会提示无法使用。</p>
        <div class="grid sm:grid-cols-2 gap-3">
            <input name="telegram_id" placeholder="Telegram 数字 ID" class="px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <input name="note" placeholder="备注，如客服" class="px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <input name="quota" value="10" class="px-3 py-2.5 border border-gray-200 rounded-xl text-sm">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" checked> 启用</label>
        </div>
        <button class="mt-3 px-4 py-2.5 bg-indigo-600 text-white rounded-xl text-sm">保存用户</button>
        <div class="mt-4 divide-y">
            <?php foreach ($users as $user): ?>
                <div class="py-3 flex flex-wrap items-center justify-between gap-3 text-sm">
                    <div>
                        <div class="font-mono"><?= htmlspecialchars($user['telegram_id']) ?></div>
                        <div class="text-gray-500 text-xs mt-1"><?= htmlspecialchars($user['note'] ?: '无备注') ?> · <?= (int) $user['enabled'] === 1 ? '启用' : '停用' ?></div>
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="font-mono">剩 <?= (int) $user['quota'] ?> · 已用 <?= (int) $user['used_count'] ?></span>
                        <button form="remove-<?= htmlspecialchars($user['telegram_id']) ?>" class="px-3 py-2 border border-gray-200 rounded-xl" type="submit">移除</button>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if (!$users): ?><p class="text-sm text-gray-500 py-3">还没有白名单。</p><?php endif; ?>
        </div>
    </form>
    <?php foreach ($users as $user): ?>
        <form id="remove-<?= htmlspecialchars($user['telegram_id']) ?>" method="post">
            <input type="hidden" name="action" value="remove">
            <input type="hidden" name="telegram_id" value="<?= htmlspecialchars($user['telegram_id']) ?>">
        </form>
    <?php endforeach; ?>

    <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 mt-4">
        <div class="flex items-center justify-between gap-3 mb-3">
            <h2 class="font-semibold text-gray-800">下发记录</h2>
            <span class="text-xs text-gray-500">共 <?= $orderTotal ?> 条 · 第 <?= $orderPage ?> / <?= $orderPages ?> 页</span>
        </div>
        <?php if (!$orders): ?><p class="text-sm text-gray-500">还没有记录。</p><?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead>
                    <tr class="text-xs text-gray-500 border-b">
                        <th class="py-2 pr-3 font-medium">时间</th>
                        <th class="py-2 pr-3 font-medium">用户</th>
                        <th class="py-2 pr-3 font-medium">接收地址</th>
                        <th class="py-2 pr-3 font-medium">笔数</th>
                        <th class="py-2 pr-3 font-medium">能量</th>
                        <th class="py-2 pr-3 font-medium">状态</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $order): ?>
                    <?php
                        $uname = trim((string) ($order['username'] ?? ''));
                        $shown = $uname !== '' ? '@' . $uname : (trim((string) ($order['first_name'] ?? '')) ?: '未记录');
                        $st = (string) $order['status'];
                        $badge = $st === 'ok' ? 'bg-green-50 text-green-700' : ($st === 'failed' ? 'bg-red-50 text-red-700' : 'bg-gray-100 text-gray-600');
                    ?>
                    <tr class="border-b align-top">
                        <td class="py-3 pr-3 whitespace-nowrap text-gray-600"><?= htmlspecialchars((string) $order['created_at']) ?></td>
                        <td class="py-3 pr-3">
                            <div><?= htmlspecialchars($shown) ?></div>
                            <div class="text-xs text-gray-400 font-mono mt-0.5"><?= htmlspecialchars((string) $order['telegram_id']) ?></div>
                        </td>
                        <td class="py-3 pr-3 font-mono text-xs break-all max-w-xs"><?= htmlspecialchars((string) $order['address']) ?></td>
                        <td class="py-3 pr-3 whitespace-nowrap"><?= (int) $order['pens'] ?> 笔</td>
                        <td class="py-3 pr-3 whitespace-nowrap"><?= number_format((int) $order['energy']) ?></td>
                        <td class="py-3 pr-3">
                            <span class="inline-block px-2 py-0.5 rounded-full text-xs <?= $badge ?>"><?= htmlspecialchars($statusText[$st] ?? $st) ?></span>
                            <?php if (trim((string) $order['upstream']) !== ''): ?>
                                <div class="text-xs text-gray-500 mt-1 max-w-xs"><?= htmlspecialchars((string) $order['upstream']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($orderPages > 1): ?>
            <div class="flex items-center justify-end gap-2 mt-4 text-sm">
                <?php if ($orderPage > 1): ?>
                    <a class="px-3 py-2 border border-gray-200 rounded-xl" href="?page=<?= $orderPage - 1 ?>">上一页</a>
                <?php endif; ?>
                <?php if ($orderPage < $orderPages): ?>
                    <a class="px-3 py-2 border border-gray-200 rounded-xl" href="?page=<?= $orderPage + 1 ?>">下一页</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
</body>
</html>
