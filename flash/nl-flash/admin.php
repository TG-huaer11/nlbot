<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
flash_boot();

$notice = '';
$error = '';
$needsSetup = flash_get('pin_hash', '') === '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    flash_check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'setup') {
            $pin = trim((string) ($_POST['pin'] ?? ''));
            if (strlen($pin) < 6) {
                throw new RuntimeException('口令至少 6 位');
            }
            flash_set('pin_hash', password_hash($pin, PASSWORD_DEFAULT));
            $_SESSION['flash_admin'] = hash('sha256', flash_get('pin_hash'));
            $needsSetup = false;
            $notice = '口令已设置';
        } elseif ($action === 'login') {
            $pin = trim((string) ($_POST['pin'] ?? ''));
            $hash = flash_get('pin_hash');
            if ($hash === '' || !password_verify($pin, $hash)) {
                throw new RuntimeException('口令不正确');
            }
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            $_SESSION['flash_admin'] = hash('sha256', flash_get('pin_hash'));
            $notice = '已进入后台';
        } elseif ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            header('Location: admin.php');
            exit;
        } else {
            flash_require_admin();
            if ($action === 'price') {
                $unit = (float) ($_POST['unit_price'] ?? 0);
                $energy = (int) ($_POST['energy_per_pen'] ?? 0);
                $period = flash_period((string) ($_POST['period'] ?? '1h'));
                if ($unit <= 0 || $unit > 100000) {
                    throw new RuntimeException('单价不正确');
                }
                if ($energy < 30000 || $energy > 5000000) {
                    throw new RuntimeException('单笔能量至少 30000');
                }
                flash_set('unit_price', rtrim(rtrim(number_format($unit, 4, '.', ''), '0'), '.'));
                flash_set('energy_per_pen', (string) $energy);
                flash_set('period', $period);
                $notice = '价格已保存';
            } elseif ($action === 'upstream') {
                $base = rtrim(trim((string) ($_POST['api_base'] ?? '')), '/');
                $path = trim((string) ($_POST['api_path'] ?? ''));
                if (!preg_match('#^https://#', $base)) {
                    throw new RuntimeException('接口地址必须以 https:// 开头');
                }
                if ($path === '' || $path[0] !== '/') {
                    $path = '/' . $path;
                }
                flash_set('api_base', $base);
                flash_set('api_path', $path);
                $key = trim((string) ($_POST['api_key'] ?? ''));
                $secret = trim((string) ($_POST['api_secret'] ?? ''));
                if ($key !== '') {
                    flash_set('api_key', $key);
                }
                if ($secret !== '') {
                    flash_set('api_secret', $secret);
                }
                $live = isset($_POST['live']) ? '1' : '0';
                if ($live === '1' && (flash_get('api_key') === '' || flash_get('api_secret') === '')) {
                    throw new RuntimeException('开启实盘前请先保存 API Key 和 Secret');
                }
                flash_set('live', $live);
                $notice = '接口已保存';
            } elseif ($action === 'probe') {
                $buy = flash_get('api_path', '/api/v2/buy_energy');
                $info = preg_replace('#/[^/]+$#', '/user_info', $buy) ?: '/api/v2/user_info';
                $json = flash_weidu('GET', $info);
                $data = is_array($json['data'] ?? null) ? $json['data'] : [];
                $notice = '微度余额 TRX ' . (string) ($data['balance_trx'] ?? '—') . ' · USDT ' . (string) ($data['balance_usdt'] ?? '—');
            } elseif ($action === 'user') {
                $tg = preg_replace('/\D/', '', (string) ($_POST['telegram_id'] ?? '')) ?? '';
                $note = flash_cut(trim((string) ($_POST['note'] ?? '')), 40);
                $quota = (int) ($_POST['quota'] ?? 0);
                $enabled = isset($_POST['enabled']) ? 1 : 0;
                if (!preg_match('/^\d{5,20}$/', $tg)) {
                    throw new RuntimeException('Telegram ID 应为 5–20 位数字');
                }
                if ($quota < 0 || $quota > 1000000) {
                    throw new RuntimeException('额度超出范围');
                }
                flash_db()->prepare('INSERT INTO flash_whitelist (telegram_id, note, quota, enabled) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE note = VALUES(note), quota = VALUES(quota), enabled = VALUES(enabled)')
                    ->execute([$tg, $note, $quota, $enabled]);
                $notice = '白名单已保存';
            } elseif ($action === 'remove') {
                $tg = preg_replace('/\D/', '', (string) ($_POST['telegram_id'] ?? '')) ?? '';
                flash_db()->prepare('DELETE FROM flash_whitelist WHERE telegram_id = ?')->execute([$tg]);
                $notice = '已移除';
            } elseif ($action === 'pin') {
                $pin = trim((string) ($_POST['pin'] ?? ''));
                if (strlen($pin) < 6) {
                    throw new RuntimeException('新口令至少 6 位');
                }
                flash_set('pin_hash', password_hash($pin, PASSWORD_DEFAULT));
                $_SESSION['flash_admin'] = hash('sha256', flash_get('pin_hash'));
                $notice = '口令已更新';
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$csrf = flash_h(flash_csrf());
if ($needsSetup) {
    echo flash_page('设置口令', '<section class="card"><h1>先设置后台口令</h1><p>这个口令只存在数据库，页面不会再显示。至少 6 位。</p><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="setup"><input name="pin" type="password" required minlength="6"><button type="submit">保存并进入</button></form></section>');
    exit;
}
if (!flash_admin()) {
    $extra = $error !== '' ? '<p class="bad">' . flash_h($error) . '</p>' : '';
    echo flash_page('管理员', '<section class="card"><h1>管理员</h1><p>设置单笔价格、微度接口，以及白名单额度。</p><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="login"><input name="pin" type="password" required><button type="submit">进入后台</button></form>' . $extra . '</section>');
    exit;
}

$period = flash_period(flash_get('period', '1h'));
$key = flash_get('api_key');
$masked = $key === '' ? '还没有 Key' : (substr($key, 0, 3) . '···' . substr($key, -4));
$secretState = flash_get('api_secret') === '' ? '还没有 Secret' : 'Secret 已保存';
$opts = '';
foreach (['15minutes' => '15 分钟', '1h' => '1 小时', '1day' => '1 天', '3day' => '3 天'] as $value => $label) {
    $opts .= '<option value="' . $value . '"' . ($period === $value ? ' selected' : '') . '>' . $label . '</option>';
}
$users = flash_db()->query('SELECT telegram_id, note, quota, used_count, enabled FROM flash_whitelist ORDER BY id DESC LIMIT 200');
$userRows = '';
foreach ($users as $user) {
    $userRows .= '<tr><td><code>' . flash_h((string) $user['telegram_id']) . '</code><br>' . flash_h((string) $user['note']) . '</td><td>剩 ' . (int) $user['quota'] . ' · 已用 ' . (int) $user['used_count'] . ((int) $user['enabled'] === 1 ? '' : ' · 停用') . '</td><td><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="remove"><input type="hidden" name="telegram_id" value="' . flash_h((string) $user['telegram_id']) . '"><button class="ghost" type="submit">移除</button></form></td></tr>';
}
$orders = flash_db()->query('SELECT telegram_id, address, pens, price_trx, status, upstream, created_at FROM flash_orders ORDER BY id DESC LIMIT 40');
$orderRows = '';
foreach ($orders as $order) {
    $orderRows .= '<tr><td>' . flash_h((string) $order['created_at']) . '<br><code>' . flash_h((string) $order['telegram_id']) . '</code></td><td><code>' . flash_h((string) $order['address']) . '</code><br>' . (int) $order['pens'] . ' 笔 · ' . flash_h((string) $order['price_trx']) . ' TRX · ' . flash_h((string) $order['status']) . '<br>' . flash_h((string) $order['upstream']) . '</td></tr>';
}

$body = '';
if ($notice !== '') {
    $body .= '<section class="card"><p>' . flash_h($notice) . '</p></section>';
}
if ($error !== '') {
    $body .= '<section class="card"><p class="bad">' . flash_h($error) . '</p></section>';
}
$body .= '<section class="card"><h1>价格</h1><p>用户下 2 笔按两倍扣 TRX 和额度。能量周期必须用微度的取值。</p><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="price"><div class="row three"><div><label>单价 TRX</label><input name="unit_price" value="' . flash_h(flash_get('unit_price')) . '"></div><div><label>单笔能量</label><input name="energy_per_pen" value="' . flash_h(flash_get('energy_per_pen')) . '"></div><div><label>时长</label><select name="period">' . $opts . '</select></div></div><button type="submit">保存价格</button></form></section>';
$body .= '<section class="card"><h2>白名单额度</h2><p>按 Telegram 数字 ID 增改。再保存同一个 ID 会覆盖备注、剩余额度和状态，已用次数保留。</p><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="user"><div class="row two"><div><input name="telegram_id" placeholder="Telegram ID" required></div><div><input name="note" placeholder="备注，如客服"></div><div><input name="quota" value="10" placeholder="剩余笔数"></div><div><label><input type="checkbox" name="enabled" checked style="width:auto;height:auto"> 启用</label></div></div><button type="submit">保存用户</button></form><table>' . $userRows . '</table></section>';
$body .= '<section class="card"><h2>微度接口</h2><p>POST /api/v2/buy_energy，表单 count、period、address。签名是用 Secret 对「API Key + 当前秒级时间戳」做 HMAC-SHA256，小写十六进制，放进 x-signature。留空表示不改已存密钥。当前 ' . flash_h($masked) . '。' . flash_h($secretState) . '。微度若限制 IP，需要把这台服务器的出口 IP 加白，否则会 403。</p><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="upstream"><input name="api_base" value="' . flash_h(flash_get('api_base')) . '"><input name="api_path" value="' . flash_h(flash_get('api_path')) . '"><input name="api_key" placeholder="API Key，留空不修改" autocomplete="off"><input name="api_secret" type="password" placeholder="API Secret，留空不修改" autocomplete="new-password"><label><input type="checkbox" name="live" style="width:auto;height:auto"' . (flash_get('live') === '1' ? ' checked' : '') . '> 实盘下单（关闭则只扣额度、记模拟订单）</label><div style="height:10px"></div><button type="submit">保存接口</button></form><form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="probe"><button class="ghost" type="submit">查询微度余额</button></form></section>';
$body .= '<section class="card"><h2>最近订单</h2><table>' . ($orderRows !== '' ? $orderRows : '<tr><td>还没有订单</td></tr>') . '</table></section>';
$body .= '<section class="card"><h2>改口令</h2><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="pin"><input name="pin" type="password" minlength="6" placeholder="至少 6 位" required><button class="ghost" type="submit">更新口令</button></form><form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="logout"><button class="ghost" type="submit">退出</button></form></section>';

echo flash_page('闪租后台', $body);
