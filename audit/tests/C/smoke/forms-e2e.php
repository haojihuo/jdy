<?php
require __DIR__.'/e2e-lib.php';
$base = $argv[1];
$app = bootE2e($base);
use Illuminate\Support\Facades\{DB, Http, Schema, Artisan};
use App\Domain\Forms\{FormInstanceService, FormDesignerDefinitionService};
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\TenantConnectionManager;
use MongoDB\BSON\ObjectId;

const CID = 1; const SYS = 7; const COL = 9; const UID = 3;
$T = TenantConnectionManager::MYSQL_CONNECTION;
$tenant = function (callable $fn) use ($app, $T) { $app->make(TenantConnectionManager::class)->configureMysql(CID); try { return $fn(DB::connection($T)); } finally { DB::purge($T); } };
$svc = fn () => $app->make(FormInstanceService::class);
$mongo = $app->make(TenantMongoWriter::class);

// ---- 子进程模式：并发提交 ----
if (($argv[2] ?? '') === 'child') {
    [$defId, $n] = [(int) $argv[3], (int) $argv[4]];
    usleep(max(0, (int) (((float) $argv[5]) * 1e6 - microtime(true) * 1e6)));   // 约好同一时刻起跑
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        try { $r = $svc()->store(CID, UID, $defId, 'submit', ['title' => 'c'], [], 0); $d = $svc()->getInstanceDetail(CID, $defId, $r['mongo_instance_id']); $out[] = $d['root_values']['sn'] ?? '?'; }
        catch (\Throwable $e) { $out[] = 'ERR:'.$e->getMessage(); }
    }
    echo json_encode($out); exit(0);
}

DB::statement('CREATE DATABASE IF NOT EXISTS company_1');
$schemaFor = fn () => ['formSchema' => ['title' => '冒烟'], 'fieldSchema' => [
    ['id' => 'f1', 'code' => 'title', 'type' => 'input', 'label' => '标题'],
    ['id' => 'f2', 'code' => 'sn', 'type' => 'serial_number', 'label' => '编号', 'specialSettings' => ['rules' => [
        ['id' => 'r1', 'type' => 'literal', 'value' => 'A'],
        ['id' => 'r2', 'type' => 'date', 'formatMode' => 'custom', 'customFormat' => 'yyyyMMdd'],
        ['id' => 'r3', 'type' => 'counter', 'resetCycle' => 'day', 'digits' => 4, 'initialValue' => 1],
    ]]],
    ['id' => 's1', 'code' => 'items', 'type' => 'subform', 'label' => '明细'],
    ['id' => 'c1', 'code' => 'qty', 'type' => 'input', 'label' => '数量', 'parentId' => 's1'],
]];
$defs = $app->make(FormDesignerDefinitionService::class);
$def1 = $defs->store(CID, UID, SYS, COL, $schemaFor())['id'];
$def2 = $defs->store(CID, UID, SYS, COL, $schemaFor())['id'];
$defOther = $defs->store(CID, UID, SYS, 10, $schemaFor())['id'];

echo "[e2e] 建单：索引行先占 writing，最后转正（Z-088）\n";
$r = $svc()->store(CID, UID, $def2, 'draft', ['title' => 'd1'], ['s1' => [['qty' => 1], ['qty' => 2]]], 0);
$mid = $r['mongo_instance_id'];
$row = $tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $mid)->first());
ok($row !== null && $row->status === 'draft' && (int) $row->created_by === UID && (int) $row->column_id === COL, '草稿：索引行存在且状态 draft', $row);
ok($tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $mid)->count()) === 1, '只有一条索引行（没有重复插入）');
$doc = $mongo->findOneById('company_1', 'form_instances', $mid);
ok($doc !== null && $doc['status'] === 'draft' && $doc['root_values']['title'] === 'd1', 'Mongo 主单 _id 就是索引行里的 id');
ok($r['lines_inserted'] === 2, '子表两行');
ok($tenant(fn ($c) => $c->table('form_instances_index')->where('status', 'writing')->count()) === 0, '没有残留的 writing 行');

