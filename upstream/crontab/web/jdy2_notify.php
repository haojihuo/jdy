<?php
/**
 * jdy2（G7 2026-12-19）：平台统一「发通知」内部入口。逻辑和说明见 configs/jdy2_notify.php。
 */
require_once dirname(__DIR__) . '/configs/cli_pdo.php';
require_once dirname(__DIR__) . '/configs/cli_inbox.php';
require_once dirname(__DIR__) . '/configs/jdy2_notify.php';

$raw = (string)file_get_contents('php://input');
list($status, $body) = jdy2_notify_handle($_SERVER, $raw, $_GET);
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($body, JSON_UNESCAPED_UNICODE);
