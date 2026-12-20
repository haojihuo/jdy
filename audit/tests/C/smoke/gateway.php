<?php
require __DIR__.'/lib.php';
$app = boot($argv[1]);
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Http\Middleware\{Jdy2FormsInstanceScope, Jdy2FormsDesignerSourceGuard, Jdy2ApprovalFlowGuard, Jdy2ApprovalStartGuard};

config(['atomic.mode' => 'remote', 'atomic.forms_url' => 'http://forms.test', 'atomic.workflow_url' => 'http://workflow.test', 'atomic.company_url' => 'http://company.test']);

echo "[gateway] 路由上的中间件（应排在登录中间件之后）\n";
$check = function (string $m, string $u, string $cls) use ($app) {
    $mw = routeMiddleware($app, $m, $u);
    $pos = array_search($cls, $mw, true);
    $auth = false;
    foreach ($mw as $i => $x) { if (is_string($x) && str_contains($x, 'AuthenticateWithUsersServiceToken')) { $auth = $i; } }
    ok($pos !== false && $auth !== false && $pos > $auth, "$m $u → ".class_basename($cls), $mw);
};
foreach ([['POST', 'api/v1/forms/instances'], ['PATCH', 'api/v1/forms/instances'], ['DELETE', 'api/v1/forms/instances'], ['GET', 'api/v1/forms/instances'],
    ['POST', 'api/v1/forms/instances/query'], ['GET', 'api/v1/forms/instances/detail'], ['GET', 'api/v1/forms/instances/subform-lines'],
    ['POST', 'api/v1/forms/instances/subform-lines'], ['PATCH', 'api/v1/forms/instances/subform-lines'], ['DELETE', 'api/v1/forms/instances/subform-lines']] as [$m, $u]) {
    $check($m, $u, Jdy2FormsInstanceScope::class);
}
$check('GET', 'api/v1/forms/designer/data-sources', Jdy2FormsDesignerSourceGuard::class);
$check('GET', 'api/v1/forms/designer/data-sources/display-fields', Jdy2FormsDesignerSourceGuard::class);
foreach ([['GET', 'api/v1/approval-flows'], ['GET', 'api/v1/approval-flows/current'], ['POST', 'api/v1/approval-flows'], ['POST', 'api/v1/approval-flows/versions'],
    ['POST', 'api/v1/approval-flows/{id}/enable'], ['GET', 'api/v1/approval-flows/{id}'], ['DELETE', 'api/v1/approval-flows/{id}']] as [$m, $u]) {
    $check($m, $u, Jdy2ApprovalFlowGuard::class);
}
$check('POST', 'api/v1/approval-runtime/start', Jdy2ApprovalStartGuard::class);
ok(! in_array(Jdy2ApprovalStartGuard::class, routeMiddleware($app, 'GET', 'api/v1/approval-runtime/tasks/mine'), true), 'tasks/mine 没有 StartGuard');
ok(! in_array(Jdy2FormsInstanceScope::class, routeMiddleware($app, 'POST', 'api/v1/forms/designer/definitions'), true), 'designer/definitions 没有 InstanceScope');

