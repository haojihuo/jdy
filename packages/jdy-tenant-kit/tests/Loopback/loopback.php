<?php

/**
 * 回环测试（G 包验收项）：在开发服务器上用**临时库**跑「造企业 → 克隆 → 导出比哈希 → 发布 → 回滚 → 比快照」全链路。
 *
 *   php tests/Loopback/loopback.php [--structure-from=jdy2_company_1] [--keep]
 *
 * 安全约束（契约 §10-2）：
 *  - 线上库只做「SHOW CREATE TABLE」读结构（--structure-from 指定的那家），绝不写；
 *  - 写的只有 jdy2_tmp_partner_g_prod / jdy2_tmp_partner_g_sbx 两个临时 MySQL 库和同名临时 Mongo 库，结束时 DROP；
 *  - 「生产写口」用 EmulatedWriter 在临时库上模拟各服务接口语义（真实环境由 installer 的 HttpProductionWriter 调服务）。
 * 退出码 0 = 全部通过。
 */

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use Jdy2\TenantKit\Clone\SandboxCloner;
use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Lint\Linter;
use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\MongoDocumentStore;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;

$opts = getopt('', ['structure-from::', 'keep', 'socket::', 'mongo::']);
$from = (string) ($opts['structure-from'] ?? 'jdy2_company_1');
$socket = (string) ($opts['socket'] ?? '/var/run/mysqld/mysqld.sock');
$mongoUri = (string) ($opts['mongo'] ?? 'mongodb://127.0.0.1:27017');
$PROD = 'jdy2_tmp_partner_g_prod';
$SBX = 'jdy2_tmp_partner_g_sbx';
$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? '  [OK]   ' : '  [FAIL] ').$msg."\n";
    if (! $cond) {
        $fail++;
    }
};

if (! preg_match('/^jdy2_company_\d+$/', $from)) {
    fwrite(STDERR, "--structure-from 只能是 jdy2_company_<id>\n");
    exit(2);
}

$root = new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4', 'root', '');
$root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$manager = new MongoDB\Driver\Manager($mongoUri);

$cleanup = static function () use ($root, $manager, $PROD, $SBX): void {
    foreach ([$PROD, $SBX] as $d) {
        $root->exec('DROP DATABASE IF EXISTS `'.$d.'`');
        $manager->executeCommand($d, new MongoDB\Driver\Command(['dropDatabase' => 1]));
    }
};
$cleanup();