echo "[e2e] 流水号：业务时区 + 单语句取号（Z-069、Z-185）\n";
$bj = now('Asia/Shanghai')->format('Ymd');
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 's1', 'sn' => 'client-forged'], [], 0);
$d = $svc()->getInstanceDetail(CID, $def2, $r['mongo_instance_id']);
ok($d['root_values']['sn'] === "A-{$bj}-0001" || $d['root_values']['sn'] === "A{$bj}0001", '第一个号：日期段是北京日期、计数从起始值开始', $d['root_values']['sn']);
$sep = str_contains($d['root_values']['sn'], '-') ? '-' : '';
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 's2'], [], 0);
$d2 = $svc()->getInstanceDetail(CID, $def2, $r['mongo_instance_id']);
ok($d2['root_values']['sn'] === "A{$sep}{$bj}{$sep}0002", '第二个号 0002', $d2['root_values']['sn']);
ok($d['status'] === 'submitted', '提交：索引状态 submitted');
// UTC 16:00 之后（北京已是次日）取到的周期键应是北京日期
Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::parse('2027-03-01 18:30:00', 'UTC'));
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 'tz'], [], 0);
$dtz = $svc()->getInstanceDetail(CID, $def2, $r['mongo_instance_id']);
Illuminate\Support\Carbon::setTestNow();
ok($dtz['root_values']['sn'] === "A{$sep}20270302{$sep}0001", 'UTC 3/1 18:30 提交 → 编号日期 0302、当日计数从 1 开始', $dtz['root_values']['sn']);
ok($tenant(fn ($c) => $c->table('form_serial_sequences')->where('period_key', '20270302')->value('current_value')) == 1, '周期键按北京日期');

echo "[e2e] 并发取号（8 进程 × 5 笔；计数表先删掉，连建表竞态一起压）\n";
$tenant(fn ($c) => $c->statement('DROP TABLE form_serial_sequences'));
$go = microtime(true) + 1.5; $procs = [];
for ($i = 0; $i < 8; $i++) { $procs[] = popen('php '.escapeshellarg(__FILE__).' '.escapeshellarg($base)." child $defOther 5 $go 2>&1", 'r'); }
$all = [];
foreach ($procs as $p) { $raw = stream_get_contents($p); pclose($p); $j = json_decode(substr($raw, (int) strrpos($raw, '[')), true); $all = array_merge($all, is_array($j) ? $j : ['ERR:bad output '.substr($raw, -300)]); }
$errs = array_values(array_filter($all, fn ($s) => str_starts_with((string) $s, 'ERR')));
ok($errs === [], '40 笔并发提交没有一笔报错（原来头两笔会因「表已存在」/ 死锁 500）', array_slice($errs, 0, 3));
ok(count($all) === 40 && count(array_unique($all)) === 40, '40 个号互不相同', count(array_unique($all)));
$nums = array_map(fn ($s) => (int) substr((string) $s, -4), $all); sort($nums);
ok($nums === range(1, 40), '号段连续 1..40');

echo "[e2e] 中途失败的补偿（Z-088）\n";
$failing = function (string $failOn) use ($app) {
    return new class($app->make(TenantConnectionManager::class), $failOn) extends TenantMongoWriter {
        public function __construct($c, private string $failOn) { parent::__construct($c); }
        public function insertDocument(string $databaseName, string $collection, array $document): string {
            if ($collection === $this->failOn) { throw new \RuntimeException('injected mongo failure'); }
            return parent::insertDocument($databaseName, $collection, $document);
        }
    };
};
$counts = fn () => [$tenant(fn ($c) => $c->table('form_instances_index')->count()), $mongo->countDocuments('company_1', 'form_instances', ['_id' => ['$exists' => true]]), $mongo->countDocuments('company_1', 'form_instance_lines', ['_id' => ['$exists' => true]])];
$before = $counts();
$app->instance(TenantMongoWriter::class, $failing('form_instance_lines'));
$threw = false; try { $svc()->store(CID, UID, $def2, 'draft', ['title' => 'x'], ['s1' => [['qty' => 1]]], 0); } catch (\RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw === 'injected mongo failure' && $counts() === $before, '写子表行时失败：主单、子表行、索引行都不留', [$threw, $before, $counts()]);
$app->instance(TenantMongoWriter::class, $failing('form_instances'));
$threw = false; try { $svc()->store(CID, UID, $def2, 'draft', ['title' => 'x'], [], 0); } catch (\RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw === 'injected mongo failure' && $counts() === $before, '写主单时失败：占位索引行撤掉', [$threw, $before, $counts()]);
$app->instance(TenantMongoWriter::class, $mongo);

