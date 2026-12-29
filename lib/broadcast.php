<?php
// 群发步进。进度页每次轮询发一小批，不依赖常驻进程。

function broadcast_api(string $method, array $data): array
{
    if (!defined('BOT_TOKEN') || BOT_TOKEN === '') {
        return ['ok' => false, 'description' => 'BOT_TOKEN 未配置'];
    }
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $data,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $json = json_decode((string) $raw, true);
    return is_array($json) ? $json : ['ok' => false, 'description' => 'Telegram 无响应'];
}

function broadcast_sync_counts(PDO $pdo, int $taskId): void
{
    $stmt = $pdo->prepare("SELECT
        SUM(status = 'success') AS okc,
        SUM(status = 'failed') AS bad
        FROM broadcast_logs WHERE task_id = ?");
    $stmt->execute([$taskId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $ok = (int) ($row['okc'] ?? 0);
    $bad = (int) ($row['bad'] ?? 0);
    $pdo->prepare('UPDATE broadcast_tasks SET sent = ?, failed = ? WHERE id = ?')
        ->execute([$ok + $bad, $bad, $taskId]);
}

function broadcast_step(PDO $pdo, int $taskId, int $batch = 12): void
{
    $lockName = 'nl_bcast_' . $taskId;
    $got = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lockName) . ', 0)')->fetchColumn();
    if ((string) $got !== '1') {
        return;
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM broadcast_tasks WHERE id = ?');
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task || !in_array($task['status'], ['pending', 'running'], true)) {
            return;
        }

        $users = json_decode((string) $task['selected_ids'], true);
        if (!is_array($users) || !$users) {
            $pdo->prepare("UPDATE broadcast_tasks SET status = 'failed' WHERE id = ?")->execute([$taskId]);
            return;
        }

        $doneStmt = $pdo->prepare('SELECT chat_id FROM broadcast_logs WHERE task_id = ?');
        $doneStmt->execute([$taskId]);
        $done = [];
        foreach ($doneStmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $done[(string) $id] = true;
        }

        $left = [];
        foreach ($users as $id) {
            $id = (string) $id;
            if ($id !== '' && !isset($done[$id])) {
                $left[] = $id;
            }
        }

        if (!$left) {
            broadcast_sync_counts($pdo, $taskId);
            $pdo->prepare("UPDATE broadcast_tasks SET status = 'finished' WHERE id = ?")->execute([$taskId]);
            return;
        }

        $pdo->prepare("UPDATE broadcast_tasks SET status = 'running' WHERE id = ?")->execute([$taskId]);
        $keyboard = $task['keyboard'] ? json_decode($task['keyboard'], true) : null;
        $sentNow = 0;

        foreach ($left as $chatId) {
            if ($sentNow >= $batch) {
                break;
            }
            $data = ['chat_id' => $chatId, 'parse_mode' => 'HTML'];
            if (is_array($keyboard) && $keyboard) {
                $data['reply_markup'] = json_encode(['inline_keyboard' => $keyboard], JSON_UNESCAPED_UNICODE);
            }
            if (!empty($task['photo_url'])) {
                $data['photo'] = $task['photo_url'];
                $data['caption'] = (string) $task['message'];
                $result = broadcast_api('sendPhoto', $data);
            } else {
                $data['text'] = (string) $task['message'];
                $result = broadcast_api('sendMessage', $data);
            }

            if ((int) ($result['parameters']['retry_after'] ?? 0) > 0) {
                break;
            }

            if (!empty($result['ok'])) {
                $status = 'success';
                $error = null;
            } else {
                $status = 'failed';
                $error = (string) ($result['description'] ?? 'unknown error');
                $error = function_exists('mb_substr') ? mb_substr($error, 0, 180) : substr($error, 0, 180);
            }
            $pdo->prepare('INSERT INTO broadcast_logs (task_id, chat_id, status, error) VALUES (?, ?, ?, ?)')
                ->execute([$taskId, $chatId, $status, $error]);
            $sentNow++;
            usleep(70000);
        }

        broadcast_sync_counts($pdo, $taskId);
        if ($sentNow >= count($left)) {
            $pdo->prepare("UPDATE broadcast_tasks SET status = 'finished' WHERE id = ?")->execute([$taskId]);
        }
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockName) . ')');
    }
}
