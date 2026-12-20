#!/usr/bin/php
<?php
/**
 * Crontab 执行结果落库（仅 MySQL）
 * 用法：… 2>&1 | php addcrontabrecord.php {operate} {cid} {adminid} {taskid}
 * 从 stdin 读取上游命令输出，写入 company_{cid} 或平台库 crontaboperaterecord_{adminid}
 */
error_reporting(E_ALL & ~E_NOTICE);

require __DIR__ . '/configs/cli_pdo.php';

$operate = isset($argv[1]) ? trim((string)$argv[1]) : '';
$cid = isset($argv[2]) ? $argv[2] : '';
$adminId = isset($argv[3]) ? $argv[3] : '0';
$taskid = isset($argv[4]) ? $argv[4] : '';

if ($operate === '' || !is_numeric($cid) || !is_numeric($taskid)) {
    crontab_cli_feedback(false, 'invalid_params', [
        'usage' => 'addcrontabrecord.php {operate} {cid} {adminid} {taskid}',
        'hint' => 'operate 为上游脚本路径；cid=0 写平台库；adminid 决定表 crontaboperaterecord_{adminid}',
    ]);
    exit(1);
}

$raw = file_get_contents('php://stdin');
$raw = $raw !== false ? $raw : '';
$result = ($raw !== '' && json_encode($raw) !== false) ? json_encode($raw, JSON_UNESCAPED_UNICODE) : '';

$saved = crontab_save_operaterecord($cid, $adminId, $operate, $taskid, $result);
if (empty($saved['ok'])) {
    crontab_cli_feedback(false, isset($saved['error']) ? $saved['error'] : 'save_failed', [
        'detail' => isset($saved['detail']) ? $saved['detail'] : '',
        'table' => isset($saved['table']) ? $saved['table'] : '',
        'cid' => $cid,
        'taskid' => $taskid,
        'hint' => '检查 configs/db.php、企业库 company_{cid} 是否可写，以及 adminid 是否为数字',
    ]);
    exit(1);
}

exit(0);