echo "[e2e] 列表不显示 writing；对账命令（Z-088）\n";
$old = now()->subHour();
$ghost = (string) new ObjectId;
$half = $mongo->insertDocument('company_1', 'form_instances', ['definition_id' => $def2, 'system_id' => SYS, 'column_id' => COL, 'status' => 'submitted', 'root_values' => ['title' => 'half'], 'created_by' => UID]);
$tenant(function ($c) use ($ghost, $half, $def2, $old) {
    foreach ([$ghost, $half] as $hex) { $c->table('form_instances_index')->insert(['definition_id' => $def2, 'mongo_instance_id' => $hex, 'system_id' => SYS, 'column_id' => COL, 'status' => 'writing', 'created_by' => UID, 'created_at' => $old, 'updated_at' => $old]); }
});
$mongo->insertDocument('company_1', 'form_instance_lines', ['instance_id' => new ObjectId($ghost), 'subform_field_id' => 's1', 'line_no' => 1, 'values' => ['qty' => 9]]);
$orphan = sprintf('%08x', time() - 3600).substr((string) new ObjectId, 8);
$mongo->insertDocument('company_1', 'form_instances', ['_id' => new ObjectId($orphan), 'definition_id' => $def2, 'system_id' => SYS, 'column_id' => COL, 'status' => 'submitted', 'root_values' => [], 'created_by' => UID]);
ok($mongo->findOneById('company_1', 'form_instances', $orphan) !== null, 'insertDocument 认调用方给的 _id');
$list = $svc()->listInstances(CID, $def2, 1, 100, 0);
$ids = array_column($list['items'], 'mongo_instance_id');
ok(! in_array($ghost, $ids, true) && ! in_array($half, $ids, true) && in_array($mid, $ids, true), '列表里没有 writing 的行，正常的还在', count($ids));
$totalBefore = $list['pagination']['total'];
Artisan::call('jdy2:forms-reconcile', ['companyId' => CID]);
$outDry = Artisan::output();
ok($tenant(fn ($c) => $c->table('form_instances_index')->where('status', 'writing')->count()) === 2 && ($mongo->findOneById('company_1', 'form_instances', $orphan)['status'] ?? '') === 'submitted', '预演：什么都不改', $outDry);
ok(str_contains($outDry, '补状态 1') && str_contains($outDry, '删孤儿索引行 1') && str_contains($outDry, '无索引主单 1'), '预演报告：三类各 1 条', $outDry);
Artisan::call('jdy2:forms-reconcile', ['companyId' => CID, '--apply' => true]);
$outApply = Artisan::output();
ok($tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $half)->value('status')) === 'submitted', '--apply：主单已写入的 writing 行补成 submitted');
ok($tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $ghost)->count()) === 0 && $mongo->countDocuments('company_1', 'form_instance_lines', ['instance_id' => new ObjectId($ghost)]) === 0, '--apply：没有主单的 writing 行和它的子表行删掉');
ok(($mongo->findOneById('company_1', 'form_instances', $orphan)['status'] ?? '') === 'deleted', '--apply：没有索引的主单软删');
ok($svc()->listInstances(CID, $def2, 1, 100, 0)['pagination']['total'] === $totalBefore + 1, '补状态后那张单出现在列表里');
Artisan::call('jdy2:forms-reconcile', ['companyId' => CID, '--apply' => true]);
ok(str_contains(Artisan::output(), '补状态 0、删孤儿索引行 0；无索引主单 0'), '再跑一遍：没有可处理的（幂等）');
ok($mongo->findOneById('company_1', 'form_instances', $mid)['status'] === 'draft', '正常数据没有被动过');

