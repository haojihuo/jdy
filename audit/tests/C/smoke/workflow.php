<?php
require __DIR__.'/lib.php';
$app = boot($argv[1]);
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Http\Middleware\{Jdy2InternalCallerGuard, Jdy2ApprovalFlowSaveGuard, Jdy2ApprovalListGuard};
use App\Jdy2\RuntimeGuard;

echo "[workflow] 路由上的中间件\n";
foreach ([['POST', 'api/v1/approval-flows'], ['POST', 'api/v1/approval-flows/versions']] as [$m, $u]) {
    ok(in_array(Jdy2ApprovalFlowSaveGuard::class, routeMiddleware($app, $m, $u), true), "$m $u 有 FlowSaveGuard");
}
ok(! in_array(Jdy2ApprovalFlowSaveGuard::class, routeMiddleware($app, 'GET', 'api/v1/approval-flows'), true), 'GET approval-flows 没有 FlowSaveGuard');
foreach (['api/v1/approval-runtime/tasks/mine', 'api/v1/approval-runtime/tasks/mine/count', 'api/v1/approval-runtime/instances/mine'] as $u) {
    ok(in_array(Jdy2ApprovalListGuard::class, routeMiddleware($app, 'GET', $u), true), "GET $u 有 ListGuard");
}
ok(in_array(Jdy2InternalCallerGuard::class, routeMiddleware($app, 'POST', 'api/v1/approval-runtime/start'), true), 'start 有 CallerGuard');

echo "[workflow] CallerGuard 经 HTTP 内核\n";
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$call = function (string $method, string $uri, array $headers = []) use ($kernel) {
    $server = ['HTTP_ACCEPT' => 'application/json'];
    foreach ($headers as $k => $v) { $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v; }
    return $kernel->handle(Request::create($uri, $method, [], [], [], $server));
};
config(['jdy2_audit.internal_token' => 'smoke-token-not-a-secret', 'jdy2_audit.internal_token_enforce' => false]);
$r = $call('GET', '/api/v1/approval-runtime/tasks/mine');
ok($r->getStatusCode() !== 401, '开关关：不拒绝', $r->getStatusCode());
config(['jdy2_audit.internal_token_enforce' => true]);
$r = $call('GET', '/api/v1/approval-runtime/tasks/mine'); ok($r->getStatusCode() === 401, '开关开、没口令：401', [$r->getStatusCode(), substr($r->getContent(),0,300)]);
$r = $call('GET', '/api/v1/approval-runtime/tasks/mine', ['X-Internal-Service-Token' => 'smoke-token-not-a-secret']);
ok($r->getStatusCode() !== 401, '开关开、口令对：放行', $r->getStatusCode());
config(['jdy2_audit.internal_token' => '']);
ok($call('GET', '/api/v1/approval-runtime/tasks/mine', ['X-Internal-Service-Token' => ''])->getStatusCode() === 401, '开关开、口令没配：拒绝');
config(['jdy2_audit.internal_token_enforce' => false]);

