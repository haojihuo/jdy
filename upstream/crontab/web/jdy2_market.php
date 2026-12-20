<?php
/**
 * jdy2-market: MG（应用市场）：消息推送任务的市场内部口入口。逻辑和说明见 configs/jdy2_market.php。
 * 由 server/crontab-patches/market-apply-patches.php 复制进来，别手改。只给本机 installer 直连（127.0.0.1:<crontab 端口>）。
 */
require_once dirname(__DIR__) . '/configs/jdy2_market.php';

$raw = (string)file_get_contents('php://input');
list($status, $body) = jdy2_market_handle($_SERVER, $raw, $_GET);
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($body, JSON_UNESCAPED_UNICODE);
