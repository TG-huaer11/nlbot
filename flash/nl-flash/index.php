<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
flash_boot();

$error = '';
$done = '';
$lookup = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    flash_check_csrf();
    $tg = preg_replace('/\D/', '', (string) ($_POST['telegram_id'] ?? '')) ?? '';
    $action = (string) ($_POST['action'] ?? 'lookup');
    if (!preg_match('/^\d{5,20}$/', $tg)) {
        $error = 'Telegram ID 应为 5–20 位数字';
    } else {
        $stmt = flash_db()->prepare('SELECT telegram_id, note, quota, used_count, enabled FROM flash_whitelist WHERE telegram_id = ?');
        $stmt->execute([$tg]);
        $user = $stmt->fetch();
        if (!$user || (int) $user['enabled'] !== 1) {
            $error = '这个 Telegram ID 不在白名单，或已被停用';
        } elseif ($action === 'order') {
            $address = trim((string) ($_POST['address'] ?? ''));
            $pens = (int) ($_POST['pens'] ?? 1);
            if (!preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address)) {
                $error = '请填写有效的 TRON 地址';
            } elseif ($pens !== 1 && $pens !== 2) {
                $error = '一次只能下 1 笔或 2 笔';
            } else {
                $last = (int) ($_SESSION['flash_last'][$tg] ?? 0);
                if (time() - $last < 8) {
                    $error = '操作太频繁，请 8 秒后再试';
                } else {
                    $unit = (float) flash_get('unit_price', '0');
                    $each = (int) flash_get('energy_per_pen', '0');
                    if ($unit <= 0 || $each < 30000) {
                        $error = '后台还没设置有效单价或能量（单笔至少 30000）';
                    } else {
                        $energy = $each * $pens;
                        $price = number_format($unit * $pens, 2, '.', '');
                        $pdo = flash_db();
                        $pdo->beginTransaction();
                        $lock = $pdo->prepare('UPDATE flash_whitelist SET quota = quota - ?, used_count = used_count + ? WHERE telegram_id = ? AND enabled = 1 AND quota >= ?');
                        $lock->execute([$pens, $pens, $tg, $pens]);
                        if ($lock->rowCount() !== 1) {
                            $pdo->rollBack();
                            $error = '剩余额度不足';
                        } else {
                            $status = 'simulated';
                            $upstream = '模拟派发：未调用微度。后台开启实盘并保存密钥后才会真正下单。';
                            $failed = false;
                            if (flash_get('live') === '1') {
                                try {
                                    $path = flash_get('api_path', '/api/v2/buy_energy');
                                    if ($path === '' || $path[0] !== '/') {
                                        $path = '/' . $path;
                                    }
                                    $json = flash_weidu('POST', $path, [
                                        'count' => (string) $energy,
                                        'period' => flash_period(flash_get('period', '1h')),
                                        'address' => $address,
                                    ]);
                                    $data = is_array($json['data'] ?? null) ? $json['data'] : [];
                                    $sn = (string) ($data['order_sn'] ?? $data['order_id'] ?? 'accepted');
                                    $bits = ['微度已受理', $sn];
                                    if (isset($data['amount'])) {
                                        $bits[] = '扣 ' . $data['amount'] . ' TRX';
                                    }
                                    if (isset($data['fee'])) {
                                        $bits[] = '手续费 ' . $data['fee'];
                                    }
                                    if (isset($data['balance'])) {
                                        $bits[] = '余额 ' . $data['balance'];
                                    }
                                    $upstream = implode(' · ', $bits);
                                    $status = 'ok';
                                } catch (Throwable $e) {
                                    $pdo->prepare('UPDATE flash_whitelist SET quota = quota + ?, used_count = GREATEST(used_count - ?, 0) WHERE telegram_id = ?')->execute([$pens, $pens, $tg]);
                                    $msg = flash_cut($e->getMessage(), 500);
                                    $pdo->prepare('INSERT INTO flash_orders (telegram_id, address, pens, energy, price_trx, status, upstream) VALUES (?,?,?,?,?,?,?)')
                                        ->execute([$tg, $address, $pens, $energy, $price, 'failed', $msg]);
                                    $pdo->commit();
                                    $failed = true;
                                    $error = $msg;
                                }
                            }
                            if (!$failed) {
                                $pdo->prepare('INSERT INTO flash_orders (telegram_id, address, pens, energy, price_trx, status, upstream) VALUES (?,?,?,?,?,?,?)')
                                    ->execute([$tg, $address, $pens, $energy, $price, $status, flash_cut($upstream, 500)]);
                                $pdo->commit();
                                $_SESSION['flash_last'][$tg] = time();
                                $done = $status === 'ok' ? $upstream : ('已记下模拟订单，扣了 ' . $pens . ' 笔额度，应付 ' . $price . ' TRX');
                            }
                        }
                    }
                }
            }
        }
        if ($error === '' || $lookup === null) {
            $stmt->execute([$tg]);
            $lookup = $stmt->fetch() ?: null;
        }
    }
}

