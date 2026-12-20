<?php
require __DIR__.'/e2e-lib.php';
$base = $argv[1];
$app = bootE2e($base);
use Illuminate\Support\Facades\{DB, Schema};
use App\Domain\Workflow\ApprovalFlowService;
use App\Domain\Workflow\Runtime\{ApprovalRuntimeService, ApprovalRuntimeSchema};
use App\Services\Tenant\TenantConnectionManager;
use App\Jdy2\{RuntimeGuard, NamedLock};

const CID = 2; const SYS = 7; const COL = 9; const UID = 3;
$T = TenantConnectionManager::MYSQL_CONNECTION;
$tenant = function (callable $fn) use ($app, $T) { $app->make(TenantConnectionManager::class)->configureMysql(CID); try { return $fn(DB::connection($T)); } finally { DB::purge($T); } };
$runtime = fn () => $app->make(ApprovalRuntimeService::class);

// ---- 子进程：到点同时对同一张单启流 ----
if (($argv[2] ?? '') === 'child') {
    usleep(max(0, (int) (((float) $argv[4]) * 1e6 - microtime(true) * 1e6)));
    try { $r = $runtime()->start(CID, UID, SYS, COL, $argv[3], ['amount' => 1], [], 0); echo json_encode(['id' => $r['instance']['id'] ?? null]); }
    catch (\Throwable $e) { echo json_encode(['err' => $e->getMessage()]); }
    exit(0);
}
if (($argv[2] ?? '') === 'hold') {   // 占住启流锁几秒
    $app->make(TenantConnectionManager::class)->configureMysql(CID);
    RuntimeGuard::lockStart($T, SYS, $argv[3]); echo "held\n"; sleep((int) $argv[4]); RuntimeGuard::releaseLocks($T); exit(0);
}

DB::statement('DROP DATABASE IF EXISTS company_2'); DB::statement('CREATE DATABASE company_2');

echo "[wf-e2e] 建表前核对应用存在（Z-087）\n";
$tenant(function ($c) { Schema::connection($c->getName())->create('system_apps', function ($t) { $t->id(); $t->string('name')->nullable(); }); $c->table('system_apps')->insert(['id' => SYS, 'name' => 'app']); });
$threw = false; try { $runtime()->instanceStateByForm(CID, 424242, str_repeat('a', 24)); } catch (\InvalidArgumentException $e) { $threw = $e->getMessage(); }
ok($threw === 'system_id not found', '不存在的 system_id：拒绝', $threw);
ok($tenant(fn ($c) => ! Schema::connection($c->getName())->hasTable(ApprovalRuntimeSchema::instancesTable(424242))), '没有为它建运行时表');
$s = $runtime()->instanceStateByForm(CID, SYS, str_repeat('a', 24));
ok($s['status'] === null && $tenant(fn ($c) => Schema::connection($c->getName())->hasTable(ApprovalRuntimeSchema::instancesTable(SYS))), '存在的应用：照常建表、返回状态');