echo "[workflow] ListGuard\n";
$g = new Jdy2ApprovalListGuard;
$items = []; for ($i = 1; $i <= 45; $i++) { $items[] = ['id' => $i, 'form_data' => ['x' => str_repeat('y', 10)]]; }
$next = fn ($req) => response()->json(['items' => $items]);
$mk = fn (array $q) => Request::create('/api/v1/approval-runtime/tasks/mine', 'GET', $q);
$d = $g->handle($mk(['system_id' => 1]), $next)->getData(true);
ok(count($d['items']) === 45 && ! isset($d['pagination']) && isset($d['items'][0]['form_data']), '不带新参数：原样返回');
$d = $g->handle($mk(['system_id' => 1, 'page' => 2, 'per_page' => 20]), $next)->getData(true);
ok(count($d['items']) === 20 && $d['items'][0]['id'] === 21 && $d['pagination'] == ['total' => 45, 'page' => 2, 'per_page' => 20, 'last_page' => 3], '分页：第 2 页 20 条', $d['pagination'] ?? null);
$d = $g->handle($mk(['system_id' => 1, 'page' => 3, 'per_page' => 20, 'omit_form_data' => 1]), $next)->getData(true);
ok(count($d['items']) === 5 && ! isset($d['items'][0]['form_data']), '末页 5 条且去掉 form_data');
$r = $g->handle($mk(['system_ids' => implode(',', range(1, 201))]), $next);
ok($r->getStatusCode() === 422, 'system_ids 201 个：422');
$r = $g->handle($mk(['system_ids' => implode(',', range(1, 200))]), $next);
ok($r->getStatusCode() === 200, 'system_ids 200 个：放行');
$r = $g->handle($mk(['system_ids' => range(1, 300)]), $next);
ok($r->getStatusCode() === 422, 'system_ids 数组形式 300 个：422');
$r = $g->handle($mk(['system_id' => 1, 'page' => 1]), fn ($req) => response()->json(['count' => 3]));
ok($r->getData(true) == ['count' => 3], '没有 items 的响应（count 接口）：不动');

echo "[workflow] RuntimeGuard（sqlite）\n";
$conn = DB::getDefaultConnection();
$threw = false; try { RuntimeGuard::assertSystemExists($conn, 12345); } catch (\InvalidArgumentException) { $threw = true; }
ok(! $threw, '租户库里没有 system_apps 表：不拦（只记日志）');
Schema::create('system_apps', function ($t) { $t->id(); $t->string('name')->nullable(); });
DB::table('system_apps')->insert(['id' => 7, 'name' => 'x']);
$threw = false; try { RuntimeGuard::assertSystemExists($conn, 7); } catch (\InvalidArgumentException) { $threw = true; }
ok(! $threw, '应用存在：通过');
$threw = false; try { RuntimeGuard::assertSystemExists($conn, 12345); } catch (\InvalidArgumentException $e) { $threw = $e->getMessage(); }
ok($threw === 'system_id not found', '应用不存在：拒绝，不建表', $threw);
Schema::create(App\Domain\Workflow\Runtime\ApprovalRuntimeSchema::instancesTable(12345), function ($t) { $t->id(); });
$threw = false; try { RuntimeGuard::assertSystemExists($conn, 12345); } catch (\InvalidArgumentException) { $threw = true; }
ok(! $threw, '运行时表已存在：不再查');
$threw = false; try { RuntimeGuard::lockStart($conn, 7, str_repeat('a', 24)); RuntimeGuard::releaseLocks($conn); } catch (\Throwable $e) { $threw = $e->getMessage(); }
ok($threw === false, '锁机制不可用（sqlite 没有 GET_LOCK）：不拦启流', $threw);
ok($app->make(App\Domain\Workflow\Runtime\ApprovalRuntimeService::class) instanceof App\Domain\Workflow\Runtime\ApprovalRuntimeService, 'ApprovalRuntimeService 可实例化');
ok($app->make(Jdy2ApprovalFlowSaveGuard::class) instanceof Jdy2ApprovalFlowSaveGuard, 'FlowSaveGuard 可实例化');
// FlowSaveGuard：缺参数直接放行；锁不可用也放行
$fg = $app->make(Jdy2ApprovalFlowSaveGuard::class);
$r = $fg->handle(Request::create('/api/v1/approval-flows', 'POST', ['system_id' => 1]), fn ($q) => response()->json(['ok' => 1]));
ok($r->getStatusCode() === 200, 'FlowSaveGuard 缺参数：交给控制器');
$req = Request::create('/api/v1/approval-flows', 'POST', ['system_id' => 1, 'column_id' => 2, 'expected_updated_at' => 'not a date !!']);
$req->headers->set('X-Company-Id', 1);
$r = $fg->handle($req, fn ($q) => response()->json(['ok' => 1]));
ok($r->getStatusCode() === 422, 'FlowSaveGuard expected_updated_at 非法：422', $r->getStatusCode());
done();
