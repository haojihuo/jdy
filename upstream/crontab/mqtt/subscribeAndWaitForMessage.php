<?php

require('config.php');

if ($argc < 2) {
    printUsage('subscribeAndWaitForMessage.php', '<adminid>');
    echo "示例: php subscribeAndWaitForMessage.php 1001\n";
    exit(1);
}

$adminid = $argv[1];

if (!isValidAdminId($adminid)) {
    echo "错误: adminid 无效，仅支持字母、数字、下划线和连字符\n";
    exit(1);
}

$topic = getAdminTopic($adminid);
$mqtt = createMqttClient($adminid, 'waiter');

if ($mqtt === false) {
    echo "错误: 连接 MQTT 服务器失败\n";
    exit(1);
}

echo $mqtt->subscribeAndWaitForMessage($topic, 0);

$mqtt->close();