echo "[e2e] 乐观锁用整型版本（Z-115）\n";
$d = $svc()->getInstanceDetail(CID, $def2, $mid);
$svc()->updateInstance(CID, $def2, $mid, ['title' => 'e1'], null, null, 0, null, UID, $d['updated_at']);
ok($tenant(fn ($c) => Schema::connection($c->getName())->hasColumn('form_instances_index', 'version')), 'version 列按需加上（MySQL ALTER 成功）');
ok((int) $tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $mid)->value('version')) >= 1, '保存后 version 前进');
$v1 = (int) $tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $mid)->value('version'));
$svc()->updateInstance(CID, $def2, $mid, ['title' => 'e2'], null, null, 0, null, UID, null);
ok((int) $tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $mid)->value('version')) === $v1 + 1, '不带 expected_updated_at 的保存也让 version + 1');
// 两个请求读到同一份索引行、同一秒内先后抢版本：原来都能过，现在只有一个能过
$claim = new ReflectionMethod(FormInstanceService::class, 'claimInstanceVersion'); $claim->setAccessible(true);
$res = $tenant(function ($c) use ($claim, $svc, $mid) {
    $idx = $c->table('form_instances_index')->where('mongo_instance_id', $mid)->first();
    $s = $svc(); $out = [];
    foreach ([1, 2] as $_) { try { $claim->invoke($s, $c->getName(), 'form_instances_index', $idx, (string) $idx->updated_at); $out[] = 'ok'; } catch (\RuntimeException $e) { $out[] = $e->getMessage() === FormInstanceService::ERR_INSTANCE_STALE ? 'stale' : $e->getMessage(); } }
    return $out;
});
ok($res === ['ok', 'stale'], '同一秒内两个请求拿同一份读数抢版本：一个成功一个 STALE', $res);
$d = $svc()->getInstanceDetail(CID, $def2, $mid);
$threw = false; try { $svc()->updateInstance(CID, $def2, $mid, ['title' => 'e3'], null, null, 0, null, UID, '2020-01-01 00:00:00'); } catch (\RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw === FormInstanceService::ERR_INSTANCE_STALE, '过期的 expected_updated_at 仍然 409');
ok($svc()->getInstanceDetail(CID, $def2, $mid)['root_values']['title'] === 'e2', '被拒的那次没有写进去');

