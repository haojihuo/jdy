<?php
/**
 * CLI 脚本共用 PDO 连接（PHP 8.2 + MySQL 8.4.8）
 * mysql_* 扩展已从 PHP 7 起移除，调度脚本必须走 PDO。
 */

// Cron 使用 PHP CLI，未经过 H2O 的 PRC 时区初始化；显式统一为北京时间。
date_default_timezone_set('Asia/Shanghai');

function crontab_php_bin()
{
    $bin = getenv('CRONTAB_PHP_BIN');
    if ($bin !== false && $bin !== '') {
        return $bin;
    }
    return '/usr/bin/php';
}

/**
 * @param int|string $cid 0=平台库 crontab，其它=company_{cid}
 * @return PDO
 */
function crontab_pdo($cid = 0)
{
    $db = include(__DIR__ . '/db.php');
    $cid = intval($cid);
    if ($cid !== 0) {
        $cfg = $db['company'];
        $dbname = 'jdy2_company_' . $cid;
    } else {
        $cfg = $db['db'];
        $dbname = $cfg['dbname'];
    }
    $dsn = 'mysql:host=' . $cfg['host']
        . ';port=' . intval($cfg['port'])
        . ';dbname=' . $dbname
        . ';charset=utf8mb4';
    return new PDO($dsn, $cfg['username'], $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
    ]);
}

/**
 * CLI JSON 反馈（成功 stdout，失败 stderr）
 * @param bool $ok
 * @param string $error
 * @param array $extra
 */
function crontab_cli_feedback($ok, $error = '', array $extra = [])
{
    $out = array_merge(['ok' => (bool)$ok], $extra);
    if ($error !== '') {
        $out['error'] = $error;
    }
    $json = json_encode($out, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        $json = '{"ok":false,"error":"json_encode_failed"}';
    }
    if ($ok) {
        echo $json . PHP_EOL;
    } else {
        fwrite(STDERR, $json . PHP_EOL);
    }
}

/**
 * 将 crontab 执行结果写入 MySQL 表 crontaboperaterecord_{admin_id}
 * cid=0 写平台库 crontab；cid≠0 写 company_{cid}
 * @return array{ok:bool,error:string,table?:string}
 */
function crontab_save_operaterecord($cid, $adminId, $operate, $taskid, $result = '')
{
    if (!is_numeric($cid) || trim((string)$operate) === '' || !is_numeric($taskid)) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }
    if ($adminId === null || $adminId === '' || !is_numeric($adminId)) {
        $adminId = '0';
    }
    $adminId = (string)intval($adminId);
    $table = 'crontaboperaterecord_' . $adminId;
    $resultStr = is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE);
    if ($resultStr === false) {
        $resultStr = '';
    }
    $userIp = '';
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $userIp = (string)$_SERVER['HTTP_X_FORWARDED_FOR'];
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
        $userIp = (string)$_SERVER['REMOTE_ADDR'];
    }
    try {
        $pdo = crontab_pdo($cid);
        $pdo->exec('CREATE TABLE IF NOT EXISTS `' . $table . '` (
            `o_id` int NOT NULL AUTO_INCREMENT COMMENT \'记录自增ID\',
            `admin_account` varchar(100) DEFAULT NULL COMMENT \'管理员帐号\',
            `operate` text COMMENT \'操作\',
            `gettext` longtext COMMENT \'GET数据\',
            `posttext` longtext COMMENT \'POST数据\',
            `result` longtext COMMENT \'返回数据\',
            `ip` varchar(100) DEFAULT NULL COMMENT \'IP地址\',
            `timer` datetime DEFAULT NULL COMMENT \'记录日期\',
            PRIMARY KEY (`o_id`),
            KEY `timer` (`timer`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $stmt = $pdo->prepare('INSERT INTO `' . $table . '` SET admin_account = :acc, operate = :op, ip = :ip, timer = :timer, result = :result');
        $stmt->execute([
            ':acc' => 'crontab',
            ':op' => trim((string)$operate) . ' ' . $taskid,
            ':ip' => $userIp,
            ':timer' => date('Y-m-d H:i:s'),
            ':result' => $resultStr,
        ]);
        return ['ok' => true, 'error' => '', 'table' => $table];
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => 'pdo_exception', 'detail' => $e->getMessage(), 'table' => $table];
    }
}
