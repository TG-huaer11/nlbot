<?php
// 先加载配置（以便应用 Session 安全设置），再启动 Session
require '../config.php';
require '../lib/TOTP.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 如果未初始化，跳转到 setup
if (!SETUP_COMPLETED) {
    header("Location: setup.php");
    exit;
}

// 已登录则跳转
if (isset($_SESSION['admin']) && $_SESSION['admin'] === true) {
    header("Location: dashboard.php");
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 速率限制
    if (!checkLoginRateLimit()) {
        $error = "登录尝试过多，请 15 分钟后再试";
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $otp = trim($_POST['otp'] ?? '');

        if ($username === $ADMIN_USERNAME && password_verify($password, $ADMIN_PASSWORD_HASH)) {
            // 密码正确，检查 TOTP
            if ($TOTP_ENABLED) {
                if (empty($otp) || !TOTP::verifyCode($TOTP_SECRET, $otp)) {
                    $error = "谷歌验证码错误";
                    recordLoginAttempt();
                } else {
                    // 全部通过
                    session_regenerate_id(true);
                    $_SESSION['admin'] = true;
                    $_SESSION['login_time'] = time();
                    header("Location: dashboard.php");
                    exit;
                }
            } else {
                // 未启用 TOTP
                session_regenerate_id(true);
                $_SESSION['admin'] = true;
                $_SESSION['login_time'] = time();
                header("Location: dashboard.php");
                exit;
            }
        } else {
            $error = "账号或密码错误";
            recordLoginAttempt();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>管理后台登录</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        body { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
    </style>
</head>
<body class="min-h-screen flex items-center justify-center p-4">
    <div class="bg-white p-8 md:p-10 rounded-2xl shadow-2xl w-full max-w-md">
        <div class="text-center mb-8">
            <i class="fas fa-robot text-6xl text-indigo-600 mb-4"></i>
            <h1 class="text-3xl font-bold text-gray-800">管理后台</h1>
            <p class="text-gray-500 mt-2">Telegram Bot 控制中心</p>
        </div>

        <?php if ($error): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6 text-center">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="post" class="space-y-5" autocomplete="off">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">用户名</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                        <i class="fas fa-user text-gray-400"></i>
                    </div>
                    <input type="text" name="username" required
                           class="w-full pl-10 pr-4 py-3 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500"
                           placeholder="管理员用户名">
                </div>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">密码</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                        <i class="fas fa-lock text-gray-400"></i>
                    </div>
                    <input type="password" name="password" required
                           class="w-full pl-10 pr-4 py-3 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500"
                           placeholder="密码">
                </div>
            </div>

            <?php if ($TOTP_ENABLED): ?>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">谷歌验证码</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                        <i class="fas fa-key text-gray-400"></i>
                    </div>
                    <input type="text" name="otp" required maxlength="6" pattern="[0-9]{6}"
                           class="w-full pl-10 pr-4 py-3 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-indigo-500"
                           placeholder="6位验证码" autocomplete="off">
                </div>
            </div>
            <?php endif; ?>

            <button type="submit" 
                    class="w-full bg-indigo-600 hover:bg-indigo-700 text-white font-semibold py-4 rounded-xl transition duration-200 flex items-center justify-center gap-2">
                <i class="fas fa-sign-in-alt"></i>
                安全登录
            </button>
        </form>

        <p class="text-center text-xs text-gray-400 mt-6">
            已启用二次验证与登录限速保护
        </p>
    </div>
</body>
</html>
