<?php
// 先加载配置（以便应用 Session 安全设置），再启动 Session
require '../config.php';
require '../lib/TOTP.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 如果已经完成初始化，禁止再次访问
if (SETUP_COMPLETED) {
    die('<h2 style="text-align:center;margin-top:50px;color:red;">系统已完成初始化，setup.php 已禁用。</h2><p style="text-align:center;"><a href="login.php">前往登录</a></p>');
}

$error = '';
$success = '';
$qr_url = '';
$secret = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $password2 = $_POST['password2'] ?? '';
    $bot_token = trim($_POST['bot_token'] ?? '');
    $enable_totp = isset($_POST['enable_totp']);

    if (strlen($username) < 3 || strlen($username) > 32) {
        $error = '用户名长度 3-32 位';
    } elseif (strlen($password) < 8) {
        $error = '密码至少 8 位';
    } elseif ($password !== $password2) {
        $error = '两次密码不一致';
    } elseif (empty($bot_token) || strlen($bot_token) < 30) {
        $error = '请填写有效的 Bot Token';
    } else {
        // 保存 Bot Token
        setSetting($pdo, 'bot_token', $bot_token);
        
        // 保存管理员
        setSetting($pdo, 'admin_username', $username);
        setSetting($pdo, 'admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
        
        if ($enable_totp) {
            $secret = TOTP::generateSecret();
            setSetting($pdo, 'totp_secret', $secret);
            setSetting($pdo, 'totp_enabled', '1');
            $qr_url = TOTP::getQRCodeUrl($username, $secret, 'NLBot');
            $success = '初始化成功！请用 Google Authenticator 扫描下方二维码，然后前往登录。';
        } else {
            setSetting($pdo, 'totp_enabled', '0');
            $success = '初始化成功（未启用谷歌验证）！请立即前往登录，并删除 setup.php。';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>系统初始化</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="bg-gradient-to-br from-indigo-500 to-purple-600 min-h-screen flex items-center justify-center p-4">
    <div class="bg-white p-8 rounded-2xl shadow-2xl w-full max-w-md">
        <h1 class="text-2xl font-bold text-center mb-6 text-gray-800">
            <i class="fas fa-shield-alt text-indigo-600"></i> 系统安全初始化
        </h1>
        
        <?php if ($error): ?>
            <div class="bg-red-100 text-red-700 p-3 rounded mb-4"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        
        <?php if ($success): ?>
            <div class="bg-green-100 text-green-700 p-3 rounded mb-4"><?= htmlspecialchars($success) ?></div>
            <?php if ($qr_url): ?>
                <div class="text-center my-4">
                    <p class="mb-2 text-sm text-gray-600">请扫描此二维码绑定谷歌验证器：</p>
                    <img src="<?= $qr_url ?>" alt="QR Code" class="mx-auto border rounded">
                    <p class="mt-2 text-xs text-gray-500">密钥：<?= htmlspecialchars($secret) ?>（请妥善保存）</p>
                </div>
            <?php endif; ?>
            <div class="text-center mt-4">
                <a href="login.php" class="bg-indigo-600 text-white px-6 py-2 rounded-lg inline-block">前往登录</a>
                <p class="mt-4 text-red-600 text-sm font-bold">⚠️ 请立即删除 setup.php 文件！</p>
            </div>
        <?php else: ?>
            <form method="post" class="space-y-4">
                <div>
                    <label class="block text-sm font-medium mb-1">管理员用户名</label>
                    <input type="text" name="username" required class="w-full px-4 py-2 border rounded-lg" placeholder="至少3位">
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">管理员密码</label>
                    <input type="password" name="password" required class="w-full px-4 py-2 border rounded-lg" placeholder="至少8位，建议复杂密码">
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">确认密码</label>
                    <input type="password" name="password2" required class="w-full px-4 py-2 border rounded-lg">
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">Telegram Bot Token</label>
                    <input type="text" name="bot_token" required class="w-full px-4 py-2 border rounded-lg" placeholder="从 @BotFather 获取">
                    <p class="text-xs text-gray-500 mt-1">Token 将加密存储在数据库，不会在前端显示</p>
                </div>
                <div class="flex items-center">
                    <input type="checkbox" name="enable_totp" id="totp" checked class="mr-2">
                    <label for="totp" class="text-sm">启用谷歌验证器（强烈推荐）</label>
                </div>
                <button type="submit" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white py-3 rounded-lg font-semibold">
                    完成初始化
                </button>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>
