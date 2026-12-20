<?php

require('config.php');

if ($argc < 2) {
    printUsage('subscribe.php', '<adminid>');
    echo "/usr/local/php8.2/bin/php /alidata/www/crontab/mqtt/subscribe.php 1001";
    exit(1);
}

$adminid = $argv[1];

if (!isValidAdminId($adminid)) {
    echo "错误: adminid 无效，仅支持字母、数字、下划线和连字符\n";
    exit(1);
}

$topic = getAdminTopic($adminid);
$mqtt = createMqttClient($adminid, 'subscriber');

if ($mqtt === false) {
    echo "错误: 连接 MQTT 服务器失败\n";
    exit(1);
}

$mqtt->debug = true;

$topics = array(
    $topic => array(
        'qos' => 0,
        'function' => 'procMsg'
    )
);
$mqtt->subscribe($topics, 0);

echo "已订阅 adminid={$adminid} 的推送通道\n";
echo "topic: {$topic}\n";
echo "等待消息中...\n\n";

while ($mqtt->proc()) {
}

$mqtt->close();

function procMsg($topic, $msg)
{
    echo 'Msg Recieved: ' . date('r') . "\n";
    echo "Topic: {$topic}\n\n";
    echo "\t$msg\n\n";
}
