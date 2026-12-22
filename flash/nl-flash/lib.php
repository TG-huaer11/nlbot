<?php
declare(strict_types=1);

function flash_boot(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $https,
        ]);
        session_start();
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Content-Type: text/html; charset=utf-8');
}

function flash_cut(string $text, int $len): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $len);
    }
    return substr($text, 0, $len);
}

function flash_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function flash_csrf(): string
{
    return (string) ($_SESSION['csrf'] ?? '');
}

function flash_check_csrf(): void
{
    $sent = (string) ($_POST['csrf'] ?? '');
    $real = flash_csrf();
    if ($sent === '' || !hash_equals($real, $sent)) {
        flash_fail('页面已过期，请刷新后再提交');
    }
}

function flash_fail(string $message): void
{
    http_response_code(400);
    echo flash_page('无法继续', '<p class="bad">' . flash_h($message) . '</p><p><a href="javascript:history.back()">返回</a></p>');
    exit;
}

function flash_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $cfg = require __DIR__ . '/config.php';
    if (!is_array($cfg) || strpos((string) ($cfg['name'] ?? ''), '请改成') !== false) {
        echo flash_page('还没填写数据库', '<p>打开 <code>flash/config.php</code>，把数据库名、用户、密码改成宝塔里的 MySQL，保存后再刷新。</p>');
        exit;
    }
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['name']);
    $pdo = new PDO($dsn, (string) $cfg['user'], (string) $cfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    flash_install($pdo);
    return $pdo;
}

function flash_install(PDO $pdo): void
{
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
        'unit_price' => '2.5',
        'energy_per_pen' => '65000',
        'period' => '1h',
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
}

function flash_get(string $name, string $fallback = ''): string
{
    $stmt = flash_db()->prepare('SELECT value FROM flash_settings WHERE name = ?');
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? $fallback : (string) $value;
}

function flash_set(string $name, string $value): void
{
    $stmt = flash_db()->prepare('INSERT INTO flash_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->execute([$name, $value]);
}

function flash_period(string $value): string
{
    if ($value === '1d' || $value === '1day') {
        return '1day';
    }
    if ($value === '3d' || $value === '3day') {
        return '3day';
    }
    if ($value === '15m' || $value === '15minutes') {
        return '15minutes';
    }
    return '1h';
}

function flash_period_label(string $value): string
{
    $period = flash_period($value);
    if ($period === '15minutes') {
        return '15 分钟';
    }
    if ($period === '1day') {
        return '1 天';
    }
    if ($period === '3day') {
        return '3 天';
    }
    return '1 小时';
}

function flash_admin(): bool
{
    return !empty($_SESSION['flash_admin']) && $_SESSION['flash_admin'] === hash('sha256', flash_get('pin_hash'));
}

function flash_require_admin(): void
{
    if (!flash_admin()) {
        header('Location: admin.php');
        exit;
    }
}

function flash_weidu(string $method, string $path, ?array $form = null): array
{
    $key = flash_get('api_key');
    $secret = flash_get('api_secret');
    if ($key === '' || $secret === '') {
        throw new RuntimeException('还没填写微度 API Key / Secret');
    }
    $base = rtrim(flash_get('api_base', 'https://weidubot.cc'), '/');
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
    $ch = curl_init($base . $path);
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
        $msg = is_array($json) ? (string) ($json['msg'] ?? '') : substr((string) $raw, 0, 180);
        throw new RuntimeException($msg !== '' ? $msg : '微度返回失败');
    }
    return $json;
}

function flash_page(string $title, string $body): string
{
    return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . flash_h($title) . '</title><style>
        :root{color-scheme:dark;--bg:#101513;--card:#18211d;--fg:#e7f2eb;--muted:#8ea89a;--line:#2a3b34;--green:#3dde8b;--ink:#062116;--bad:#e36b73}
        *{box-sizing:border-box} body{margin:0;background:var(--bg);color:var(--fg);font:16px/1.5 "Segoe UI","PingFang SC",sans-serif}
        a{color:var(--green)} main{max-width:820px;margin:0 auto;padding:20px}
        nav{display:flex;gap:16px;margin-bottom:16px} .card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:18px;margin-bottom:14px}
        h1,h2{margin:0 0 8px;font-size:22px} label,p{color:var(--muted)} input,select,button{font:inherit}
        input,select{width:100%;height:44px;margin:6px 0 12px;border-radius:12px;border:1px solid var(--line);background:#101513;color:var(--fg);padding:0 12px}
        button,.btn{height:44px;border:0;border-radius:12px;background:var(--green);color:var(--ink);font-weight:700;padding:0 16px;cursor:pointer}
        .ghost{background:transparent;color:var(--fg);border:1px solid var(--line)}
        .bad{color:var(--bad)} .row{display:grid;gap:10px} @media(min-width:700px){.row.three{grid-template-columns:1fr 1fr 1fr}.row.two{grid-template-columns:1fr 1fr}}
        table{width:100%;border-collapse:collapse;font-size:14px} td{border-top:1px solid var(--line);padding:8px 4px;vertical-align:top}
        code{font-family:ui-monospace,monospace}
        </style></head><body><main><nav><a href="index.php">闪租</a><a href="admin.php">后台</a></nav>'
        . $body . '</main></body></html>';
}
