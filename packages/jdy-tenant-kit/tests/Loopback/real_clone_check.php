<?php

/**
 * 真实数据克隆回环（只读线上）：把线上某企业的全部系统克隆进临时库 jdy2_tmp_partner_g_real（MySQL + Mongo），
 * 两边用 TenantReader 导出逐对象比哈希。线上库只有 SELECT / SHOW CREATE TABLE；临时库结束即删。
 *
 *   php tests/Loopback/real_clone_check.php --company=1
 */

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use Jdy2\TenantKit\Clone\SandboxCloner;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\MongoDocumentStore;

$opts = getopt('', ['company:']);
$cid = (int) ($opts['company'] ?? 0);
if ($cid <= 0) {
    fwrite(STDERR, "--company=<id>\n");
    exit(2);
}
$socket = '/var/run/mysqld/mysqld.sock';
$SRC = 'jdy2_company_'.$cid;
$TMP = 'jdy2_tmp_partner_g_real';
$root = new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4', 'root', '');
$root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$manager = new MongoDB\Driver\Manager('mongodb://127.0.0.1:27017');
$drop = static function () use ($root, $manager, $TMP): void {
    $root->exec('DROP DATABASE IF EXISTS `'.$TMP.'`');
    $manager->executeCommand($TMP, new MongoDB\Driver\Command(['dropDatabase' => 1]));
};
$drop();
$code = 1;
try {
    $root->exec('CREATE DATABASE `'.$TMP.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    // 源连接：只读用途（本脚本对它只发 SELECT / SHOW CREATE TABLE）
    $src = new Db(new PDO('mysql:unix_socket='.$socket.';dbname='.$SRC.';charset=utf8mb4', 'root', ''), $SRC);
    $dst = new Db(new PDO('mysql:unix_socket='.$socket.';dbname='.$TMP.';charset=utf8mb4', 'root', ''), $TMP);
    $srcDocs = new MongoDocumentStore($manager, $SRC);
    $dstDocs = new MongoDocumentStore($manager, $TMP);
    $apps = array_map('intval', array_column($src->select('SELECT id FROM system_apps ORDER BY id'), 'id'));
    $t0 = microtime(true);
    $stats = (new SandboxCloner($src, $dst, $srcDocs, $dstDocs, 900000))->clone($apps);
    $t1 = microtime(true);
    $a = (new TenantReader($src, $srcDocs))->read($apps);
    $b = (new TenantReader($dst, $dstDocs))->read($apps);
    $mm = (new SnapshotVerifier())->mismatches($a, $b, [], true);
    $types = [];
    foreach ($a->objects as $o) {
        $types[$o['type']] = ($types[$o['type']] ?? 0) + 1;
    }
    printf("企业 %d：系统 %d 个，对象 %d 个 %s\n克隆 %.1fs，行 %d，文档 %d\n", $cid, count($apps), count($a->objects), json_encode($types), $t1 - $t0, array_sum($stats['tables']), array_sum($stats['documents']));
    printf("逐对象哈希不一致：%d 个；整包哈希 %s\n", count($mm), $a->contentHash() === $b->contentHash() ? '相同' : '不同');
    foreach (array_slice($mm, 0, 10) as $m) {
        echo '  '.$m['key']."\n";
    }
    $code = $mm === [] ? 0 : 1;
} catch (Throwable $e) {
    echo get_class($e).': '.$e->getMessage()."\n";
} finally {
    $drop();
    echo "临时库 {$TMP} 已删除\n";
}
exit($code);
