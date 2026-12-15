<?php
// ====================== 安全配置加载 ======================
// 仅保留数据库连接信息，所有敏感数据从数据库读取

$DB = [
    'host'     => 'localhost',
    'dbname'   => 'ceshi',          // ← 修改为你的数据库名
    'user'     => 'your_db_user',   // ← 修改为数据库用户
    'pass'     => 'your_db_pass',   // ← 修改为数据库密码
];

define('BOT_NAME', 'huaer00bot');

// 安全 Session 设置（仅在会话未启动时生效）
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_samesite', 'Strict');
    ini_set('session.use_strict_mode', 1);
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
        ini_set('session.cookie_secure', 1);
    }
}

// 安全响应头
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

// PDO 连接
try {
    $pdo = new PDO(
        "mysql:host={$DB['host']};dbname={$DB['dbname']};charset=utf8mb4",
        $DB['user'],
        $DB['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (Exception $e) {
    die("数据库连接失败，请检查 config.php 中的数据库配置");
}

// 确保 settings 表存在
$pdo->exec("CREATE TABLE IF NOT EXISTS settings (
    name VARCHAR(100) PRIMARY KEY,
    value TEXT NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// 从数据库加载敏感配置
function getSetting($pdo, $name, $default = '') {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = ? LIMIT 1");
    $stmt->execute([$name]);
    $row = $stmt->fetch();
    return $row ? $row['value'] : $default;
}

function setSetting($pdo, $name, $value) {
    $stmt = $pdo->prepare("INSERT INTO settings (name, value) VALUES (?, ?) 
                           ON DUPLICATE KEY UPDATE value = VALUES(value)");
    $stmt->execute([$name, $value]);
}

// 加载 Bot Token（绝不在前端展示）
$bot_token = getSetting($pdo, 'bot_token', '');
define('BOT_TOKEN', $bot_token);

// 加载管理员配置
$ADMIN_USERNAME = getSetting($pdo, 'admin_username', '');
$ADMIN_PASSWORD_HASH = getSetting($pdo, 'admin_password_hash', '');
$TOTP_SECRET = getSetting($pdo, 'totp_secret', '');
$TOTP_ENABLED = getSetting($pdo, 'totp_enabled', '0') === '1';

// 检查是否已完成初始化
define('SETUP_COMPLETED', !empty($ADMIN_USERNAME) && !empty($ADMIN_PASSWORD_HASH) && !empty($bot_token));

// ====================== 菜单管理函数 ======================
function getMenuButtons($pdo) {
    try {
        return $pdo->query("SELECT * FROM menu_buttons WHERE is_active=1 ORDER BY sort_order ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// 登录失败计数（简单文件锁限速）
function checkLoginRateLimit() {
    $file = sys_get_temp_dir() . '/nlbot_login_attempts.json';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $data = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    $now = time();
    if (isset($data[$ip])) {
        $data[$ip] = array_filter($data[$ip], fn($t) => $now - $t < 900); // 15分钟窗口
        if (count($data[$ip]) >= 5) {
            return false; // 锁定
        }
    }
    return true;
}

function recordLoginAttempt() {
    $file = sys_get_temp_dir() . '/nlbot_login_attempts.json';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $data = file_exists($file) ? json_decode(file_get_contents($file), true) : [];
    $data[$ip][] = time();
    file_put_contents($file, json_encode($data), LOCK_EX);
}
?>
