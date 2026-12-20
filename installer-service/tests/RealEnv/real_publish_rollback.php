<?php

/**
 * W1（G §5 ④）：installer 的 HttpProductionWriter 对**真实上游服务代码**（company / forms / workflow / print 的 /opt 副本 + overlay + 补丁 57，
 * 跑在临时端口、连临时库）做一次「发布 → 回滚」，并验证 W1 的两个新反操作（删定义、按原 id 恢复打印模板）与残留重试。
 * 由 run.sh 调用（它负责建中心临时库、起服务、收尾）；本脚本负责租户临时库（生产 = <前缀>501，沙箱 = <前缀>900，MySQL + Mongo）。
 *
 *   php real_publish_rollback.php <installer 目录> <kit 目录> <租户库前缀>
 *
 * 线上库只读 jdy2_company_1 的 SHOW CREATE TABLE。退出码 0 = 全部通过。
 */

declare(strict_types=1);

[$_, $installerDir, $kitDir, $tenantPrefix] = $argv + [null, null, null, null];
if (! is_string($tenantPrefix) || ! str_starts_with($tenantPrefix, 'jdy2_tmp_b2_W1')) {
    fwrite(STDERR, "租户库前缀必须以 jdy2_tmp_b2_W1 开头\n");
    exit(2);
}

require $installerDir.'/vendor/autoload.php';
require_once $kitDir.'/tests/Support/EmulatedWriter.php';
require_once $kitDir.'/tests/Support/Fixture.php';

use App\Tenant\HttpProductionWriter;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Clone\SandboxCloner;
use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\MongoDocumentStore;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;

$app = require $installerDir.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$ports = [];
foreach (explode(',', (string) getenv('W1_PORTS')) as $kv) {
    [$k, $v] = explode('=', $kv);
    $ports[$k] = 'http://127.0.0.1:'.$v;
}
config(['installer.services' => $ports + ['internal_service_token' => (string) getenv('INSTALLER_SERVICES_TOKEN'), 'undo_token' => (string) getenv('INSTALLER_UNDO_TOKEN'), 'timeout' => 30]]);

$socket = '/var/run/mysqld/mysqld.sock';
$PROD = $tenantPrefix.'501';
$SBX = $tenantPrefix.'900';
$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? '  [OK]   ' : '  [FAIL] ').$msg."\n";
    if (! $cond) {
        $fail++;
    }
};
$root = new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4', 'root', '');
$root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$manager = new MongoDB\Driver\Manager('mongodb://127.0.0.1:27017');
$cleanup = static function () use ($root, $manager, $PROD, $SBX): void {
    foreach ([$PROD, $SBX] as $d) {
        $root->exec('DROP DATABASE IF EXISTS `'.$d.'`');
        $manager->executeCommand($d, new MongoDB\Driver\Command(['dropDatabase' => 1]));
    }
};
$cleanup();

