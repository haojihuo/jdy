#!/usr/bin/php
<?php
/**
 * 数据工厂定时任务执行入口
 * cron：php runfactory.php {cid} {adminid} {taskid}
 * 从平台库 timingtask 读取 t_platform=cube 且启用的任务，HTTP GET 调用 t_task，结果写入 MySQL 操作记录
 */
error_reporting(E_ALL & ~E_NOTICE);
$cid = isset($argv[1]) ? $argv[1] : '';
$adminid = isset($argv[2]) ? $argv[2] : '';
$taskid = isset($argv[3]) ? $argv[3] : '';
if (!is_numeric($cid) || intval($cid) <= 0 || !is_numeric($adminid) || intval($adminid) < 0 || !is_numeric($taskid) || intval($taskid) <= 0) {
    fwrite(STDERR, json_encode([
        'ok' => false,
        'error' => 'invalid_params',
        'usage' => 'runfactory.php {cid} {adminid} {taskid}',
        'hint' => 'cid、taskid 须 > 0；adminid 须为数字（可为 0）',
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}

require __DIR__ . '/configs/cli_pdo.php';
require_once __DIR__ . '/configs/jdy2_guard.php'; // jdy2-audit: Z-057 load guard

$cid = intval($cid);
$adminid = intval($adminid);
$taskid = intval($taskid);

try {
    $pdo = crontab_pdo(0);
} catch (PDOException $e) {
    crontab_cli_feedback(false, 'pdo_exception', [
        'detail' => $e->getMessage(),
        'hint' => '检查 configs/db.php 平台库 crontab 连接',
    ]);
    exit(1);
}

$stmt = $pdo->prepare("SELECT * FROM timingtask WHERE t_cid = :cid AND t_adminid = :adminid AND t_taskid = :tid AND t_platform = 'cube' AND t_status = '启用' LIMIT 1");
$stmt->execute([
    ':cid' => $cid,
    ':adminid' => $adminid,
    ':tid' => $taskid,
]);
$row = $stmt->fetch();
if (empty($row) || !is_array($row)) {
    $payload = json_encode([
        'ok' => false,
        'error' => 'task_not_found',
        'cid' => $cid,
        'adminid' => $adminid,
        'taskid' => $taskid,
        'hint' => '平台库 timingtask 无匹配启用任务（t_platform=cube）。请确认已启用且 t_adminid 与 cron 参数一致',
    ], JSON_UNESCAPED_UNICODE);
    crontab_save_operaterecord($cid, $adminid, 'runfactory.php', $taskid, $payload);
    crontab_cli_feedback(false, 'task_not_found', [
        'cid' => $cid,
        'adminid' => $adminid,
        'taskid' => $taskid,
        'hint' => '平台库 timingtask 无匹配启用任务（t_platform=cube）。请确认已启用且 t_adminid 与 cron 参数一致',
    ]);
    exit(0);
}

$url = isset($row['t_task']) ? trim((string)$row['t_task']) : '';
if ($url === '' || !preg_match('#^https?://#i', $url) || !jdy2_factory_url_ok($url)) { // jdy2-audit: Z-057 url allowlist at run
    $payload = json_encode([
        'ok' => false,
        'error' => 'invalid_task_url',
        't_task' => $url,
        'hint' => 't_task 须为 http/https 完整接口地址',
    ], JSON_UNESCAPED_UNICODE);
    crontab_save_operaterecord($cid, $adminid, 'runfactory.php', $taskid, $payload);
    crontab_cli_feedback(false, 'invalid_task_url', [
        't_task' => $url,
        'hint' => 't_task 须为 http/https 完整接口地址',
    ]);
    exit(1);
}

$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_FOLLOWLOCATION => false, // jdy2-audit: Z-057 no redirect
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'X-Company-Id: ' . $cid,
    ],
]);
$response = curl_exec($ch);
$errno = curl_errno($ch);
$error = curl_error($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$httpOk = (!$errno && $httpCode >= 200 && $httpCode < 300);
$body = $response !== false ? (string)$response : '';
$record = json_encode([
    'ok' => $httpOk,
    'http_code' => $httpCode,
    'curl_errno' => $errno,
    'error' => $errno ? $error : ($httpOk ? '' : 'http_error'),
    'url' => $url,
    'body' => $body,
], JSON_UNESCAPED_UNICODE);
if ($record === false) {
    $record = json_encode(['ok' => false, 'error' => 'result_encode_failed', 'http_code' => $httpCode], JSON_UNESCAPED_UNICODE);
}

$saved = crontab_save_operaterecord($cid, $adminid, 'runfactory.php', $taskid, $record);
if (empty($saved['ok'])) {
    crontab_cli_feedback(false, isset($saved['error']) ? $saved['error'] : 'save_failed', [
        'detail' => isset($saved['detail']) ? $saved['detail'] : '',
        'http_code' => $httpCode,
        'hint' => '接口可能已调用，但 MySQL 落库失败。检查企业库 company_' . $cid . ' 是否可写',
    ]);
    exit(1);
}

if ($errno) {
    crontab_cli_feedback(false, 'curl_error', [
        'detail' => $error,
        'url' => $url,
        'saved' => true,
        'table' => isset($saved['table']) ? $saved['table'] : '',
        'hint' => '检查目标接口网络、证书与 URL',
    ]);
    exit(1);
}

if (!$httpOk) {
    crontab_cli_feedback(false, 'http_error', [
        'http_code' => $httpCode,
        'url' => $url,
        'body' => $body,
        'saved' => true,
        'table' => isset($saved['table']) ? $saved['table'] : '',
        'hint' => '目标接口返回非 2xx，请核对数据工厂 API 与 X-Company-Id',
    ]);
    exit(1);
}

crontab_cli_feedback(true, '', [
    'http_code' => $httpCode,
    'url' => $url,
    'body' => $body,
    'saved' => true,
    'table' => isset($saved['table']) ? $saved['table'] : '',
]);
exit(0);
