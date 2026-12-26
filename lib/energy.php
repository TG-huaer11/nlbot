<?php
// 闪租：白名单、价格、微度下单。机器人与后台共用主站数据库。

function energy_install(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS flash_settings (
        name VARCHAR(64) PRIMARY KEY,
        value TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS flash_whitelist (
        id INT AUTO_INCREMENT PRIMARY KEY,
        telegram_id VARCHAR(20) NOT NULL UNIQUE,
        note VARCHAR(40) NOT NULL DEFAULT '',
        quota INT NOT NULL DEFAULT 0,
        used_count INT NOT NULL DEFAULT 0,
        enabled TINYINT NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS flash_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        telegram_id VARCHAR(20) NOT NULL,
        address VARCHAR(64) NOT NULL,
        pens INT NOT NULL,
        energy INT NOT NULL,
        price_trx DECIMAL(12,2) NOT NULL,
        status VARCHAR(20) NOT NULL,
        upstream VARCHAR(500) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX flash_orders_tg (telegram_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $defaults = [
        'unit_price' => '2',
        'energy_per_pen' => '65000',
        'period' => '15minutes',
        'api_base' => 'https://weidubot.cc',
        'api_path' => '/api/v2/buy_energy',
        'api_key' => '',
        'api_secret' => '',
        'live' => '0',
    ];
    $stmt = $pdo->prepare('INSERT IGNORE INTO flash_settings (name, value) VALUES (?, ?)');
    foreach ($defaults as $name => $value) {
        $stmt->execute([$name, $value]);
    }
    $ready = true;
}

function energy_get(PDO $pdo, string $name, string $fallback = ''): string
{
    energy_install($pdo);
    $stmt = $pdo->prepare('SELECT value FROM flash_settings WHERE name = ?');
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? $fallback : (string) $value;
}

function energy_set(PDO $pdo, string $name, string $value): void
{
    energy_install($pdo);
    $stmt = $pdo->prepare('INSERT INTO flash_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->execute([$name, $value]);
}

function energy_user(PDO $pdo, string $telegramId): ?array
{
    energy_install($pdo);
    $stmt = $pdo->prepare('SELECT telegram_id, note, quota, used_count, enabled FROM flash_whitelist WHERE telegram_id = ?');
    $stmt->execute([$telegramId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function energy_period(string $value): string
{
    if ($value === '1d' || $value === '1day') return '1day';
    if ($value === '3d' || $value === '3day') return '3day';
    if ($value === '15m' || $value === '15minutes') return '15minutes';
    return '1h';
}

function energy_period_label(string $value): string
{
    $period = energy_period($value);
    if ($period === '15minutes') return '15 分钟';
    if ($period === '1day') return '1 天';
    if ($period === '3day') return '3 天';
    return '1 小时';
}

function energy_clean(string $raw): string
{
    $stripped = trim(preg_replace('/\s+/', ' ', strip_tags($raw)) ?? '');
    if (preg_match('/just a moment|cf-browser-verification|api_v2\.html/i', $raw)) {
        return '请求打到了文档页面。根地址填 https://weidubot.cc ，下单路径填 /api/v2/buy_energy 。不要填 api_v2.html。';
    }
    if (preg_match('/<!doctype|<html|访问被拒绝|403|forbidden/i', $raw)) {
        return '访问被拒绝。请到微度后台把这台服务器的出口 IP 加白。';
    }
    if ($stripped === '') return '微度没有返回说明';
    return function_exists('mb_substr') ? mb_substr($stripped, 0, 280) : substr($stripped, 0, 280);
}

function energy_weidu(PDO $pdo, string $method, string $path, ?array $form = null): array
{
    $key = energy_get($pdo, 'api_key');
    $secret = energy_get($pdo, 'api_secret');
    if ($key === '' || $secret === '') {
        throw new RuntimeException('还没填写微度 API Key / Secret');
    }
    $base = energy_get($pdo, 'api_base', 'https://weidubot.cc');
    $parts = parse_url($base);
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (($parts['scheme'] ?? '') !== 'https' || $host === '' || $host === 'localhost' || substr($host, -6) === '.local') {
        throw new RuntimeException('微度地址必须是 https 公网域名');
    }
    if ($path === '' || $path[0] !== '/' || strpos($path, '..') !== false) {
        throw new RuntimeException('接口路径无效');
    }
    if (stripos($path, '.html') !== false || stripos($base, 'api_v2') !== false) {
        throw new RuntimeException('这是对接文档网址，不是接口。根地址填 https://weidubot.cc ，下单路径填 /api/v2/buy_energy');
    }
    $ts = (string) time();
    $sig = hash_hmac('sha256', $key . $ts, $secret);
    $headers = [
        'Accept: application/json',
        'x-api-key: ' . $key,
        'x-timestamp: ' . $ts,
        'x-signature: ' . $sig,
    ];
    $body = '';
    if (strtoupper($method) === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $body = http_build_query($form ?? []);
    }
    $ch = curl_init(rtrim($base, '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException($err !== '' ? $err : '微度请求失败');
    }
    $json = json_decode((string) $raw, true);
    if (!is_array($json) || (string) ($json['code'] ?? '') !== '1') {
        $msg = is_array($json) ? (string) ($json['msg'] ?? $json['message'] ?? '') : (string) $raw;
        throw new RuntimeException(energy_clean($msg));
    }
    return $json;
}

function energy_quote(PDO $pdo, int $pens): array
{
    $unit = (float) energy_get($pdo, 'unit_price', '2');
    $each = (int) energy_get($pdo, 'energy_per_pen', '65000');
    $period = energy_period(energy_get($pdo, 'period', '15minutes'));
    return [
        'unit' => $unit,
        'each' => $each,
        'pens' => $pens,
        'energy' => $each * $pens,
        'price' => number_format($unit * $pens, 2, '.', ''),
        'period' => $period,
        'label' => energy_period_label($period),
    ];
}

function energy_place(PDO $pdo, string $telegramId, string $address, int $pens): array
{
    $user = energy_user($pdo, $telegramId);
    if (!$user || (int) $user['enabled'] !== 1) {
        return ['ok' => false, 'alert' => '不是白名单用户，下发能量无法使用'];
    }
    if ($pens !== 1 && $pens !== 2) {
        return ['ok' => false, 'alert' => '一次只能下 1 笔或 2 笔'];
    }
    $quote = energy_quote($pdo, $pens);
    if ($quote['unit'] <= 0 || $quote['each'] < 30000) {
        return ['ok' => false, 'alert' => '后台还没设置有效单价或能量（单笔至少 30000）'];
    }
    if ((int) $user['quota'] < $pens) {
        return ['ok' => false, 'alert' => '剩余额度不足'];
    }

    $live = energy_get($pdo, 'live', '0') === '1';
    $apiPath = energy_get($pdo, 'api_path', '/api/v2/buy_energy');

    $deduct = $pdo->prepare('UPDATE flash_whitelist SET quota = quota - ?, used_count = used_count + ? WHERE telegram_id = ? AND enabled = 1 AND quota >= ?');
    $deduct->execute([$pens, $pens, $telegramId, $pens]);
    if ($deduct->rowCount() !== 1) {
        return ['ok' => false, 'alert' => '剩余额度不足'];
    }

    try {
        $status = 'simulated';
        $upstream = '模拟派发：额度已扣，未请求微度。后台打开实盘并保存密钥后才会真正下发。';
        if ($live) {
            $json = energy_weidu($pdo, 'POST', $apiPath, [
                'count' => (string) $quote['energy'],
                'period' => $quote['period'],
                'address' => $address,
            ]);
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $bits = ['微度已受理', (string) ($data['order_sn'] ?? $data['order_id'] ?? '已接单')];
            if (isset($data['amount'])) $bits[] = '扣 ' . $data['amount'] . ' TRX';
            if (isset($data['fee'])) $bits[] = '手续费 ' . $data['fee'];
            if (isset($data['balance'])) $bits[] = '余额 ' . $data['balance'];
            $status = 'ok';
            $upstream = implode(' · ', $bits);
        }
        $pdo->prepare('INSERT INTO flash_orders (telegram_id, address, pens, energy, price_trx, status, upstream) VALUES (?,?,?,?,?,?,?)')
            ->execute([$telegramId, $address, $pens, $quote['energy'], $quote['price'], $status, energy_clean($upstream)]);
        $fresh = energy_user($pdo, $telegramId);
        return [
            'ok' => true,
            'status' => $status,
            'text' => '',
            'price' => $quote['price'],
            'energy' => $quote['energy'],
            'label' => $quote['label'],
            'pens' => $pens,
            'left' => (int) ($fresh['quota'] ?? 0),
            'used' => (int) ($fresh['used_count'] ?? 0),
        ];
    } catch (Throwable $e) {
        $pdo->prepare('UPDATE flash_whitelist SET quota = quota + ?, used_count = GREATEST(used_count - ?, 0) WHERE telegram_id = ?')
            ->execute([$pens, $pens, $telegramId]);
        $msg = energy_clean($e->getMessage());
        $pdo->prepare('INSERT INTO flash_orders (telegram_id, address, pens, energy, price_trx, status, upstream) VALUES (?,?,?,?,?,?,?)')
            ->execute([$telegramId, $address, $pens, $quote['energy'], $quote['price'], 'failed', $msg]);
        return ['ok' => false, 'alert' => $msg, 'status' => 'failed'];
    }
}

function energy_tg(string $method, array $data): bool
{
    if (!defined('BOT_TOKEN') || BOT_TOKEN === '') return false;
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $data,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $json = json_decode((string) $raw, true);
    return is_array($json) && !empty($json['ok']);
}

function energy_on_callback(PDO $pdo, array $cq): void
{
    $cid = (string) ($cq['id'] ?? '');
    $from = (string) ($cq['from']['id'] ?? '');
    $data = (string) ($cq['data'] ?? '');
    $message = $cq['message'] ?? null;
    if (!is_array($message)) {
        energy_tg('answerCallbackQuery', ['callback_query_id' => $cid]);
        return;
    }
    $chatId = $message['chat']['id'];
    $messageId = $message['message_id'];

    if (!preg_match('/^([ipg]):(T[1-9A-HJ-NP-Za-km-z]{33})(?::([12]))?$/', $data, $m)) {
        energy_tg('answerCallbackQuery', ['callback_query_id' => $cid, 'text' => '按钮已失效，请重新发送地址', 'show_alert' => true]);
        return;
    }
    $action = $m[1];
    $address = $m[2];
    $pens = isset($m[3]) ? (int) $m[3] : 1;

    $user = energy_user($pdo, $from);
    if (!$user || (int) $user['enabled'] !== 1) {
        energy_tg('answerCallbackQuery', [
            'callback_query_id' => $cid,
            'text' => '不是白名单用户，下发能量无法使用',
            'show_alert' => true,
        ]);
        return;
    }

    $card = function_exists('queryTrc20USDTDetail')
        ? queryTrc20USDTDetail($address)
        : '地址：<code>' . $address . '</code>';
    $quote = energy_quote($pdo, $pens);
    $left = (int) $user['quota'];

    if ($action === 'i') {
        if ($left < 1) {
            energy_tg('answerCallbackQuery', ['callback_query_id' => $cid, 'text' => '剩余额度不足', 'show_alert' => true]);
            return;
        }
        $rows = [[['text' => '1 笔 · ' . energy_quote($pdo, 1)['price'] . ' TRX', 'callback_data' => 'p:' . $address . ':1']]];
        if ($left >= 2) {
            $rows[0][] = ['text' => '2 笔 · ' . energy_quote($pdo, 2)['price'] . ' TRX', 'callback_data' => 'p:' . $address . ':2'];
        }
        energy_tg('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'parse_mode' => 'HTML',
            'text' => $card . "\n\n选择笔数。默认 1 笔 " . energy_quote($pdo, 1)['price'] . " TRX / " . number_format(energy_quote($pdo, 1)['energy']) . " 能量 / " . energy_quote($pdo, 1)['label'] . "。\n剩余额度：<b>{$left}</b> 笔",
            'reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE),
        ]);
        energy_tg('answerCallbackQuery', ['callback_query_id' => $cid]);
        return;
    }

    if ($action === 'p') {
        if ($left < $pens) {
            energy_tg('answerCallbackQuery', ['callback_query_id' => $cid, 'text' => '剩余额度不足', 'show_alert' => true]);
            return;
        }
        energy_tg('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'parse_mode' => 'HTML',
            'text' => $card . "\n\n确认下发 <b>{$pens}</b> 笔\n价格 <b>{$quote['price']} TRX</b>\n能量 <b>" . number_format($quote['energy']) . "</b>\n时长 <b>{$quote['label']}</b>\n接收 <code>{$address}</code>",
            'reply_markup' => json_encode(['inline_keyboard' => [[
                ['text' => '确认下发', 'callback_data' => 'g:' . $address . ':' . $pens],
                ['text' => '重选笔数', 'callback_data' => 'i:' . $address],
            ]]], JSON_UNESCAPED_UNICODE),
        ]);
        energy_tg('answerCallbackQuery', ['callback_query_id' => $cid]);
        return;
    }

    $result = energy_place($pdo, $from, $address, $pens);
    if (!$result['ok']) {
        energy_tg('answerCallbackQuery', [
            'callback_query_id' => $cid,
            'text' => $result['alert'] ?? '下发失败',
            'show_alert' => true,
        ]);
        return;
    }
    $title = ($result['status'] ?? '') === 'ok' ? '下发成功' : '模拟下发';
    $left = (int) ($result['left'] ?? 0);
    $used = (int) ($result['used'] ?? 0);
    $popup = $title . '，剩余 ' . $left . ' 笔，已用 ' . $used . ' 笔';
    energy_tg('answerCallbackQuery', [
        'callback_query_id' => $cid,
        'text' => $popup,
        'show_alert' => true,
    ]);
    energy_tg('editMessageText', [
        'chat_id' => $chatId,
        'message_id' => $messageId,
        'parse_mode' => 'HTML',
        'text' => $card . "\n\n<b>{$title}</b>\n{$pens} 笔 · " . number_format((int) $result['energy']) . " 能量 · {$result['label']}\n剩余 <b>{$left}</b> 笔 · 已用 <b>{$used}</b> 笔",
        'reply_markup' => json_encode(['inline_keyboard' => []]),
    ]);
}
