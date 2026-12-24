<?php
require '../config.php';
require_once __DIR__ . '/../lib/energy.php';

// ==================== 从数据库读取转发接收人 ====================
$owner_chat_id = 0;
try {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'owner_chat_id' LIMIT 1");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && is_numeric($row['value'])) {
        $owner_chat_id = (int)$row['value'];
    }
} catch (Exception $e) {
    $owner_chat_id = 8295042957; // 默认值，防止报错
}
define('OWNER_CHAT_ID', $owner_chat_id);

$update = json_decode(file_get_contents('php://input'), true);
if (!$update) exit;

if (isset($update['callback_query'])) {
    energy_on_callback($pdo, $update['callback_query']);
    exit;
}

if (!isset($update['message'])) exit;

$message    = $update['message'];
$chat_id    = $message['chat']['id'];
$text       = trim($message['text'] ?? '');
$message_id = $message['message_id'] ?? null;
$from       = $message['from'] ?? null;

// ====================== 记录用户（轻量，放前面） ======================
if ($from) {
    $pdo->prepare("INSERT INTO users (id, username, first_name, last_name, joined_at, last_active) 
                  VALUES (?, ?, ?, ?, NOW(), NOW()) 
                  ON DUPLICATE KEY UPDATE username=VALUES(username), first_name=VALUES(first_name), last_active=NOW()")
       ->execute([
           $from['id'],
           $from['username'] ?? '',
           $from['first_name'] ?? '',
           $from['last_name'] ?? ''
       ]);
}

// ====================== TRC20 地址自动查询（优先处理） ======================
if (isTrc20Address($text)) {
    $result = queryTrc20USDTDetail($text);
    $tip = "\n\n白名单用户可点下方按钮下发能量。";
    if ($from) {
        $viewer = energy_user($pdo, (string) $from['id']);
        if ($viewer && (int) $viewer['enabled'] === 1) {
            $tip = "\n\n剩余 <b>" . (int) $viewer['quota'] . "</b> 笔 · 已用 <b>" . (int) $viewer['used_count'] . "</b> 笔";
        }
    }

    sendTelegram('sendMessage', [
        'chat_id' => $chat_id,
        'text' => $result . $tip,
        'parse_mode' => 'HTML',
        'reply_to_message_id' => $message_id,
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => '为该地址下发能量', 'callback_data' => 'i:' . $text]],
            ],
        ], JSON_UNESCAPED_UNICODE),
    ]);
    exit;
}

// ====================== 仅作者可使用的双向回复 ======================
if ($chat_id == OWNER_CHAT_ID && isset($message['reply_to_message'])) {
    $reply_to = $message['reply_to_message'];
    $original_text = $reply_to['text'] ?? '';

    if (preg_match('/🆔 <b>ID：<\/b> <code>(\d+)<\/code>/', $original_text, $matches)) {
        $target_user_id = (int)$matches[1];

        if ($target_user_id > 0 && $target_user_id != OWNER_CHAT_ID && !empty($text)) {

            $send_data = ['chat_id' => $target_user_id, 'parse_mode' => 'HTML'];

            if (isset($message['photo'])) {
                $photo = end($message['photo'])['file_id'];
                $send_data['photo'] = $photo;
                $send_data['caption'] = $text;
                $method = 'sendPhoto';
            } else {
                $send_data['text'] = $text;
                $method = 'sendMessage';
            }

            sendTelegram($method, $send_data);

            sendTelegram('sendMessage', [
                'chat_id' => OWNER_CHAT_ID,
                'text' => "✅ 已成功回复给用户 <code>{$target_user_id}</code>",
                'parse_mode' => 'HTML',
                'reply_to_message_id' => $message_id
            ]);
        }
    }
    exit;
}

// ====================== 【核心优化】优先回复用户 ======================
$handled = false;
if (!empty($text)) {
    $stmt = $pdo->prepare("SELECT * FROM menu_buttons WHERE is_active = 1 ORDER BY sort_order ASC");
    $stmt->execute();
    $buttons = $stmt->fetchAll();

    foreach ($buttons as $btn) {
        $btn_name = trim($btn['button_name']);
        $btn_cmd  = trim($btn['command']);

        similar_text($text, $btn_name, $p1);
        similar_text($text, $btn_cmd, $p2);

        if ($text === $btn_name || $text === $btn_cmd || max($p1, $p2) > 75) {
            $reply_text = $btn['reply_text'] ?: '功能开发中...';
            $photo_url  = $btn['photo_url'] ?? '';

            if (!empty($photo_url)) {
                sendTelegram('sendPhoto', [
                    'chat_id' => $chat_id,
                    'photo' => $photo_url,
                    'caption' => $reply_text,
                    'parse_mode' => 'HTML'
                ]);
            } else {
                sendTelegram('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => $reply_text,
                    'parse_mode' => 'HTML'
                ]);
            }
            $handled = true;
            break;
        }
    }
}