try {
    echo "== 1. 租户临时库（结构只读自 jdy2_company_1）\n";
    $tables = [];
    foreach ($root->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = 'jdy2_company_1' AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (str_starts_with($t, 'df_rt_') || (preg_match('/^system_(\d+)_/', $t, $m) && $m[1] !== '1')) {
            continue;
        }
        $tables[] = $t;
    }
    foreach ([$PROD, $SBX] as $d) {
        $root->exec('CREATE DATABASE `'.$d.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $pdo = static function (string $db) use ($socket): PDO {
        $p = new PDO('mysql:unix_socket='.$socket.';dbname='.$db.';charset=utf8mb4', 'root', '');
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $p;
    };
    $prod = new Db($pdo($PROD), $PROD);
    $sbx = new Db($pdo($SBX), $SBX);
    $prod->exec('SET FOREIGN_KEY_CHECKS = 0');
    $sbx->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $t) {
        $ddl = (string) preg_replace('/\sAUTO_INCREMENT=\d+/', '', (string) $root->query('SHOW CREATE TABLE `jdy2_company_1`.`'.$t.'`')->fetch(PDO::FETCH_ASSOC)['Create Table']);
        $prod->exec($ddl);
        if (! str_starts_with($t, 'system_1_')) {
            $sbx->exec($ddl);
        }
    }
    // 租户迁移记录照抄（company-service 每次请求 ensureSchema：表已按线上结构建好，迁移就不该再跑）
    foreach ([$PROD, $SBX] as $d) {
        $root->exec('INSERT INTO `'.$d.'`.migrations SELECT * FROM `jdy2_company_1`.migrations');
    }
    $prod->exec('SET FOREIGN_KEY_CHECKS = 1');
    $sbx->exec('SET FOREIGN_KEY_CHECKS = 1');
    $ok(true, count($tables).' 张表');

    $names = new TableNames(formsPerApp: false, printPerApp: true);
    $prodDocs = new MongoDocumentStore($manager, $PROD);
    $sbxDocs = new MongoDocumentStore($manager, $SBX);
    $prodW = new EmulatedWriter($prod, $prodDocs, 501, $names, templateApp: 1);

    echo "== 2. 「生产」企业 501 的现状（直接写临时库，模拟已有数据）\n";
    $prod->exec("INSERT INTO org_dept (id, company_id, parent_id, name, sort_order, status, path, depth) VALUES (1, 501, NULL, '总部', 0, 1, '/1/', 0), (2, 501, 1, '安全部', 0, 1, '/1/2/', 1)");
    $prod->exec("INSERT INTO iam_user (id, company_id, user_id, employee_no, display_name, email, permission_level, primary_dept_id) VALUES (1, 501, 1001, 'E001', '王总', 'wang@example.com', 'super_admin', 1), (2, 501, 1002, 'E002', '张三', 'zhang@example.com', 'employee', 2), (3, 501, 1003, NULL, '李四', NULL, 'employee', 2)");
    $prod->exec('INSERT INTO org_user_dept (company_id, iam_user_id, dept_id, is_primary) VALUES (501, 1, 1, 1), (501, 2, 2, 1), (501, 3, 2, 1)');
    // company-service 中心库（run.sh 建的临时库）里登记企业 501：provision_status=ready 才认租户库
    $central = (string) getenv('W1_CENTRAL_COMPANY_DB');
    if (str_starts_with($central, 'jdy2_tmp_b2_W1')) {
        $root->exec('INSERT INTO `'.$central."`.companies (id, name, code, status, provision_status, mysql_database, mongodb_database, creator_user_id, created_at, updated_at) VALUES (501, 'W1 测试企业', 'w1-501', 'active', 'ready', '".$PROD."', '".$PROD."', 1001, NOW(), NOW())");
    }
    $ids = Fixture::seed($prodW, $prod);
    $sysId = $ids['app'];
    // W1 场景：一个「只建了栏目还没设计」的表单栏目；一个后来会被伙伴删掉的打印模板
    $empty = $prodW->createColumn($sysId, 'form', '巡检记录', null, 'seed:e');
    $print2 = $prodW->createPrintTemplate($sysId, $ids['hazard'], '旧版通知书', ['cells' => [[['value' => '旧版']]], 'paper' => ['size' => 'A4']]);
    // 系统访问成员：审核人张三（iam 2）在内 —— 上游要求自定义发布成员必须是访问成员（W1 在这里发现，见 MergeApplier::grayPlan）
    $prod->exec("INSERT INTO sys_app_access_member (company_id, system_app_id, iam_user_id, status, created_at, updated_at) VALUES (501, {$sysId}, 2, 1, NOW(), NOW())");
    $ok(true, "系统 #{$sysId}，空栏目 #{$empty}，待删打印 #{$print2}");

    echo "== 3. 克隆进沙箱 900，伙伴修改\n";
    $sbx->exec("INSERT INTO org_dept (id, company_id, parent_id, name, sort_order, status, path, depth) VALUES (1, 900, NULL, '沙箱默认部门', 0, 1, '/1/', 0)");
    (new SandboxCloner($prod, $sbx, $prodDocs, $sbxDocs, 900))->clone([$sysId]);
    $reader = static fn (Db $db, MongoDocumentStore $docs) => new TenantReader($db, $docs, $names);
    $base = $reader($sbx, $sbxDocs)->read([$sysId]);
    $sbxW = new EmulatedWriter($sbx, $sbxDocs, 900, $names, templateApp: 1);
    $new = Fixture::partnerEdits($sbxW, $ids);
    $sbxW->createDefinition($sysId, $empty, ['formSchema' => ['title' => '巡检记录', 'fieldCodeSeq' => 1], 'fieldSchema' => [Fixture::field('fld_1', 'spot', 'input_text', '巡检点')]]);
    $sbxW->deletePrintTemplate($sysId, $print2);
    $target = $reader($sbx, $sbxDocs)->read([$sysId]);
    $ok(true, '沙箱新栏目 #'.$new['new_col'].'，空栏目补了定义，删了打印 #'.$print2);

    $writer = static fn () => new HttpProductionWriter(501, 1001, $prod, $names);
    // XB2（RB2 P1-2）：撤销口只认这次发布登记过的对象，和 DelegationPublishHandler / ResidualCleanupHandler 一样先登记
    $undoWriter = static function (array $journal) use ($writer): HttpProductionWriter {
        $w = $writer();
        $w->limitUndoTo($journal);

        return $w;
    };
    // 与 DelegationPublishHandler::accessMembers 相同的读法
    $access = static function () use ($prod, $sysId): array {
        $out = [];
        foreach ($prod->select('SELECT system_app_id, iam_user_id FROM sys_app_access_member WHERE status = 1 AND system_app_id IN '.Db::in([$sysId])) as $r) {
            $out[(int) $r['system_app_id']][] = (int) $r['iam_user_id'];
        }

        return $out;
    };
    $publish = static function (string $tag) use ($reader, $prod, $prodDocs, $sysId, $base, $target, $writer, $access): array {
        $pre = $reader($prod, $prodDocs)->read([$sysId]);
        $t0 = microtime(true);
        $r = (new MergeApplier())->apply($base, $target, $pre, $writer(), ['tag' => $tag, 'hidden_fields_mode' => 'hide', 'gray_release' => true, 'reviewer_iam_user_ids' => [2, 3], 'access_members' => $access()]);

        return [$pre, $r, round(microtime(true) - $t0, 2)];
    };

    $hazardDefBefore = (new EmulatedWriter($prod, $prodDocs, 501, $names))->latestDefinitionId($sysId, $ids['hazard']);
    echo "== 4. 发布（HttpProductionWriter → 真实服务）\n";
    [$pre, $r, $sec] = $publish('w1a');
    $ok($r['status'] === 'succeeded', '合并 '.$r['status'].'：'.count($r['changes']).' 项变更，'.count($r['skipped']).' 项跳过，'.$sec.' 秒');
    foreach ($r['errors'] as $e) {
        echo '     ! '.mb_substr(json_encode($e, JSON_UNESCAPED_UNICODE), 0, 600)."\n";
    }
    if ($r['status'] !== 'succeeded') {
        throw new RuntimeException('发布没成功，后面不用跑了');
    }
    foreach ($r['changes'] as $c) {
        echo "     · {$c}\n";
    }
    foreach ($r['skipped'] as $c) {
        echo '     - 跳过 '.(is_string($c) ? $c : json_encode($c, JSON_UNESCAPED_UNICODE))."\n";
    }
    $after = $reader($prod, $prodDocs)->read([$sysId]);
    foreach (['sys:'.$sysId, 'col:'.$ids['hazard'], 'col:'.$ids['area'], 'flow:'.$ids['hazard'], 'print:'.$sysId.'/'.$ids['print'], 'form:'.$empty] as $k) {
        $ok($after->hashOf($k) !== null && $after->hashOf($k) === $target->hashOf($k), '生产 '.$k.' = 沙箱');
    }
    $ok($after->get('print:'.$sysId.'/'.$print2) === null, '打印 #'.$print2.' 已在生产删除（软删）');
    $preEmptyDef = (new EmulatedWriter($prod, $prodDocs, 501, $names))->latestDefinitionId($sysId, $empty);
    $ok($preEmptyDef !== null, '空栏目在生产有了定义 #'.$preEmptyDef);

    echo "== 5. 回滚（删定义 / 按原 id 恢复打印 走补丁 57 的内部口）\n";
    $rb = (new Rollbacker())->rollback($r['journal'], $undoWriter($r['journal']));
    $ok($rb['ok'] && $rb['incomplete_entries'] === [], '补偿 '.count($rb['done']).' 步，未完成 '.count($rb['incomplete']));
    foreach ($rb['done'] as $d) {
        echo "     · {$d}\n";
    }
    foreach ($rb['incomplete'] as $d) {
        echo '     ! '.(is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE))."\n";
    }
    $back = $reader($prod, $prodDocs)->read([$sysId]);
    $newKeys = array_values(array_diff(array_keys($after->objects), array_keys($pre->objects)));
    $mm = (new SnapshotVerifier())->mismatches($pre, $back, $newKeys, true);
    $ok($mm === [], '回滚后 '.count($back->objects).' 个对象与发布前快照逐对象一致');
    foreach ($mm as $m) {
        echo '       不一致：'.$m['key']."\n";
    }
    $ok($back->contentHash() === $pre->contentHash(), '整包哈希相同');
    $ew = new EmulatedWriter($prod, $prodDocs, 501, $names);
    $ok($ew->latestDefinitionId($sysId, $empty) === null, '空栏目发布时新存的定义被删掉（W1 之前撤不掉）');
    $ok($ew->latestDefinitionId($sysId, $ids['hazard']) === $hazardDefBefore, '隐患登记最新定义 id 回到发布前那一版（不是「再存一版」）');
    $row = $prod->first('SELECT deleted_at FROM '.$prod->q($names->printTemplates($sysId)).' WHERE id = ?', [$print2]);
    $ok($row !== null && $row['deleted_at'] === null, '打印 #'.$print2.' 按原 id 恢复');
    $ok($prod->first('SELECT id FROM form_publish WHERE column_id = ?', [$empty]) === null, '空栏目发布时新写的发布配置被删掉');

    echo "== 6. 撤不掉 → 残留条目 → 清掉阻碍后重试（残留清理队列的执行路径）\n";
    [$pre2, $r2] = $publish('w1b');
    $ok($r2['status'] === 'succeeded', '再次发布 '.$r2['status']);
    $after2 = $reader($prod, $prodDocs)->read([$sysId]);
    $newDef = (int) $ew->latestDefinitionId($sysId, $empty);
    $prod->insert('form_instances_index', ['definition_id' => $newDef, 'mongo_instance_id' => sprintf('%024d', 99), 'system_id' => $sysId, 'column_id' => $empty, 'status' => 'submitted', 'created_by' => 2, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    $rb2 = (new Rollbacker())->rollback($r2['journal'], $undoWriter($r2['journal']));
    $ok(! $rb2['ok'] && count($rb2['incomplete_entries']) === 1 && ($rb2['incomplete_entries'][0]['entry']['op'] ?? '') === 'definition_saved', '有人已用新定义提交了数据：删定义被 409 拒绝 → 1 条残留：'.($rb2['incomplete_entries'][0]['message'] ?? '-'));
    $prod->exec('DELETE FROM form_instances_index WHERE definition_id = '.$newDef);
    $msg = (new Rollbacker())->undoEntry($rb2['incomplete_entries'][0]['entry'], $undoWriter($r2['journal']));
    $ok(is_string($msg) && $ew->latestDefinitionId($sysId, $empty) === null, '数据清掉后重试这条：'.$msg);
    $back2 = $reader($prod, $prodDocs)->read([$sysId]);
    $newKeys2 = array_values(array_diff(array_keys($after2->objects), array_keys($pre2->objects)));
    $ok((new SnapshotVerifier())->mismatches($pre2, $back2, $newKeys2, true) === [] && $back2->contentHash() === $pre2->contentHash(), '重试后与第二次发布前快照一致');

    echo "== 7. 内部口的口令闸\n";
    $forms = config('installer.services.forms');
    $res = Http::withHeaders(['X-Company-Id' => '501'])->acceptJson()->delete($forms.'/api/v1/internal/jdy2/form-definitions/1', ['system_id' => $sysId, 'column_id' => $empty]);
    $ok(in_array($res->status(), [401, 403], true), '不带口令删定义 → '.$res->status().'（401 = 全局口令闸先拦下，403 = 本接口自己的闸）');
    $res = Http::withHeaders(['X-Company-Id' => '501', 'X-Internal-Service-Token' => 'wrong'])->acceptJson()->post(config('installer.services.print').'/api/v1/internal/jdy2/print-templates/'.$print2.'/restore', ['system_id' => $sysId]);
    $ok($res->status() === 403, '口令不对恢复打印 → '.$res->status());
    $res = Http::withHeaders(['X-Company-Id' => '501', 'X-Internal-Service-Token' => 'wrong'])->acceptJson()->delete(config('installer.services.company').'/api/v1/internal/jdy2/form-publish/'.$sysId.'/'.$ids['hazard']);
    $ok(in_array($res->status(), [401, 403], true) && $prod->first('SELECT id FROM form_publish WHERE column_id = ?', [$ids['hazard']]) !== null, '口令不对删发布配置 → '.$res->status().'，没删');
} catch (Throwable $e) {
    $ok(false, get_class($e).': '.mb_substr($e->getMessage(), 0, 800).' @ '.basename($e->getFile()).':'.$e->getLine());
} finally {
    $cleanup();
    echo "== 租户临时库已删除（{$PROD}、{$SBX}，MySQL + Mongo）\n";
}

echo $fail === 0 ? "\n真实服务发布 / 回滚全部通过\n" : "\n失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
