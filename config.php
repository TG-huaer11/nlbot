<?php
// ====================== 配置 ======================
define('BOT_TOKEN', '');           
define('BOT_NAME', 'huaer00bot');         
$DB = [
    'host'     => 'localhost',
    'dbname'   => 'ceshi',
    'user'     => '',     // 建议用这个用户
    'pass'     => '', // 你设置的数据库密码
];

$ADMIN_USERNAME = '';
$ADMIN_PASSWORD = '';     // ← 明文密码

// PDO 连接
try {
    $pdo = new PDO("mysql:host={$DB['host']};dbname={$DB['dbname']};charset=utf8mb4", 
                   $DB['user'], $DB['pass']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(Exception $e) {
    die("数据库连接失败: " . $e->getMessage());
}
// ====================== 菜单管理函数 ======================
// 获取底部菜单按钮
function getMenuButtons($pdo) {
    return $pdo->query("SELECT * FROM menu_buttons WHERE is_active=1 ORDER BY sort_order ASC")->fetchAll(PDO::FETCH_ASSOC);
}
?>
