<?php
require '../config.php';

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
if (!$update || !isset($update['message'])) exit;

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
    
    sendTelegram('sendMessage', [
        'chat_id' => $chat_id,
        'text' => $result,
        'parse_mode' => 'HTML',
        'reply_to_message_id' => $message_id
    ]);
    exit; // 查询后直接退出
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
    // 主人自己发消息不需要再转发和菜单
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

    // 有媒体再额外转发原消息
    if (isset($message['photo']) || isset($message['document']) || isset($message['voice']) || 
        isset($message['video']) || isset($message['sticker']) || isset($message['audio'])) {
        
        sendTelegram('forwardMessage', [
            'chat_id' => OWNER_CHAT_ID,
            'from_chat_id' => $chat_id,
            'message_id' => $message_id
        ]);
    }
}

// ====================== 辅助函数 ======================
function sendTelegram($method, $data) {
    $url = "https://api.telegram.org/bot" . BOT_TOKEN . "/" . $method;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $data,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,      // 超时缩短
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

// ====================== TRC20 相关函数（保持原样） ======================
function isTrc20Address($addr) {
    $addr = trim($addr);
    return (strlen($addr) === 34 && preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $addr));
}

function queryTrc20USDTDetail($address) {
    $address = trim($address);
    
    $trxBalance = 0;
    $usdt = 0;

    // 1. 查询 TRX 余额
    $accountData = curlPost('https://api.trongrid.io/wallet/getaccount', json_encode([
        'address' => $address,
        'visible' => true
    ]));
    
    if (isset($accountData['balance'])) {
        $trxBalance = $accountData['balance'] / 1000000;
    }

    // 2. 查询 USDT 余额
    $usdt = getUsdtBalance($address);

    // 3. 查询带宽和能量
    $resource = curlPost('https://api.trongrid.io/wallet/getaccountresource', json_encode([
        'address' => $address,
        'visible' => true
    ]));

    $freeNetLimit = $resource['freeNetLimit'] ?? 0;
    $freeNetUsed  = $resource['freeNetUsed'] ?? 0;
    $netLimit     = $resource['NetLimit'] ?? 0;
    $netUsed      = $resource['NetUsed'] ?? 0;
    $totalBandwidth = $freeNetLimit + $netLimit;
    $usedBandwidth  = $freeNetUsed + $netUsed;
    $remainingBandwidth = max(0, $totalBandwidth - $usedBandwidth);

    $energyLimit = $resource['EnergyLimit'] ?? 0;
    $energyUsed  = $resource['EnergyUsed'] ?? 0;
    $remainingEnergy = max(0, $energyLimit - $energyUsed);

    $msg = "<b>🔍 TRC-20 地址查询</b>\n\n";
    $msg .= "地址：<code>{$address}</code>\n\n";
    $msg .= "💰 <b>TRX 余额：</b> " . number_format($trxBalance, 6) . " TRX\n";
    $msg .= "💵 <b>USDT 余额：</b> " . number_format($usdt, 6) . " USDT\n\n";
    $msg .= "📡 带宽：<b>" . number_format($remainingBandwidth) . "</b> / " . number_format($totalBandwidth) . "\n";
    $msg .= "⚡ 能量：<b>" . number_format($remainingEnergy) . "</b> / " . number_format($energyLimit) . "\n";

    if ($trxBalance == 0 && $usdt == 0) {
        $msg .= "\n⚠️ 余额均为 0，或地址无效/未激活";
    }

    return $msg;
}

function getUsdtBalance($address) {
    $hex = base58check_to_hex($address);
    if (!$hex || strlen($hex) < 40) return 0;
    
    $addrHex = substr($hex, 2);
    $parameter = str_pad($addrHex, 64, '0', STR_PAD_LEFT);

    $postData = [
        'owner_address'     => 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb',
        'contract_address'  => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
        'function_selector' => 'balanceOf(address)',
        'parameter'         => $parameter,
        'visible'           => true
    ];

    $result = curlPost('https://api.trongrid.io/wallet/triggerconstantcontract', json_encode($postData));

    if (isset($result['constant_result'][0])) {
        $hexBalance = $result['constant_result'][0];
        return hexdec($hexBalance) / 1000000;
    }
    return 0;
}

function base58check_to_hex($address) {
    $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $base = strlen($alphabet);
    
    $num = gmp_init(0);
    for ($i = 0; $i < strlen($address); $i++) {
        $pos = strpos($alphabet, $address[$i]);
        if ($pos === false) return false;
        $num = gmp_add(gmp_mul($num, $base), $pos);
    }
    
    $hex = gmp_strval($num, 16);
    if (strlen($hex) % 2 !== 0) $hex = '0' . $hex;
    
    $hex = substr($hex, 0, -8);
    return $hex;
}

function curlPost($url, $postData) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'User-Agent: Mozilla/5.0'
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);          // 比原来短一点
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    $result = curl_exec($ch);
    curl_close($ch);
    return json_decode($result, true) ?: [];
}
?>