try {
    echo "== 1. 按线上结构建两个临时租户库（只读 {$from} 的 SHOW CREATE TABLE）\n";
    $src = new Db($root);
    $tables = ['system_apps', 'system_columns', 'form_designer_definitions', 'form_instances_index', 'form_publish', 'form_publish_scope', 'form_publish_scope_member', 'sys_app_access_member', 'dashboard_definitions', 'aggregate_definitions', 'iam_user', 'org_dept', 'org_user_dept', 'company_menu_enable'];
    $ddl = [];
    foreach (array_merge($tables, ['system_1_approval_flows', 'system_1_print_templates']) as $t) {
        $row = $root->query('SHOW CREATE TABLE `'.$from.'`.`'.$t.'`')->fetch(PDO::FETCH_ASSOC);
        $ddl[$t] = (string) preg_replace('/\sAUTO_INCREMENT=\d+/', '', (string) $row['Create Table']);
    }
    foreach ([$PROD, $SBX] as $d) {
        $root->exec('CREATE DATABASE `'.$d.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $prodPdo = new PDO('mysql:unix_socket='.$socket.';dbname='.$PROD.';charset=utf8mb4', 'root', '');
    $sbxPdo = new PDO('mysql:unix_socket='.$socket.';dbname='.$SBX.';charset=utf8mb4', 'root', '');
    $prod = new Db($prodPdo, $PROD);
    $sbx = new Db($sbxPdo, $SBX);
    foreach ($ddl as $t => $sql) {
        $prod->exec($sql);
        if (in_array($t, $tables, true)) {
            $sbx->exec($sql); // 沙箱开通时 company-service 已建好的基础表；分表由克隆器按生产结构补
        }
    }
    $ok(true, count($ddl).' 张表的结构取自线上 '.$from);

    $prodDocs = new MongoDocumentStore($manager, $PROD);
    $sbxDocs = new MongoDocumentStore($manager, $SBX);
    $prodW = new EmulatedWriter($prod, $prodDocs, 501, templateApp: 1);

    echo "== 2. 在「生产」临时库造一个小企业\n";
    $prod->exec("INSERT INTO org_dept (id, company_id, parent_id, name, sort_order, status, path, depth) VALUES (1, 501, NULL, '总部', 0, 1, '/1/', 0), (2, 501, 1, '安全部', 0, 1, '/1/2/', 1)");
    $prod->exec("INSERT INTO iam_user (id, company_id, user_id, employee_no, display_name, email, permission_level, primary_dept_id) VALUES (1, 501, 1001, 'E001', '王总', 'wang@example.com', 'super_admin', 1), (2, 501, 1002, 'E002', '张三', 'zhang@example.com', 'employee', 2), (3, 501, 1003, NULL, '李四', NULL, 'employee', 2)");
    $prod->exec('INSERT INTO org_user_dept (company_id, iam_user_id, dept_id, is_primary) VALUES (501, 1, 1, 1), (501, 2, 2, 1), (501, 3, 2, 1)');
    $ids = Fixture::seed($prodW, $prod);
    // 范围外的第二个系统：不克隆，导出里也不应出现
    $other = $prodW->createApp('不相关的系统');
    $prodW->createColumn($other, 'form', '别的表单', null, 'seed:x');
    $ok($ids['app'] === 1, '系统 #'.$ids['app'].'，栏目 '.implode('/', [$ids['group'], $ids['hazard'], $ids['area'], $ids['board']]));

    echo "== 3. 沙箱开通（模拟 company-service 种的默认组织）+ ID 保真克隆\n";
    $sbx->exec("INSERT INTO org_dept (id, company_id, parent_id, name, sort_order, status, path, depth) VALUES (1, 900, NULL, '沙箱默认部门', 0, 1, '/1/', 0)");
    $cloner = new SandboxCloner($prod, $sbx, $prodDocs, $sbxDocs, 900, progress: static fn (string $m) => print("     · {$m}\n"));
    $stats = $cloner->clone([$ids['app']]);
    $ok(($stats['tables']['system_columns'] ?? 0) === 4 && ($stats['documents']['form_designer_schemas'] ?? 0) === 3, '克隆：栏目 '.($stats['tables']['system_columns'] ?? 0).'，定义文档 '.($stats['documents']['form_designer_schemas'] ?? 0).'，打印 '.($stats['documents']['system_1_print_templates'] ?? 0));
    $u = $sbx->first('SELECT company_id, email, employee_no FROM iam_user WHERE id = 2');
    $ok((int) $u['company_id'] === 900 && $u['email'] === null && $u['employee_no'] === null, '组织镜像：原 id、企业号换成沙箱、邮箱工号已脱敏');
    $ok($sbx->first("SELECT name FROM org_dept WHERE id = 1")['name'] === '总部', '开通时的默认部门被镜像替换');
    $ok($sbx->first('SELECT COUNT(*) AS n FROM system_apps')['n'] == 1, '范围外系统没有被克隆');
    $ok($sbx->first('SELECT COUNT(*) AS n FROM system_1_approval_flows')['n'] == 1, '审批只克隆 active 版本');

    echo "== 4. 回环：沙箱导出 vs 生产导出，逐对象哈希\n";
    $reader = static fn (Db $db, MongoDocumentStore $docs) => new TenantReader($db, $docs);
    $base = $reader($sbx, $sbxDocs)->read([$ids['app']]);
    $prodBase = $reader($prod, $prodDocs)->read([$ids['app']]);
    $mm = (new SnapshotVerifier())->mismatches($prodBase, $base, [], true);
    $ok($mm === [] && count($base->objects) === 13, '对象 '.count($base->objects).' 个，全部一致；整包哈希 '.substr($base->contentHash(), 7, 16));
    foreach ($mm as $m) {
        echo '       不一致：'.$m['key']."\n";
    }

    echo "== 5. 伙伴在沙箱修改（新对象 id ≥ 10 亿）→ 提交包、差异、lint\n";
    $sbxW = new EmulatedWriter($sbx, $sbxDocs, 900, templateApp: 1);
    $new = Fixture::partnerEdits($sbxW, $ids);
    $ok($new['new_col'] >= 1_000_000_000, '沙箱新建栏目 id = '.$new['new_col']);
    $target = $reader($sbx, $sbxDocs)->read([$ids['app']]);
    $diff = (new DiffBuilder())->build($base, $target, ['form:'.$ids['hazard'] => $reader($prod, $prodDocs)->dataCounts($ids['app'], [$ids['hazard']])[$ids['hazard']] ?? 0]);
    $lint = (new Linter())->lint($base, $target, $diff);
    $s = $diff['summary'];
    $ok($s['added'] === 3 && $s['modified'] === 6, "差异：新增 {$s['added']} / 修改 {$s['modified']} / 删除 {$s['removed']}");
    $ok(array_filter($lint, static fn ($l) => $l['level'] === 'error') === [], 'lint 无 error（'.count($lint).' 条提示）');

    echo "== 6. 发布：生产快照 → 合并（只经「服务写口」）\n";
    $pre = $reader($prod, $prodDocs)->read([$ids['app']]);
    $r = (new MergeApplier())->apply($base, $target, $pre, $prodW, ['tag' => 'dlg42', 'hidden_fields_mode' => 'hide', 'gray_release' => true, 'reviewer_iam_user_ids' => [2]]);
    $ok($r['status'] === 'succeeded', '合并 '.$r['status'].'：'.count($r['changes']).' 项变更，'.count($r['skipped']).' 项跳过');
    foreach ($r['changes'] as $c) {
        echo "     · {$c}\n";
    }
    $after = $reader($prod, $prodDocs)->read([$ids['app']]);
    foreach (['sys:1', 'col:'.$ids['hazard'], 'col:'.$ids['area'], 'flow:'.$ids['hazard'], 'print:1/'.$ids['print']] as $k) {
        $ok($after->hashOf($k) === $target->hashOf($k), '生产 '.$k.' = 沙箱');
    }
    // 导出 → 安装 → 再导出：新建对象内容在生产里与沙箱一致（只有生产 id 不同）
    $newCol = $r['id_map']['col:'.$new['new_col']];
    $ok(Canonical::hash($after->get('form:'.$newCol)['data']) === Canonical::hash($target->get('form:'.$new['new_col'])['data']), '新表单装进生产后再导出，内容哈希与沙箱相同（生产栏目 #'.$newCol.'）');
    $newPrint = $r['id_map']['print:1/'.$new['new_print']];
    $ok(Canonical::hash($after->get('print:1/'.$newPrint)['data']) === Canonical::hash($target->get('print:1/'.$new['new_print'])['data']), '新打印模板再导出一致');
    $hidden = array_column($after->get('form:'.$ids['hazard'])['data']['fieldSchema'], 'visible', 'code');
    $ok($hidden['area_name'] === false, '删除字段在生产改为隐藏（数据保留）');

    echo "== 7. 回滚：逆序补偿 → 与发布前快照逐对象一致\n";
    $rb = (new Rollbacker())->rollback($r['journal'], $prodW);
    $ok($rb['ok'], '补偿 '.count($rb['done']).' 步，未完成 '.count($rb['incomplete']));
    $back = $reader($prod, $prodDocs)->read([$ids['app']]);
    $newKeys = array_values(array_diff(array_keys($after->objects), array_keys($pre->objects)));
    $mm = (new SnapshotVerifier())->mismatches($pre, $back, $newKeys, true);
    $ok($mm === [], '回滚后 '.count($back->objects).' 个对象与快照一致，'.count($newKeys).' 个新建对象已下线');
    foreach ($mm as $m) {
        echo '       不一致：'.$m['key']."\n";
    }
    $ok($back->contentHash() === $pre->contentHash(), '整包哈希相同');
} catch (Throwable $e) {
    $ok(false, get_class($e).': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
} finally {
    if (! isset($opts['keep'])) {
        $cleanup();
        echo "== 临时库已删除（{$PROD}、{$SBX}，MySQL + Mongo）\n";
    }
}

echo $fail === 0 ? "\n回环测试全部通过\n" : "\n回环测试失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