$authed = function (Request $r, int $company = 1, int $user = 3): Request { $r->attributes->set('company_id', $company); $r->attributes->set('user_id', $user); return $r; };
$json = fn (string $method, string $uri, array $body, array $query = []) => Request::create($uri.($query ? '?'.http_build_query($query) : ''), $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
$seen = null;
$next = function ($req) use (&$seen) { $seen = $req->all(); return response()->json(['passed' => true]); };

echo "[gateway] Z-018 InstanceScope\n";
$fakeScope = function (int $status = 200, array $body = ['system_id' => 7, 'column_id' => 9]) {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(['forms.test/api/v1/internal/jdy2/forms/definition-scope*' => Http::response($body, $status)]);
    Illuminate\Support\Facades\Cache::flush();
};
$mw = new Jdy2FormsInstanceScope;
$fakeScope();
$mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5])), $next);
ok(($seen['system_id'] ?? 0) === 7 && ($seen['column_id'] ?? 0) === 9, 'GET 不带栏目：补上真实栏目', $seen);
$fakeScope();
$mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5, 'system_id' => 1, 'column_id' => 2])), $next);
ok($seen['system_id'] === 7 && $seen['column_id'] === 9, 'GET 带了别的栏目：改成真实栏目', $seen);
$fakeScope();
$mw->handle($authed($json('POST', '/api/v1/forms/instances/query', ['definition_id' => 5, 'system_id' => 1, 'column_id' => 2])), $next);
ok($seen['system_id'] === 7 && $seen['column_id'] === 9, 'POST JSON 带了别的栏目：改成真实栏目', $seen);
$fakeScope();
$mw->handle($authed($json('PATCH', '/api/v1/forms/instances', ['definition_id' => 5, 'root_values' => ['a' => 1]], ['system_id' => 1, 'column_id' => 2])), $next);
ok($seen['system_id'] === 7 && $seen['column_id'] === 9 && $seen['root_values'] == ['a' => 1], 'JSON 体 + 查询串里夹带栏目：以真实栏目为准', $seen);
$fakeScope();
$mw->handle($authed(Request::create('/api/v1/forms/instances?definition_id=5&mongo_instance_id='.str_repeat('a', 24).'&system_id=1&column_id=2', 'DELETE')), $next);
ok($seen['system_id'] === 7 && $seen['column_id'] === 9, 'DELETE（参数在查询串）：改成真实栏目', $seen);
// 控制器里 validate() 读到的也必须是真实值
$fakeScope();
$req = $authed(Request::create('/api/v1/forms/instances?definition_id=5&system_id=1&column_id=2', 'DELETE'));
$mw->handle($req, function ($r) use (&$seen) { $seen = $r->validate(['definition_id' => 'required|integer', 'system_id' => 'sometimes|integer|min:1', 'column_id' => 'sometimes|integer|min:1']); return response()->json([]); });
ok($seen['system_id'] === 7 && $seen['column_id'] === 9, '控制器 validate() 拿到的是真实栏目', $seen);
$rec = Http::recorded();
ok(count($rec) === 1 && $rec[0][0]->hasHeader('X-Company-Id', '1') && $rec[0][0]->hasHeader('X-User-Id', '3'), '问 forms-service 时企业号 / 用户号取自登录状态');
$fakeScope(404, ['message' => 'definition_id not found']);
$r = $mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5])), $next);
ok($r->getStatusCode() === 422, '定义不存在：422', $r->getStatusCode());
$fakeScope(404, ['message' => 'The route could not be found.']);
$r = $mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5])), $next);
ok($r->getStatusCode() === 502, 'forms-service 没有这个内部入口（overlay 没叠上）：502 拒绝，不放行', $r->getStatusCode());
$fakeScope(500, []);
$r = $mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5])), $next);
ok($r->getStatusCode() === 502, 'forms-service 出错：502 拒绝，不放行');
$fakeScope();
$mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5])), $next);
$mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5])), $next);
ok(count(Http::recorded()) === 1, '同一个定义第二次走缓存，不再问');
$mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 5]), 2), $next);
ok(count(Http::recorded()) === 2, '缓存按企业隔离');
config(['atomic.jdy2_forms_scope_guard' => false]);
$mw->handle($authed(Request::create('/api/v1/forms/instances', 'GET', ['definition_id' => 6, 'column_id' => 2])), $next);
ok($seen['column_id'] == 2, '应急开关 off：回到原来的行为');
config(['atomic.jdy2_forms_scope_guard' => true]);

