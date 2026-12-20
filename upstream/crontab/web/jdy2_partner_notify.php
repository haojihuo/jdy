<?php
/**
 * jdy2（合作伙伴 I 包）：内部单人站内信入口。逻辑和说明见 configs/jdy2_partner_notify.php。
 * 由 server/crontab-patches/partner-notify-apply-patches.php 复制进来，别手改。
 */
require_once dirname(__DIR__) . '/configs/cli_pdo.php';
require_once dirname(__DIR__) . '/configs/cli_inbox.php';
require_once dirname(__DIR__) . '/configs/jdy2_partner_notify.php';

$raw = (string)file_get_contents('php://input');
list($status, $body) = jdy2_partner_notify_handle($_SERVER, $raw, $_GET);
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($body, JSON_UNESCAPED_UNICODE);