if (!$handled) {
    sendKeyboard($chat_id);
}

// ====================== 【放在最后】转发用户消息给作者 ======================
if ($from && $chat_id != OWNER_CHAT_ID) {
    $user_info = "👤 <b>用户：</b> {$from['first_name']} " .
                 (!empty($from['last_name']) ? $from['last_name'] : '') . "\n";
    $user_info .= "🆔 <b>ID：</b> <code>{$from['id']}</code>\n";
    $user_info .= "🔗 <b>用户名：</b> @" . ($from['username'] ?? '无') . "\n\n";

    $forward_text = $user_info . "💬 <b>消息内容：</b>\n" .
                   ($text ?: '[非文本消息或媒体]');

    sendTelegram('sendMessage', [
        'chat_id' => OWNER_CHAT_ID,
        'text' => $forward_text,
        'parse_mode' => 'HTML'
    ]);

    if (isset($message['photo']) || isset($message['document']) || isset($message['voice']) ||
        isset($message['video']) || isset($message['sticker']) || isset($message['audio'])) {

        sendTelegram('forwardMessage', [
            'chat_id' => OWNER_CHAT_ID,
            'from_chat_id' => $chat_id,
            'message_id' => $message_id
        ]);
    }
}

function sendTelegram($method, $data) {
    $url = "https://api.telegram.org/bot" . BOT_TOKEN . "/" . $method;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $data,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_NOSIGNAL       => 1
    ]);
    $result = curl_exec($ch);
    curl_close($ch);
    return json_decode($result, true);
}

function sendKeyboard($chat_id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT button_name FROM menu_buttons WHERE is_active = 1 ORDER BY sort_order ASC");
    $stmt->execute();
    $buttons = $stmt->fetchAll();

    $keyboard = ['keyboard' => [], 'resize_keyboard' => true];
    $row = [];
    foreach ($buttons as $b) {
        $row[] = ['text' => $b['button_name']];
        if (count($row) >= 2) {
            $keyboard['keyboard'][] = $row;
            $row = [];
        }
    }
    if (!empty($row)) $keyboard['keyboard'][] = $row;

    sendTelegram('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "请选择下方功能：",
        'reply_markup' => json_encode($keyboard)
    ]);
}

function isTrc20Address($addr) {
    $addr = trim($addr);
    return (strlen($addr) === 34 && preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $addr));
}