echo "[e2e] 启流没成 → 退回草稿（Z-088）\n";
$tenant(function ($c) { Schema::connection($c->getName())->create('system_columns', function ($t) { $t->id(); $t->unsignedBigInteger('system_app_id'); $t->string('node_type', 32); }); $c->table('system_columns')->insert(['id' => COL, 'system_app_id' => SYS, 'node_type' => 'flow_form']); });
config(['services.workflow.url' => 'http://wf.test']);
$fakeWf = function (int $startStatus, $state, int $stateStatus = 200) {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake([
        'wf.test/api/v1/approval-runtime/readiness*' => Http::response(['ready' => true, 'reason' => null]),
        'wf.test/api/v1/approval-runtime/start' => Http::response($startStatus === 201 ? ['instance' => ['id' => 77, 'status' => 'running']] : ['message' => 'boom'], $startStatus),
        'wf.test/api/v1/approval-runtime/instance-state*' => Http::response($state, $stateStatus),
    ]);
};
$st = fn (string $hex) => [$tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $hex)->value('status')), $mongo->findOneById('company_1', 'form_instances', $hex)['status']];
$fakeWf(500, ['status' => null, 'instance_id' => 0, 'initiator_id' => 0]);
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 'flow-fail'], [], 0);
ok(($r['approval']['reverted_to_draft'] ?? null) === true && $st($r['mongo_instance_id']) === ['draft', 'draft'], '启流 500 且确认没有审批实例：单据退回草稿', [$r['approval'], $st($r['mongo_instance_id'])]);
$failedId = $r['mongo_instance_id'];
$fakeWf(201, ['status' => null, 'instance_id' => 0, 'initiator_id' => 0]);   // 提交前审批那边还没有这张单的任何实例
$d = $svc()->getInstanceDetail(CID, $def2, $failedId);
$r2 = $svc()->updateInstance(CID, $def2, $failedId, null, null, 'submit', SYS, null, UID, null);   // 前端总是带 X-System-Id
ok(($r2['approval']['ok'] ?? false) === true && $st($failedId) === ['submitted', 'submitted'], '退回草稿的单子再提交：重新启流成功', [$r2['approval'] ?? null, $st($failedId)]);
$fakeWf(500, ['status' => 'running', 'instance_id' => 5]);
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 'flow-timeout'], [], 0);
ok(($r['approval']['reverted_to_draft'] ?? null) === false && $st($r['mongo_instance_id']) === ['submitted', 'submitted'], '启流报错但审批那边其实已有在办实例：不退草稿', $r['approval']);
$fakeWf(500, [], 500);
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 'flow-unknown'], [], 0);
ok(($r['approval']['reverted_to_draft'] ?? null) === false && $st($r['mongo_instance_id']) === ['submitted', 'submitted'], '审批服务问不到：保持原状', $r['approval']);
$unknownId = $r['mongo_instance_id'];
$fakeWf(201, ['status' => null]);
$r = $svc()->store(CID, UID, $def2, 'submit', ['title' => 'flow-ok'], [], 0);
ok(($r['approval']['ok'] ?? false) === true && ! array_key_exists('reverted_to_draft', $r['approval']) && $st($r['mongo_instance_id']) === ['submitted', 'submitted'], '启流成功：照旧');
// 对账第 3 类：已提交却没有审批实例的流程单，默认只报告
$tenant(fn ($c) => $c->table('form_instances_index')->where('mongo_instance_id', $unknownId)->update(['updated_at' => now()->subHour()]));
$fakeWf(500, ['status' => null, 'instance_id' => 0]);
Artisan::call('jdy2:forms-reconcile', ['companyId' => CID, '--apply' => true]);
ok($st($unknownId) === ['submitted', 'submitted'] && str_contains(Artisan::output(), '仅报告'), '对账第 3 类：--apply 也只报告');
Artisan::call('jdy2:forms-reconcile', ['companyId' => CID, '--apply' => true, '--revert-unstarted' => true]);
ok($st($unknownId) === ['draft', 'draft'], '加 --revert-unstarted：退回草稿');

echo "[e2e] 给网关的两个内部入口（Z-018、Z-022）\n";
$p = $svc()->jdy2ApprovalStartPayload(CID, SYS, COL, $mid);
ok($p['created_by'] === UID && $p['status'] === 'draft' && $p['definition_id'] === $def2 && $p['form_data']['title'] === 'e2' && count($p['form_data']['items'] ?? []) === 2 && isset($p['field_map']['codes']), '审批数据按库里的真实数据组装', $p);
$threw = false; try { $svc()->jdy2ApprovalStartPayload(CID, SYS, 10, $mid); } catch (\RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw === 'instance not found', '栏目对不上：instance not found');
$scopes = $app->make(App\Jdy2\DefinitionScopeResolver::class);
ok($scopes->resolve(CID, 0, $defOther) === ['system_id' => SYS, 'column_id' => 10] && $scopes->resolve(CID, 0, 999999) === null, 'definition-scope：查到真实归属 / 查不到返回 null');
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$call = function (string $method, string $uri, array $headers, array $params = []) use ($kernel) {
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    foreach ($headers as $k => $v) { $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v; }
    return $kernel->handle($method === 'GET' ? Illuminate\Http\Request::create($uri, 'GET', $params, [], [], $server) : Illuminate\Http\Request::create($uri, $method, [], [], [], $server, json_encode($params)));
};
$r = $call('GET', '/api/v1/internal/jdy2/forms/definition-scope', ['X-Company-Id' => 1], ['definition_id' => $defOther]);
ok($r->getStatusCode() === 200 && json_decode($r->getContent(), true) === ['system_id' => SYS, 'column_id' => 10], 'HTTP：definition-scope 200');
$r = $call('GET', '/api/v1/internal/jdy2/forms/approval-payload', ['X-Company-Id' => 1], ['system_id' => SYS, 'column_id' => COL, 'mongo_instance_id' => $mid]);
ok($r->getStatusCode() === 200 && json_decode($r->getContent(), true)['created_by'] === UID, 'HTTP：approval-payload 200');
// Z-018 第二层：拿栏目 10 的权限头去读栏目 9 的数据
$acc = ['X-Company-Id' => 1, 'X-User-Id' => UID, 'X-Form-Access-Enforce' => '1', 'X-Form-Can-Read' => '1', 'X-Form-Can-Create' => '1', 'X-Form-Can-Mutate' => '1', 'X-Form-Created-By-In' => '*'];
$r = $call('GET', '/api/v1/forms/instances/detail', $acc, ['definition_id' => $def2, 'mongo_instance_id' => $mid, 'system_id' => SYS, 'column_id' => 10]);
ok($r->getStatusCode() === 403, 'HTTP：权限按栏目 10 算、数据在栏目 9 → 403', $r->getContent());
$r = $call('GET', '/api/v1/forms/instances/detail', $acc, ['definition_id' => $def2, 'mongo_instance_id' => $mid]);
ok($r->getStatusCode() === 403, 'HTTP：带权限头但不带栏目 → 403');
$r = $call('GET', '/api/v1/forms/instances/detail', $acc, ['definition_id' => $def2, 'mongo_instance_id' => $mid, 'system_id' => SYS, 'column_id' => COL]);
ok($r->getStatusCode() === 200 && json_decode($r->getContent(), true)['root_values']['title'] === 'e2', 'HTTP：栏目一致 → 200');
$r = $call('POST', '/api/v1/forms/instances/query', $acc, ['definition_id' => $def2, 'system_id' => SYS, 'column_id' => 10]);
ok($r->getStatusCode() === 403, 'HTTP：query 接口同样 403');

