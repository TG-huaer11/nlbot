<?php
require '../config.php';

$url = "https://huaer.shop/nl/bot/hook.php";

$result = file_get_contents("https://api.telegram.org/bot" . BOT_TOKEN . "/setWebhook?url=" . urlencode($url));

echo "<h1>Webhook 设置结果</h1>";
echo "<pre>" . htmlspecialchars($result) . "</pre>";
echo '<br><a href="/nl/admin/members.php">前往成员管理</a>';