$price = flash_get('unit_price', '2.5');
$energy = flash_get('energy_per_pen', '65000');
$period = flash_period_label(flash_get('period', '1h'));
$live = flash_get('live') === '1' ? '实盘已开，下单会请求微度。' : '现在是模拟派发，只扣额度，不会请求微度。';
$csrf = flash_h(flash_csrf());
$tgValue = flash_h((string) ($_POST['telegram_id'] ?? $_GET['tg'] ?? ''));

$body = '<section class="card"><p>FLASH RENT</p><h1>白名单闪租</h1><p>只有后台登记过的 Telegram 用户能下单。当前单笔 ' . flash_h($price) . ' TRX / ' . flash_h($energy) . ' 能量，时长 ' . flash_h($period) . '。' . flash_h($live) . '</p></section>';
$body .= '<section class="card"><form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="lookup"><label>Telegram 数字 ID</label><input name="telegram_id" value="' . $tgValue . '" inputmode="numeric" required><button type="submit">查询额度</button></form></section>';

if ($lookup && (int) $lookup['enabled'] === 1) {
    $left = (int) $lookup['quota'];
    $body .= '<section class="card"><h2>可以下单</h2><p>' . flash_h((string) $lookup['note']) . ' · 剩余 ' . $left . ' 笔 · 已用 ' . (int) $lookup['used_count'] . '</p>';
    $body .= '<form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="order"><input type="hidden" name="telegram_id" value="' . flash_h((string) $lookup['telegram_id']) . '">';
    $body .= '<label>接收能量的 TRON 地址</label><input name="address" required placeholder="T 开头"><label>笔数</label><select name="pens"><option value="1">1 笔</option><option value="2"' . ($left < 2 ? ' disabled' : '') . '>2 笔</option></select><button type="submit"' . ($left < 1 ? ' disabled' : '') . '>提交闪租</button></form></section>';
    $orders = flash_db()->prepare('SELECT address, pens, price_trx, status, upstream, created_at FROM flash_orders WHERE telegram_id = ? ORDER BY id DESC LIMIT 8');
    $orders->execute([(string) $lookup['telegram_id']]);
    $rows = '';
    foreach ($orders as $order) {
        $rows .= '<tr><td>' . flash_h((string) $order['created_at']) . '<br><code>' . flash_h((string) $order['address']) . '</code></td><td>' . (int) $order['pens'] . ' 笔<br>' . flash_h((string) $order['price_trx']) . ' TRX<br>' . flash_h((string) $order['status']) . '<br>' . flash_h((string) $order['upstream']) . '</td></tr>';
    }
    if ($rows !== '') {
        $body .= '<section class="card"><h2>最近订单</h2><table>' . $rows . '</table></section>';
    }
}

if ($done !== '') {
    $body .= '<section class="card"><p>' . flash_h($done) . '</p></section>';
}
if ($error !== '') {
    $body .= '<section class="card"><p class="bad">' . flash_h($error) . '</p></section>';
}

echo flash_page('白名单闪租', $body);
