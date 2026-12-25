<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceMarketLicense;
use App\Http\Middleware\Jdy2ClosedSystemGate;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 系统关闭与删除（契约 product/60）：网关闸门、谁能关闭 / 恢复 / 删除、影响清单。4 号已关闭，6 号已删除，3 号在用。 */
class Jdy2SystemCloseGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer fake-token'];

    private string $level = 'super_admin';

    private array $designable = [3, 4];

    private string $maintain = 'edit';

    /** @var array<string, mixed>|int 名单；数字 = 回这个状态码 */
    private array|int $states = ['closed' => [4], 'gone' => [6]];

    /** 和线上一样先有 HTTP 内核再启动各 Provider，不然挂在 api 组上的中间件会被冲掉 */
    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->forget();
        config(['tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub', 'atomic.workflow_url' => 'http://workflow.stub', 'atomic.data_factory_url' => 'http://df.stub', 'atomic.crontab_url' => 'http://crontab.stub', 'jdy2_dataplane.datafactory_menu_guard' => 'off']);
        Http::fake(function (Request $r) {
            $u = $r->url();
            $path = (string) parse_url($u, PHP_URL_PATH);

            return match (true) {
                str_contains($u, 'users.stub') && str_ends_with($path, '/auth/me') => Http::response(['user_id' => 5, 'company_id' => 7, 'username' => 'u']),
                str_ends_with($path, '/system-apps/states') => is_int($this->states) ? Http::response([], $this->states) : Http::response($this->states),
                str_ends_with($path, '/system-apps/designable') => Http::response(array_map(static fn ($i) => ['id' => $i], str_contains($u, 'state=all') ? $this->designable : array_values(array_diff($this->designable, [4])))),
                str_ends_with($path, '/system-apps/accessible') => Http::response([['id' => 3], ['id' => 4]]),
                str_ends_with($path, '/admin-perm/effective') => Http::response(['permission_level' => $this->level, 'perm_keys' => ['systemManageEdit', 'dataFactoryEdit']]),
                str_ends_with($path, '/form-designer/maintain-access') => Http::response(['access' => $this->maintain]),
                str_ends_with($path, '/activity') => Http::response(['approvals' => ['count' => 2, 'items' => []], 'push_tasks' => ['count' => 1, 'items' => ['周报提醒']]]),
                str_ends_with($path, '/system-references') => Http::response(['count' => 1, 'items' => ['仓库 / 入库单']]),
                str_ends_with($path, '/system-flows') => Http::response([], 500),
                str_ends_with($path, '/definition-scope') => Http::response(['system_id' => 4, 'column_id' => 9]),
                str_ends_with($path, '/destroy') => Http::response(['id' => 4, 'deleted' => true, 'trash_id' => 1, 'deleted_form_column_ids' => [11]]),
                str_contains($u, 'crontab.stub') => Http::response(['ok' => true, 'disabled' => 1, 'unchanged' => 0, 'skipped' => 0]),
                default => Http::response(['ok' => true, 'id' => 4, 'closed_at' => '2026-12-24T09:00:00Z']),
            };
        });
    }

    private function forget(): void
    {
        Cache::flush();
        GatewayIdentity::flushMemo();
    }

    #[DataProvider('blocked')]
    public function test_closed_system_is_blocked(string $method, string $uri, array $body = [], array $headers = []): void
    {
        $this->json($method, $uri, $body, self::AUTH + $headers)->assertStatus(409)->assertJsonPath('code', 'SYSTEM_CLOSED')->assertJsonPath('data.system_id', 4);
    }

    public static function blocked(): array
    {
        return [
            '改名' => ['PUT', '/api/v1/system-apps/4', ['name' => 'x']],
            '栏目树' => ['GET', '/api/v1/system-apps/4/columns/tree'],
            '看板查询' => ['POST', '/api/v1/system-apps/4/columns/9/dashboard/runtime-query'],
            '填表链接' => ['GET', '/api/v1/system-apps/4/columns/9/form-shares'],
            '看单据' => ['GET', '/api/v1/forms/instances?system_id=4&column_id=9'],
            '只带表单编号' => ['POST', '/api/v1/forms/instances', ['definition_id' => 88, 'system_id' => 3]],
            '看设计' => ['GET', '/api/v1/forms/designer/definitions?system_id=4&column_id=9'],
            '发起审批' => ['POST', '/api/v1/approval-runtime/start', ['system_id' => 4]],
            '审批流程' => ['GET', '/api/v1/approval-flows?system_id=4'],
            '打印' => ['GET', '/api/v1/print-templates', [], ['X-System-Id' => '4']],
            '数据工厂看表' => ['GET', '/api/v1/data-factory/cube/apps/4/menus?app_id=4'],
        ];
    }

    /** 外面的人自己填上安装服务卸载时用的两个头，也改不了已关闭系统的发布范围 */
    private const FORGED = ['X-Service-Name' => 'installer-service', 'X-Jdy2-Undo-Systems' => '3,4', 'X-Installer-Undo-Token' => 'guess'];

    private const SCOPES = ['scopes' => [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]]];

    public function test_forged_undo_headers_still_409(): void
    {
        $u = '/api/v1/system-apps/4/columns/9/publish';
        $this->getJson($u, self::AUTH + self::FORGED)->assertStatus(409)->assertJsonPath('code', 'SYSTEM_CLOSED');
        $this->putJson($u, self::SCOPES, self::AUTH + self::FORGED)->assertStatus(409)->assertJsonPath('code', 'SYSTEM_CLOSED');
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/publish'));
    }

    /** 名单取不到时网关会放行：这时靠它不把外面填的头转给企业服务，企业服务照旧不许 */
    public function test_forged_undo_headers_are_not_forwarded_when_gate_opens(): void
    {
        $this->states = 503;
        $u = '/api/v1/system-apps/4/columns/9/publish';
        $this->getJson($u, self::AUTH + self::FORGED);
        $this->putJson($u, self::SCOPES, self::AUTH + self::FORGED);
        $sent = Http::recorded(static fn (Request $r): bool => str_contains($r->url(), '/columns/9/publish'));
        $this->assertGreaterThan(0, $sent->count(), '没转到企业服务，这条就没测到东西');
        foreach ($sent as [$r]) {
            $this->assertSame([], $r->header('X-Jdy2-Undo-Systems'), $r->method());
            $this->assertSame([], $r->header('X-Installer-Undo-Token'), $r->method());
            $this->assertNotSame(['installer-service'], $r->header('X-Service-Name'), $r->method());
        }
    }

    /** 不只这一个口：进了网关，这三个头就没有了；别的服务名不动 */
    public function test_forged_undo_headers_are_stripped_at_the_door(): void
    {
        $run = function (array $h, string $uri = '/api/v1/approval-runtime/tasks/mine'): array {
            $q = \Illuminate\Http\Request::create($uri);
            $q->headers->add($h);
            $this->app->make(Jdy2ClosedSystemGate::class)->handle($q, fn () => new \Illuminate\Http\Response);

            return array_map(static fn ($k) => $q->headers->get($k), array_keys(self::FORGED));
        };
        $this->assertSame([null, null, null], $run(self::FORGED));
        $this->assertSame([null, null, null], $run(['X-Service-Name' => ' Installer-Service '] + self::FORGED));
        $this->assertSame(['docgen-service', null, null], $run(['X-Service-Name' => 'docgen-service'] + self::FORGED));
    }

    public function test_deleted_system_and_open_system(): void
    {
        $this->getJson('/api/v1/system-apps/6/columns/tree', self::AUTH)->assertStatus(409)->assertJsonPath('code', 'SYSTEM_DELETED');
        $this->getJson('/api/v1/system-apps/3/columns/tree', self::AUTH)->assertOk();
        // 看一个系统的名字、跨系统待办不拦；页面顺手带的系统号不算
        $this->getJson('/api/v1/system-apps/4', self::AUTH)->assertOk()->assertJsonPath('closed_at', '2026-12-24T09:00:00Z');
        $this->assertNotSame(409, $this->getJson('/api/v1/approval-runtime/tasks/mine', self::AUTH + ['X-System-Id' => '4'])->getStatusCode());
    }

    /** 没有管理权限的员工也先看到「已关闭」，不是「没有权限」：页面要按这个提示 */
    public function test_ordinary_member_sees_closed_not_forbidden(): void
    {
        [$this->level, $this->designable, $this->maintain] = ['none', [], 'none'];
        foreach (['visible-tree', 'tree'] as $x) {
            $this->getJson('/api/v1/system-apps/4/columns/'.$x, self::AUTH)->assertStatus(409)->assertJsonPath('code', 'SYSTEM_CLOSED');
        }
    }

    public function test_gate_opens_when_list_unavailable_but_uses_last_known(): void
    {
        $this->states = 503;
        $this->getJson('/api/v1/system-apps/4/columns/visible-tree', self::AUTH)->assertOk();
        Cache::flush();
        $this->states = ['closed' => [4], 'gone' => []];
        $this->getJson('/api/v1/system-apps/4/columns/visible-tree', self::AUTH)->assertStatus(409);
        $this->states = 503;
        $this->travel(10)->seconds();
        $this->getJson('/api/v1/system-apps/4/columns/visible-tree', self::AUTH)->assertStatus(409);
    }

    public function test_runs_after_auth_and_right_after_market_gate(): void
    {
        $p = app('router')->middlewarePriority;
        $at = array_search(Jdy2ClosedSystemGate::class, $p, true);
        $this->assertSame($at - 1, array_search(EnforceMarketLicense::class, $p, true));
        $this->getJson('/api/v1/system-apps/4/columns/tree')->assertStatus(401);
    }

    public function test_list_defaults_to_active(): void
    {
        foreach (['' => 'active', '?state=closed' => 'closed', '?state=all' => 'all', '?state=zzz' => 'active'] as $q => $want) {
            $this->getJson('/api/v1/system-apps'.$q, self::AUTH)->assertOk();
            Http::assertSent(static fn (Request $r): bool => str_starts_with($r->url(), 'http://company.stub/api/v1/system-apps?') && str_contains($r->url(), 'state='.$want));
        }
    }

    public function test_config_page_can_filter_closed(): void
    {
        $this->assertSame([3], array_column($this->getJson('/api/v1/system-apps/designable', self::AUTH)->assertOk()->json(), 'id'));
        $this->getJson('/api/v1/system-apps/designable?state=closed&x=1', self::AUTH)->assertOk();
        Http::assertSent(static fn (Request $r): bool => $r->url() === 'http://company.stub/api/v1/system-apps/designable?state=closed');
    }

    public function test_close_and_reopen_need_build_scope_and_maintain(): void
    {
        $this->level = 'admin';
        $this->postJson('/api/v1/system-apps/3/close', [], self::AUTH)->assertOk();
        $this->postJson('/api/v1/system-apps/4/reopen', [], self::AUTH)->assertOk();
        $this->getJson('/api/v1/system-apps/4/close-impact', self::AUTH)->assertOk();

        $this->maintain = 'none';
        $this->postJson('/api/v1/system-apps/3/close', [], self::AUTH)->assertForbidden();
        $this->maintain = 'edit';
        $this->designable = [8];
        foreach (['close', 'reopen', 'destroy'] as $op) {
            $this->postJson("/api/v1/system-apps/4/{$op}", [], self::AUTH)->assertForbidden();
        }
        $this->getJson('/api/v1/system-apps/4/close-impact', self::AUTH)->assertForbidden();
        $this->postJson('/api/v1/system-apps/4/close')->assertStatus(401);
    }

    public function test_only_super_admin_destroys_and_push_tasks_stop(): void
    {
        $this->level = 'admin';
        $this->postJson('/api/v1/system-apps/4/destroy', ['confirm_text' => '我已确认删除，知悉无法恢复的后果'], self::AUTH)->assertForbidden()->assertJsonPath('code', 'SUPER_ADMIN_ONLY');
        Http::assertNotSent(static fn (Request $r): bool => str_ends_with($r->url(), '/destroy'));

        $this->forget();
        $this->level = 'super_admin';
        $this->postJson('/api/v1/system-apps/4/destroy', ['confirm_text' => '我已确认删除，知悉无法恢复的后果'], self::AUTH)->assertOk()->assertJsonPath('push_task_stop.stopped', 1);
        Http::assertSent(static fn (Request $r): bool => $r->url() === 'http://company.stub/api/v1/system-apps/4/destroy' && $r['confirm_text'] === '我已确认删除，知悉无法恢复的后果' && $r->hasHeader('X-User-Id', '5'));
        $this->deleteJson('/api/v1/system-apps/3', [], self::AUTH)->assertStatus(409)->assertJsonPath('code', 'SYSTEM_DELETE_NEEDS_CLOSE');
    }

    public function test_impact_marks_unknown_instead_of_failing(): void
    {
        $out = $this->getJson('/api/v1/system-apps/3/close-impact', self::AUTH)->assertOk()->json();
        $auto = array_column($out['auto'], null, 'key');
        $yours = array_column($out['yours'], null, 'key');
        $this->assertTrue($out['can_destroy']);
        $this->assertNull($out['summary']);
        $this->assertSame([2, false], [$auto['approvals']['count'], $auto['approvals']['unknown']]);
        $this->assertSame(['周报提醒'], $auto['push']['items']);
        $this->assertSame(['仓库 / 入库单'], $yours['forms']['items']);
        $this->assertSame([null, true], [$yours['flows']['count'], $yours['flows']['unknown']]);
    }
}