function queryTrc20USDTDetail($address) {
    $address = trim($address);
    $cacheFile = sys_get_temp_dir() . '/nl_tron_' . md5($address) . '.json';
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 30) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['full']) && !empty($cached['text'])) {
            return $cached['text'];
        }
    }

    $account = tronHttp('https://api.trongrid.io/v1/accounts/' . rawurlencode($address));
    if (!is_array($account) || empty($account['success']) || isset($account['Error'])) {
        $account = tronHttp('https://api.trongrid.io/wallet/getaccount', json_encode([
            'address' => $address,
            'visible' => true,
        ]), true);
    }

    $trx = null;
    $usdt = null;
    $inactive = false;
    if (isset($account['data']) && is_array($account['data'])) {
        $row = $account['data'][0] ?? null;
        if (!is_array($row)) {
            $inactive = true;
        } else {
            $trx = ((float) ($row['balance'] ?? 0)) / 1000000;
            $usdt = 0.0;
            foreach (($row['trc20'] ?? []) as $item) {
                if (!is_array($item)) continue;
                foreach ($item as $contract => $amount) {
                    if ($contract === 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t') {
                        $usdt = ((float) $amount) / 1000000;
                    }
                }
            }
        }
    } elseif (is_array($account) && isset($account['balance'])) {
        $trx = ((float) $account['balance']) / 1000000;
    } elseif (!is_array($account) || isset($account['Error'])) {
        return "地址：<code>{$address}</code>\n\n链上节点限流，这次没有查到。请过几秒再发一次，不要把 0 当成真实余额。";
    } else {
        $inactive = true;
    }

    if ($inactive) {
        $msg = "<b>🔍 TRC-20 地址查询</b>\n\n地址：<code>{$address}</code>\n\n⚠️ 地址未激活，链上没有 TRX / USDT。";
        file_put_contents($cacheFile, json_encode(['full' => true, 'text' => $msg], JSON_UNESCAPED_UNICODE));
        return $msg;
    }

    $resource = tronResource($address);
    $msg = "<b>🔍 TRC-20 地址查询</b>\n\n";
    $msg .= "地址：<code>{$address}</code>\n\n";
    $msg .= "💰 <b>TRX 余额：</b> " . ($trx === null ? '未查到' : number_format($trx, 6) . " TRX") . "\n";
    $msg .= "💵 <b>USDT 余额：</b> " . ($usdt === null ? '未查到' : number_format($usdt, 6) . " USDT") . "\n\n";
    $full = false;
    if (is_array($resource)) {
        $freeNetLimit = (int) ($resource['freeNetLimit'] ?? 0);
        $freeNetUsed  = (int) ($resource['freeNetUsed'] ?? 0);
        $netLimit     = (int) ($resource['NetLimit'] ?? 0);
        $netUsed      = (int) ($resource['NetUsed'] ?? 0);
        $totalBandwidth = $freeNetLimit + $netLimit;
        $remainingBandwidth = max(0, $totalBandwidth - $freeNetUsed - $netUsed);
        $energyLimit = (int) ($resource['EnergyLimit'] ?? 0);
        $energyUsed  = (int) ($resource['EnergyUsed'] ?? 0);
        $remainingEnergy = max(0, $energyLimit - $energyUsed);
        $msg .= "📡 带宽：<b>" . number_format($remainingBandwidth) . "</b> / " . number_format($totalBandwidth) . "\n";
        $msg .= "⚡ 能量：<b>" . number_format($remainingEnergy) . "</b> / " . number_format($energyLimit) . "\n";
        $full = true;
    } else {
        $msg .= "📡 带宽 / ⚡ 能量：节点限流，这次没查到。上面的余额是准的。\n";
    }

    if ($full) {
        file_put_contents($cacheFile, json_encode(['full' => true, 'text' => $msg], JSON_UNESCAPED_UNICODE));
    }
    return $msg;
}

function tronResource($address) {
    $body = json_encode(['address' => $address, 'visible' => true]);
    $nodes = [
        'https://api.trongrid.io/wallet/getaccountresource',
        'https://api.tronstack.io/wallet/getaccountresource',
        'https://tron-mainnet.token.im/wallet/getaccountresource',
    ];
    $best = null;
    foreach ($nodes as $url) {
        $resource = tronHttp($url, $body, true);
        if (!is_array($resource) || isset($resource['Error']) || isset($resource['error'])) {
            continue;
        }
        if (!isset($resource['freeNetLimit']) && !isset($resource['EnergyLimit']) && !isset($resource['NetLimit'])) {
            continue;
        }
        if (isset($resource['EnergyLimit']) && (int) $resource['EnergyLimit'] > 0) {
            return $resource;
        }
        if ($best === null) {
            $best = $resource;
        }
    }

    $acct = null;
    foreach (['https://api.trongrid.io/wallet/getaccount', 'https://api.tronstack.io/wallet/getaccount'] as $url) {
        $try = tronHttp($url, $body, true);
        if (is_array($try) && isset($try['account_resource']) && is_array($try['account_resource'])) {
            $acct = $try;
            break;
        }
    }
    if ($acct === null) {
        return $best;
    }

    $ar = $acct['account_resource'];
    $delegatedSun = (int) ($ar['acquired_delegated_frozenV2_balance_for_energy'] ?? 0)
        + (int) ($ar['acquired_delegated_frozen_balance_for_energy'] ?? 0);
    if ($delegatedSun <= 0) {
        return $best;
    }

    if (!is_array($best)) {
        $best = [];
    }
    $ratio = 0.0;
    if (!empty($best['TotalEnergyWeight'])) {
        $ratio = ((float) $best['TotalEnergyLimit']) / ((float) $best['TotalEnergyWeight']);
    }
    if ($ratio <= 0) {
        $ratio = 9.74;
    }
    $limit = (int) round(($delegatedSun / 1000000) * $ratio);
    $used = (int) ($ar['energy_usage'] ?? ($best['EnergyUsed'] ?? 0));
    if ($limit > (int) ($best['EnergyLimit'] ?? 0)) {
        $best['EnergyLimit'] = $limit;
        $best['EnergyUsed'] = $used;
    }
    return $best;
}

function tronHttp($url, $postData = null, $post = false) {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
    ];
    if ($post || $postData !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $postData ?? '';
    }
    curl_setopt_array($ch, $opts);
    $result = curl_exec($ch);
    curl_close($ch);
    $json = json_decode((string) $result, true);
    return is_array($json) ? $json : ['Error' => 'empty'];
}
?>
