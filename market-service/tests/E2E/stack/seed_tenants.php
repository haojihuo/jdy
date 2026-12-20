<?php

/**
 * MD 端到端：租户临时库 + 企业登记 + 源系统（照 installer tests/RealEnv/real_publish_rollback.php）。
 *   php seed_tenants.php <installer 目录> <kit 目录> <租户库前缀 jdy2_tmp_mkt_md_e2e_t_> <中心 company 临时库>
 * 线上只读：jdy2_company_1 的 SHOW CREATE TABLE 与 migrations 表（迁移记录照抄，避免 company-service 每请求 ensureSchema 再跑一遍）。
 * 企业：1 = 平台（自营商品的源系统）、22 = 买家 A（部门 501 / 502、成员 7 / 8）、23 = 买家 B、301 = 伙伴企业（伙伴作品的源系统）。
 * 源系统用 kit 的 Fixture（「安全管理」：分组、流程表单两版定义 + 审批 + 打印、普通表单、看板）经 EmulatedWriter 直写——这是「企业里已有的系统」，
 * 不是被测链路；被测的安装一律走 installer 的 HttpProductionWriter → 真实 company / forms / workflow / print。
 */

declare(strict_types=1);

[$_, $installerDir, $kitDir, $prefix, $central] = $argv + [null, null, null, null, null];
if (! is_string($prefix) || ! preg_match('/^jdy2_tmp_mkt_m[de]_e2e/', $prefix) || ! is_string($central) || ! preg_match('/^jdy2_tmp_mkt_m[de]_e2e/', $central)) {
    fwrite(STDERR, "库名前缀必须是 jdy2_tmp_mkt_md_e2e / jdy2_tmp_mkt_me_e2e\n");
    exit(2);
}
require $installerDir.'/vendor/autoload.php';
require_once $kitDir.'/tests/Support/EmulatedWriter.php';
require_once $kitDir.'/tests/Support/Fixture.php';

use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\MongoDocumentStore;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;

$socket = '/var/run/mysqld/mysqld.sock';
$root = new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4', 'root', '');
$root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$manager = new MongoDB\Driver\Manager('mongodb://127.0.0.1:27017');
$names = new TableNames(formsPerApp: false, printPerApp: true);

$tables = [];
foreach ($root->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = 'jdy2_company_1' AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    if (str_starts_with($t, 'df_rt_') || (preg_match('/^system_(\d+)_/', $t, $m) && $m[1] !== '1')) {
        continue; // 运行时表、其他系统的数据表不要；system_1_* 留作按系统分表的模板（EmulatedWriter templateApp: 1，同 W1）
    }
    $tables[] = $t;
}
$ddl = [];
foreach ($tables as $t) {
    $ddl[$t] = (string) preg_replace('/\sAUTO_INCREMENT=\d+/', '', (string) $root->query('SHOW CREATE TABLE `jdy2_company_1`.`'.$t.'`')->fetch(PDO::FETCH_ASSOC)['Create Table']);
}
$out = [];
foreach ([1 => '平台运营（E2E）', 22 => '买家A（E2E）', 23 => '买家B（E2E）', 301 => '伙伴企业（E2E）'] as $cid => $name) {
    $db = $prefix.$cid;
    $root->exec('DROP DATABASE IF EXISTS `'.$db.'`');
    $manager->executeCommand($db, new MongoDB\Driver\Command(['dropDatabase' => 1]));
    $root->exec('CREATE DATABASE `'.$db.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $p = new PDO('mysql:unix_socket='.$socket.';dbname='.$db.';charset=utf8mb4', 'root', '');
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($ddl as $sql) {
        $p->exec($sql);
    }
    $p->exec('SET FOREIGN_KEY_CHECKS = 1');
    $root->exec('INSERT INTO `'.$db.'`.migrations SELECT * FROM `jdy2_company_1`.migrations');
    $root->exec('INSERT INTO `'.$central."`.companies (id, name, code, status, provision_status, mysql_database, mongodb_database, creator_user_id, created_at, updated_at) VALUES ("
        .$cid.", '".$name."', 'e2e-".$cid."', 'active', 'ready', '".$db."', '".$db."', ".(1000 + $cid).', NOW(), NOW())');
    $t = new Db($p, $db);
    $t->exec("INSERT INTO org_dept (id, company_id, parent_id, name, sort_order, status, path, depth) VALUES (501, {$cid}, NULL, '安环部', 0, 1, '/501/', 0), (502, {$cid}, NULL, '生产部', 0, 1, '/502/', 0)");
    $t->exec("INSERT INTO iam_user (id, company_id, user_id, employee_no, display_name, email, permission_level, primary_dept_id) VALUES (7, {$cid}, ".(100 * $cid + 7).", 'E7', '王五', NULL, 'super_admin', 501), (8, {$cid}, ".(100 * $cid + 8).", 'E8', '赵六', NULL, 'employee', 502)");
    $t->exec("INSERT INTO org_user_dept (company_id, iam_user_id, dept_id, is_primary) VALUES ({$cid}, 7, 501, 1), ({$cid}, 8, 502, 1)");
    if ($cid === 1 || $cid === 301) {
        $w = new EmulatedWriter($t, new MongoDocumentStore($manager, $db), $cid, $names, templateApp: 1);
        $ids = Fixture::seed($w, $t);
        // 看板组件补 style（MarketLinter 要求，MI 测试底座同样处理）
        $dash = $w->createPageDefinition($ids['app'], $ids['board'], 'dashboard', ['pageId' => 'dashboard_'.$ids['board'], 'widgets' => [['id' => 'w1', 'type' => 'stat', 'style' => ['w' => 4],
            'dataSource' => ['sourceType' => 'form', 'sourceId' => $ids['hazard'], 'systemId' => $ids['app'], 'columnId' => $ids['hazard']], 'dataBinding' => ['value' => ['fieldId' => 'fld_5']]]]]);
        $w->publishPage($ids['app'], $ids['board'], $dash, null);
        $out[$cid] = $ids;
    }
}
echo json_encode(['tables' => count($tables), 'systems' => $out], JSON_UNESCAPED_UNICODE)."\n";
file_put_contents(dirname($installerDir, 2).'/run/seed.json', json_encode(['systems' => $out], JSON_UNESCAPED_UNICODE));