echo "[gateway] Z-021 ApprovalFlowGuard / Z-080 数据源\n";
$fakeCompany = function (array $accessible, array $designable, string $maintain = 'edit') {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake([
        'company.test/api/v1/system-apps/accessible' => Http::response(array_map(fn ($i) => ['id' => $i], $accessible)),
        'company.test/api/v1/system-apps/designable' => Http::response(['items' => array_map(fn ($i) => ['id' => $i], $designable)]),
        'company.test/api/v1/form-designer/maintain-access' => Http::response(['access' => $maintain]),
        'forms.test/api/v1/internal/jdy2/forms/definition-scope*' => Http::response(['system_id' => 7, 'column_id' => 9]),
    ]);
    Illuminate\Support\Facades\Cache::flush();
};
$flow = new Jdy2ApprovalFlowGuard;
$fakeCompany([7], []);
ok($flow->handle($authed(Request::create('/api/v1/approval-flows', 'GET', ['system_id' => 7, 'column_id' => 9])), $next)->getStatusCode() === 200, '读：可访问该应用 → 放行');
ok($flow->handle($authed(Request::create('/api/v1/approval-flows', 'GET', ['system_id' => 8, 'column_id' => 9])), $next)->getStatusCode() === 403, '读：不可访问 → 403');
ok($flow->handle($authed($json('POST', '/api/v1/approval-flows', ['system_id' => 7, 'column_id' => 9, 'flow' => ['nodes' => []]])), $next)->getStatusCode() === 403, '写：普通成员（不可搭建）→ 403');
$fakeCompany([], [7], 'view');
ok($flow->handle($authed($json('POST', '/api/v1/approval-flows', ['system_id' => 7, 'column_id' => 9])), $next)->getStatusCode() === 403, '写：没有设计器维护权限 → 403');
$fakeCompany([], [7]);
ok($flow->handle($authed($json('POST', '/api/v1/approval-flows', ['system_id' => 7, 'column_id' => 9])), $next)->getStatusCode() === 200, '写：有维护权限且可搭建 → 放行');
ok($flow->handle($authed(Request::create('/api/v1/approval-flows/3?system_id=7', 'DELETE')), $next)->getStatusCode() === 200, '删：可搭建 → 放行');
ok($flow->handle($authed(Request::create('/api/v1/approval-flows/3?system_id=8', 'DELETE')), $next)->getStatusCode() === 403, '删：别的应用 → 403');
ok($flow->handle($authed(Request::create('/api/v1/approval-flows', 'GET', ['system_id' => 7, 'column_id' => 9])), $next)->getStatusCode() === 200, '读：可搭建也算有访问权');
Http::swap(new Illuminate\Http\Client\Factory);
Http::fake(['*' => Http::response([], 500)]);
ok($flow->handle($authed(Request::create('/api/v1/approval-flows', 'GET', ['system_id' => 7, 'column_id' => 9])), $next)->getStatusCode() === 502, 'company-service 问不到：502，不放行');
$src = new Jdy2FormsDesignerSourceGuard;
$fakeCompany([7], []);
ok($src->handle($authed(Request::create('/api/v1/forms/designer/data-sources', 'GET', ['system_id' => 7])), $next)->getStatusCode() === 200, '数据源：有应用访问权 → 放行');
ok($src->handle($authed(Request::create('/api/v1/forms/designer/data-sources', 'GET', ['system_id' => 8])), $next)->getStatusCode() === 403, '数据源：无权 → 403');
ok($src->handle($authed(Request::create('/api/v1/forms/designer/data-sources/display-fields', 'GET', ['definition_id' => 5, 'system_id' => 8])), $next)->getStatusCode() === 200, '显示字段按 definition 查：以定义所属应用(7)为准 → 放行');
$fakeCompany([8], []);
ok($src->handle($authed(Request::create('/api/v1/forms/designer/data-sources/display-fields', 'GET', ['definition_id' => 5, 'system_id' => 8])), $next)->getStatusCode() === 403, '显示字段：谎报 system_id=8，定义实属 7 → 403');

