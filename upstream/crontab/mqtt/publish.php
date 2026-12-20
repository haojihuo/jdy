<?php
require('config.php');
require dirname(__DIR__) . '/configs/cli_pdo.php';
require dirname(__DIR__) . '/configs/cli_inbox.php';

if ($argc < 4) {
    printUsage('publish.php', '<taskmessage_id> <cid> <adminid> [message] [skip_db]');
    echo crontab_php_bin() . ' ' . dirname(__DIR__) . '/mqtt/publish.php 1 2 3 "您有一条新的订单消息"';
    echo PHP_EOL;
    exit(1);
}

$taskmessage_id = $argv[1];
$cid = $argv[2];
$adminid = $argv[3];
$message = isset($argv[4]) ? $argv[4] : 'test';
$skipDb = isset($argv[5]) && $argv[5] === 'skip_db';

if (!isValidAdminId($adminid)) {
    echo "错误: adminid 无效，仅支持字母、数字、下划线和连字符\n";
    exit(1);
}

$topic = getAdminTopic($adminid);
$mqtt = createMqttClient($adminid, 'publisher');
if ($mqtt === false) {
    echo "错误: 连接 MQTT 服务器失败\n";
    exit(1);
}
$mqtt->publish($topic, $message, 0, false);
$mqtt->close();

if (!$skipDb) {
    try {
        $pdo = crontab_pdo($cid);
        $decoded = json_decode($message, true);
        $meta = [
            'taskmessage_id' => $taskmessage_id,
            'adminid' => $adminid,
            'title' => '',
            'content' => $message,
            'type' => 'system',
            'source' => intval($cid) > 0 ? '企业推送' : '平台推送',
            'origin' => intval($cid) > 0 ? 'company' : 'platform',
            'level' => 'normal',
            'imageUrl' => '',
            'actionUrl' => '',
            'needConfirm' => false,
            'cid' => intval($cid),
        ];
        if (is_array($decoded)) {
            foreach (['title', 'content', 'type', 'source', 'origin', 'level', 'imageUrl', 'actionUrl'] as $k) {
                if (isset($decoded[$k])) {
                    $meta[$k] = $decoded[$k];
                }
            }
            if (isset($decoded['needConfirm'])) {
                $meta['needConfirm'] = (bool)$decoded['needConfirm'];
            }
            if (isset($decoded['taskMessageId'])) {
                $meta['taskmessage_id'] = $decoded['taskMessageId'];
            }
        }
        crontab_inbox_insert($pdo, $meta);
    } catch (PDOException $e) {
        echo $e->getMessage() . PHP_EOL;
    }
}
echo "推送成功\n";
echo "adminid: {$adminid}\n";
echo "topic: {$topic}\n";
echo "message: {$message}\n";
