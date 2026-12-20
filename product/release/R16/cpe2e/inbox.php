<?php
// 收件箱接口的真代码，写库换成写文件
$root = '/srv/jdy-work/CP';
require_once $root.'/new/server/crontab-patches/partner-notify-files/configs/jdy2_partner_notify.php';
$GLOBALS['jdy2_partner_notify_config_override'] = ['token' => '', 'internal_token' => 'test-service-token', 'runtime_dir' => $root.'/e2e/inbox-rt'];
$GLOBALS['jdy2_partner_notify_inserter'] = function ($m) use ($root) { file_put_contents($root.'/e2e/inbox.jsonl', json_encode($m, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND); return random_int(1, 1 << 30); };
$GLOBALS['jdy2_partner_notify_publisher'] = fn () => true;
[$st, $b] = jdy2_partner_notify_handle($_SERVER, file_get_contents('php://input'), $_GET);
http_response_code($st); header('Content-Type: application/json'); echo json_encode($b, JSON_UNESCAPED_UNICODE);