echo "[gateway] Z-022 StartGuard\n";
$fid = str_repeat('c', 24);
$fakeStart = function (array $payload, int $payloadStatus = 200, array $state = ['status' => null, 'instance_id' => 0], int $stateStatus = 200) {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake([
        'forms.test/api/v1/internal/jdy2/forms/approval-payload*' => Http::response($payload, $payloadStatus),
        'workflow.test/api/v1/approval-runtime/instance-state*' => Http::response($state, $stateStatus),
    ]);
};
$start = new Jdy2ApprovalStartGuard;
$real = ['definition_id' => 11, 'status' => 'submitted', 'created_by' => 3, 'form_data' => ['amount' => 100], 'field_map' => ['codes' => ['f1' => 'amount']]];
$forged = ['system_id' => 7, 'column_id' => 9, 'form_instance_id' => $fid, 'initiator_id' => 99, 'form_data' => ['amount' => 1], 'form_definition_id' => 555];
$downstream = fn ($req) => response()->json(['instance' => ['id' => 42, 'status' => 'running', 'form_data' => ['secret' => 1], 'tasks' => [1, 2]]], 201);
$fakeStart($real);
$r = $start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged, ['initiator_id' => 98])), function ($req) use (&$seen, $downstream) { $seen = $req->all(); return $downstream($req); });
ok($r->getStatusCode() === 201 && ! array_key_exists('initiator_id', $seen), '伪造的 initiator_id 被丢掉（JSON 体和查询串都清了）', $seen);
ok($seen['form_data'] == ['amount' => 100] && $seen['form_definition_id'] === 11 && $seen['field_map'] == ['codes' => ['f1' => 'amount']], 'form_data / field_map / definition 换成服务端的真实值', $seen);
ok($r->getData(true) == ['instance' => ['id' => 42, 'status' => 'running', 'form_instance_id' => $fid]], '响应只回 id 和状态', $r->getData(true));
$fakeStart(['created_by' => 4] + $real);
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream)->getStatusCode() === 403, '不是自己的单据 → 403');
$fakeStart(['status' => 'draft'] + $real);
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream)->getStatusCode() === 422, '单据还是草稿 → 422');
$fakeStart(['message' => 'instance not found'], 404);
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream)->getStatusCode() === 404, '单据不存在 → 404');
$fakeStart([], 500);
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream)->getStatusCode() === 502, '核对不了 → 502，不放行');
$fakeStart($real, 200, ['status' => 'approved', 'instance_id' => 5]);
$r = $start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream);
ok($r->getStatusCode() === 409 && ! isset($r->getData(true)['instance']['form_data']), '已办结的单据不能再起审批（堵住「起流→撤回→改数据」）→ 409', $r->getData(true));
$fakeStart($real, 200, ['status' => 'running', 'instance_id' => 5]);
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream)->getStatusCode() === 409, '已有在办审批 → 409，且不回详情');
$fakeStart($real, 200, [], 500);
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', $forged)), $downstream)->getStatusCode() === 502, '审批状态问不到 → 502，不放行');
ok($start->handle($authed($json('POST', '/api/v1/approval-runtime/start', ['system_id' => 7, 'column_id' => 9, 'form_instance_id' => 'abc'])), $downstream)->getStatusCode() === 422, 'form_instance_id 不是 24 位 → 422');

echo "[gateway] 控制器上的锚点补丁\n";
$src = file_get_contents($argv[1].'/app/Http/Controllers/Api/V1/FormsEngineController.php');
ok(substr_count($src, 'base_definition_id') === 4, 'FormsEngineController：base_definition_id 规则 + 转发');
ok(class_exists(App\Http\Controllers\Api\V1\FormsEngineController::class) && class_exists(App\Http\Controllers\Api\V1\ApprovalFlowEngineController::class) && class_exists(App\Http\Controllers\Api\V1\ApprovalRuntimeEngineController::class), '三个控制器可加载');
done();