echo "[e2e] 定义保存的基线校验（Z-117）、公开建单防重复（Z-114）经 HTTP\n";
$h = ['X-Company-Id' => 1, 'X-User-Id' => UID];
$r = $call('POST', '/api/v1/forms/designer/definitions', $h, ['system_id' => SYS, 'column_id' => COL, 'schema' => $schemaFor(), 'base_definition_id' => $def1]);
ok($r->getStatusCode() === 409 && json_decode($r->getContent(), true)['latest_definition_id'] === $def2, '基于旧版保存 → 409，带回最新 id', $r->getContent());
$r = $call('POST', '/api/v1/forms/designer/definitions', $h, ['system_id' => SYS, 'column_id' => COL, 'schema' => $schemaFor(), 'base_definition_id' => $def2]);
$def3 = json_decode($r->getContent(), true)['id'] ?? 0;
ok($r->getStatusCode() < 300 && $def3 > $def2, '基于最新版保存 → 成功', $r->getContent());
$r = $call('POST', '/api/v1/forms/designer/definitions', $h, ['system_id' => SYS, 'column_id' => COL, 'schema' => $schemaFor()]);
ok($r->getStatusCode() < 300, '不带 base_definition_id → 和原来一样');
(require $base.'/database/migrations/2026_12_04_000001_create_docgen_idempotency_table.php')->up();
$fakeWf(201, ['status' => null]);
$body = ['definition_id' => $def3, 'submit_mode' => 'draft', 'root_values' => ['title' => 'idem']];
$n0 = $tenant(fn ($c) => $c->table('form_instances_index')->count());
$a = $call('POST', '/api/v1/forms/instances', $h + ['Idempotency-Key' => 'e2e-key-000001'], $body);
$b = $call('POST', '/api/v1/forms/instances', $h + ['Idempotency-Key' => 'e2e-key-000001'], $body);
$ja = json_decode($a->getContent(), true); $jb = json_decode($b->getContent(), true);
ok($a->getStatusCode() === 201 && $b->getStatusCode() === 200 && $ja['mongo_instance_id'] === $jb['mongo_instance_id'] && ($jb['replayed'] ?? false) === true, '同键提交两次：同一个实例', [$a->getStatusCode(), $b->getStatusCode(), $jb]);
ok($tenant(fn ($c) => $c->table('form_instances_index')->count()) === $n0 + 1, '库里只多了一条');
done();