echo "[wf-e2e] 模板保存 / 新增版本（Z-186）\n";
$flows = $app->make(ApprovalFlowService::class);
$flow = ['nodes' => [['id' => 'start', 'type' => 'start'], ['id' => 'a1', 'type' => 'approval', 'name' => '审批', 'approver' => ['mode' => 'member', 'members' => [['user_id' => 5]], 'strategy' => 'all']]]];
$v1 = $flows->save(CID, UID, SYS, COL, $flow);
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$post = function (string $uri, array $body) use ($kernel) {
    return $kernel->handle(Illuminate\Http\Request::create($uri, 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_COMPANY_ID' => CID, 'HTTP_X_USER_ID' => UID], json_encode($body)));
};
$r = $post('/api/v1/approval-flows', ['system_id' => SYS, 'column_id' => COL, 'id' => $v1['id'], 'flow' => $flow, 'expected_updated_at' => '2020-01-01 00:00:00']);
ok($r->getStatusCode() === 409 && json_decode($r->getContent(), true)['code'] === 'APPROVAL_FLOW_STALE', '基于旧读数保存 → 409', $r->getContent());
$r = $post('/api/v1/approval-flows', ['system_id' => SYS, 'column_id' => COL, 'flow' => $flow, 'expected_updated_at' => '2020-01-01 00:00:00']);
ok($r->getStatusCode() === 409, '不指定 id（存到设计中版本）同样校验 → 409');
$r = $post('/api/v1/approval-flows', ['system_id' => SYS, 'column_id' => COL, 'id' => $v1['id'], 'flow' => $flow, 'expected_updated_at' => $v1['updated_at']]);
ok($r->getStatusCode() === 200, '读数一致 → 保存成功', $r->getContent());
$r = $post('/api/v1/approval-flows', ['system_id' => SYS, 'column_id' => COL, 'flow' => $flow]);
ok($r->getStatusCode() === 200, '不带 expected_updated_at → 和原来一样');
$r = $post('/api/v1/approval-flows/versions', ['system_id' => SYS, 'column_id' => COL]);
ok($r->getStatusCode() < 300 && json_decode($r->getContent(), true)['version'] === 2, '新增版本 → version 2', $r->getContent());
ok(NamedLock::acquire('jdy2:smoke:x', 1) && (NamedLock::release('jdy2:smoke:x') ?? true), 'MySQL 命名锁可用');
ok(strlen(NamedLock::name('jdy2:afsave', '1', '2', '3')) <= 64, '锁名不超过 64 字符');

echo "[wf-e2e] 同一张单并发启流只会有一条在办（Z-087 / Z-114）\n";
$flows->enable(CID, UID, SYS, $v1['id']);
$fid = str_repeat('d', 24);
$go = microtime(true) + 1.5; $procs = [];
for ($i = 0; $i < 8; $i++) { $procs[] = popen('php '.escapeshellarg(__FILE__).' '.escapeshellarg($base)." child $fid $go 2>/dev/null", 'r'); }
$res = [];
foreach ($procs as $p) { $raw = stream_get_contents($p); pclose($p); $res[] = json_decode(substr($raw, (int) strrpos($raw, '{')), true) ?: ['err' => 'bad output '.substr($raw, -200)]; }
$errs = array_values(array_filter($res, fn ($x) => isset($x['err'])));
$ids = array_values(array_unique(array_filter(array_column($res, 'id'))));
ok($errs === [], '8 个并发启流请求都没有报错', array_slice($errs, 0, 2));
ok(count($ids) === 1, '8 个请求拿到的是同一个审批实例', $ids);
$running = $tenant(fn ($c) => $c->table(ApprovalRuntimeSchema::instancesTable(SYS))->where('form_instance_id', $fid)->where('status', 'running')->count());
ok($running === 1, '库里只有一条在办实例', $running);
ok($tenant(fn ($c) => $c->table(ApprovalRuntimeSchema::tasksTable(SYS))->count()) === 1, '只生成了一条待办');

echo "[wf-e2e] 锁被占着且等不到 → 明确失败，不另起一条\n";
config(['jdy2_audit.start_lock_wait_seconds' => 1]);
$fid2 = str_repeat('e', 24);
$holder = popen('php '.escapeshellarg(__FILE__).' '.escapeshellarg($base)." hold $fid2 4 2>/dev/null", 'r'); fgets($holder);
$threw = false; try { $runtime()->start(CID, UID, SYS, COL, $fid2, [], [], 0); } catch (\RuntimeException $e) { $threw = $e->getMessage(); }
ok(is_string($threw) && str_contains($threw, 'already in progress'), '等不到锁：抛出「正在启流」', $threw);
ok($tenant(fn ($c) => $c->table(ApprovalRuntimeSchema::instancesTable(SYS))->where('form_instance_id', $fid2)->count()) === 0, '没有建出实例');
pclose($holder);
$r = $runtime()->start(CID, UID, SYS, COL, $fid2, [], [], 0);
ok(isset($r['instance']['id']), '锁释放后可以正常启流');
$r2 = $runtime()->start(CID, UID, SYS, COL, $fid2, [], [], 0);
ok(($r2['instance']['id'] ?? 0) === $r['instance']['id'], '同一进程再启一次：返回已有实例（锁用完已释放，不会自己卡自己）');
done();
