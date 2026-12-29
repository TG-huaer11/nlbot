<?php
// 可选。进度页自己会发送。这个脚本只在你用计划任务拉起时帮忙续发。
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from command line.\n");
}

require __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/broadcast.php';

echo "[" . date('Y-m-d H:i:s') . "] Broadcast Worker started\n";

while (true) {
    try {
        $stmt = $pdo->query("SELECT id FROM broadcast_tasks WHERE status IN ('pending','running') ORDER BY id ASC LIMIT 1");
        $taskId = $stmt->fetchColumn();
        if (!$taskId) {
            sleep(5);
            continue;
        }
        echo "[" . date('Y-m-d H:i:s') . "] Step task #{$taskId}\n";
        broadcast_step($pdo, (int) $taskId, 20);
        usleep(200000);
    } catch (Exception $e) {
        echo "[" . date('Y-m-d H:i:s') . "] Error: " . $e->getMessage() . "\n";
        sleep(10);
    }
}