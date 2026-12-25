<?php
/**
 * jdy2（XQ 2026-12-23）：健康检查 /up。能连上平台库回 200，连不上回 503。
 * 这个地址公网也能打到（网关把 /crontab/ 转过来），所以只回 ok / fail，不写原因；原因看本机的服务日志。
 * 由 web/index.php 第一行引入，不进框架。
 */
$jdy2UpOk = false;
ini_set('mysqlnd.net_read_timeout', '3'); // 数据库连上了却不答话时，最多等 3 秒
try {
    $jdy2UpDb = include __DIR__ . '/db.php';
    $jdy2UpDb = $jdy2UpDb['db'];
    $jdy2UpPdo = new PDO(
        'mysql:host=' . $jdy2UpDb['host'] . ';port=' . intval($jdy2UpDb['port']) . ';dbname=' . $jdy2UpDb['dbname'],
        $jdy2UpDb['username'],
        $jdy2UpDb['password'],
        [PDO::ATTR_TIMEOUT => 2, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $jdy2UpOk = (string) $jdy2UpPdo->query('SELECT 1')->fetchColumn() === '1';
} catch (Throwable $e) {
    // 只记错误类型和代码，报错原文里可能带库名、账号
    error_log('jdy2 /up: 数据库连不上 ' . get_class($e) . ' ' . $e->getCode());
}
http_response_code($jdy2UpOk ? 200 : 503);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo $jdy2UpOk ? 'ok' : 'fail';
