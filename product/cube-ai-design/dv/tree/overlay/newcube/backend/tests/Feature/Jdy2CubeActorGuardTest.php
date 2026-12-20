<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2CubeActorGuard;
use App\Http\Middleware\Jdy2DelegationGuard;
use App\Http\Middleware\Jdy2SupportViewGuard;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** jdy2 overlay（契约 product/37 · 6.8）：AI 点出来的写请求只放行四件事，逐次核对凭证；人的请求一点不受影响 */
class Jdy2CubeActorGuardTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|cube-guard', 'Accept' => 'application/json'];

    private const AI = [Jdy2CubeActorGuard::ACTOR => 'ai'];

    private const TICKET = [Jdy2CubeActorGuard::ACTOR => 'ai', Jdy2CubeActorGuard::TICKET => '9.secret'];

    /** @var list<ClientRequest> 写到业务服务的 */
    private array $writes = [];

    /** @var list<ClientRequest> 问 ai-service 的 */
    private array $asked = [];

    /** @var array{0: int, 1: array<string, mixed>}|null null = 连不上 */
    private ?array $consume = [200, ['data' => ['op' => 0, 'step_id' => 'r1b2s3', 'run_id' => 1, 'inject' => ['client_node_id' => 'ai-fixed']]]];

    private bool $reportDown = false;

    private string $maintain = 'edit';

    private string $spool;

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class); // 真实请求是先建 Kernel
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->spool = sys_get_temp_dir().'/jdy2-cube-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub', 'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.ai_url' => 'http://ai.stub', 'atomic.ai_internal_token' => 'cube-test-token',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_guard.throttle' => 'off',
            'jdy2_delegation.design_lock' => false, 'jdy2_cube.enabled' => true,
            'jdy2_log.enabled' => true, 'jdy2_log.spool_dir' => $this->spool, 'jdy2_log.spool_min_free_mb' => 0,
        ]);
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $r) {
            $url = $r->url();
            if (str_contains($url, 'ai.stub')) {
                $this->asked[] = $r;
                if (str_ends_with($url, '/report')) {
                    return $this->reportDown ? throw new ConnectionException('down') : Http::response(['data' => ['ok' => true]]);
                }

                return $this->consume === null ? throw new ConnectionException('down') : Http::response($this->consume[1], $this->consume[0]);
            }
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'company_status' => 'active']);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true]);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'admin', 'perm_keys' => []]);
            }
            if (str_contains($url, '/form-designer/maintain-access')) {
                return Http::response(['access' => $this->maintain]);
            }
            if (str_contains($url, '/system-apps/designable')) {
                return Http::response([['id' => 1]]);
            }
            if ($r->method() === 'GET' && preg_match('#/api/v1/system-apps/(\d+)$#', $url, $m) === 1) {
                return Http::response(['id' => (int) $m[1], 'created_by_user_id' => 99]);
            }
            if ($r->method() !== 'GET') {
                $this->writes[] = $r;
            }

            return Http::response(['id' => 31, 'name' => '设备档案', 'updated_at' => '2026-12-16T10:00:00+08:00']);
        });
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->spool);
        parent::tearDown();
    }

    private function send(string $method, string $path, array $body = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->json($method, '/api/v1/'.$path, $body, self::AUTH + ['X-System-Id' => '1'] + $headers);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>}> 四件事，和应回报的编号 */
    public static function allowed(): array
    {
        $schema = ['formSchema' => ['title' => 't'], 'fieldSchema' => []];

        return [
            '建栏目' => ['POST', 'system-apps/1/columns', ['node_type' => 'form', 'name' => '设备档案'], ['column_id' => 31, 'name' => '设备档案']],
            '改名' => ['PUT', 'system-apps/1/columns/7/name', ['name' => '设备档案'], ['column_id' => 7, 'name' => '设备档案']],
            '保存表单' => ['POST', 'forms/designer/definitions', ['system_id' => 1, 'column_id' => 7, 'schema' => $schema], ['definition_id' => 31]],
            '保存审批流草稿' => ['POST', 'approval-flows', ['system_id' => 1, 'column_id' => 7, 'flow' => ['nodes' => [['id' => 'a']]]], ['flow_id' => 31, 'flow_updated_at' => '2026-12-16T10:00:00+08:00']],
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> AI 无论如何都不能做的 */
    public static function forbidden(): array
    {
        return [
            '启用审批流' => ['POST', 'approval-flows/3/enable', ['system_id' => 1]],
            '删除审批流' => ['DELETE', 'approval-flows/3?system_id=1', []],
            '删除栏目' => ['DELETE', 'system-apps/1/columns/7', []],
            '恢复栏目' => ['POST', 'system-apps/1/columns/7/restore', []],
            '移动栏目' => ['PUT', 'system-apps/1/columns/7/move', ['prev_id' => 3]],
            '系统改名' => ['PUT', 'system-apps/1', ['name' => 'x']],
            '删除系统' => ['DELETE', 'system-apps/1', []],
            '发布到表单中心' => ['POST', 'ai-generator/sessions/3/publish', ['confirm' => true]],
            '用 _method 把保存变成删除' => ['POST', 'system-apps/1/columns/7', ['_method' => 'DELETE']],
            '用 _method 把删除装成改名' => ['DELETE', 'system-apps/1/columns/7', ['_method' => 'PUT']],
        ];
    }

    #[DataProvider('allowed')]
    public function test_the_four_saves_pass_with_a_ticket_and_are_reported(string $method, string $path, array $body, array $ids): void
    {
        $this->assertSame(200, $this->send($method, $path, $body, self::TICKET)->getStatusCode());
        $this->assertCount(1, $this->writes);
        $this->assertCount(2, $this->asked);
        [$consume, $report] = $this->asked;
        $this->assertSame(['cube-test-token'], $consume->header('X-Ai-Internal-Token'));
        $this->assertSame(['9.secret', 12, 5, $method, $path], [$consume['ticket'], $consume['company_id'], $consume['user_id'], $consume['method'], $consume['path']]);
        $this->assertArrayNotHasKey('schema', $consume['body'], '表单内容不用送去核对');
        $this->assertEquals($ids, $report['ids']);
        $this->assertSame([0, 200], [$report['op'], $report['status']]);
        $audit = array_values(array_filter($this->spooled(), static fn ($r) => $r['kind'] === 'audit'));
        $this->assertCount(1, $audit);
        $this->assertSame([5, 'ai:cube', 'r1b2s3'], [$audit[0]['actor_user_id'], $audit[0]['acting_as'] ?? null, $audit[0]['approval_id'] ?? null]);
    }

    #[DataProvider('allowed')]
    public function test_the_four_saves_need_a_ticket(string $method, string $path, array $body): void
    {
        $r = $this->send($method, $path, $body, self::AI);
        $this->assertSame([403, 'CUBE_TICKET_REQUIRED'], [$r->getStatusCode(), $r->json('code')]);
        $r = $this->send($method, $path, $body, self::AI + [Jdy2CubeActorGuard::TICKET => str_repeat('x', 121)]);
        $this->assertSame([403, 'CUBE_TICKET_REQUIRED'], [$r->getStatusCode(), $r->json('code')]);
        $this->assertSame([[], []], [$this->writes, $this->asked]);
    }

    #[DataProvider('forbidden')]
    public function test_publish_enable_and_delete_are_blocked_even_with_a_ticket(string $method, string $path, array $body): void
    {
        foreach ([self::AI, self::TICKET, [Jdy2CubeActorGuard::TICKET => '9.secret']] as $headers) {
            $r = $this->send($method, $path, $body, $headers);
            // 带 _method 的在更外层就被拒了
            $want = isset($body['_method']) ? [400, 'METHOD_OVERRIDE_NOT_ALLOWED'] : [403, 'CUBE_WRITE_FORBIDDEN'];
            $this->assertSame($want, [$r->getStatusCode(), $r->json('code')], (string) $r->getContent());
        }
        $this->assertSame([[], []], [$this->writes, $this->asked]);
    }

    /** 同样的请求，人点的照常；开关关着也一样 */
    public function test_humans_are_not_affected(): void
    {
        foreach ([true, false] as $on) {
            config(['jdy2_cube.enabled' => $on]);
            foreach ([...array_values(self::allowed()), ...array_slice(array_values(self::forbidden()), 0, 7)] as $case) {
                $this->writes = [];
                $r = $this->send($case[0], $case[1], $case[2]);
                $this->assertLessThan(300, $r->getStatusCode(), $case[0].' '.$case[1].' '.$r->getContent());
                $this->assertCount(1, $this->writes, $case[1]);
            }
        }
        $this->assertSame([], $this->asked);
        $this->assertSame([], array_filter($this->spooled(), static fn ($r) => isset($r['acting_as'])));
    }

    public function test_reads_pass_with_the_mark(): void
    {
        $this->assertSame(200, $this->send('GET', 'system-apps/1/columns/tree', [], self::TICKET)->getStatusCode());
        $this->assertSame([], $this->asked);
    }

    public function test_switched_off_blocks_everything_the_ai_writes(): void
    {
        config(['jdy2_cube.enabled' => false]);
        foreach (self::allowed() as [$method, $path, $body]) {
            $r = $this->send($method, $path, $body, self::TICKET);
            $this->assertSame([403, 'CUBE_WRITE_FORBIDDEN'], [$r->getStatusCode(), $r->json('code')]);
        }
        $this->assertSame([[], []], [$this->writes, $this->asked]);
    }

    /** S11-4：只关网关这边，AI 搭建的接口也整组不可用，不转给 ai-service（不会发起搭建、不会扣点数） */
    public function test_gateway_switch_off_closes_the_cube_build_api(): void
    {
        config(['jdy2_cube.enabled' => false]);
        foreach ([['POST', 'ai-generator/cube-build/systems/1/open'], ['POST', 'ai-generator/cube-build/runs'], ['GET', 'ai-generator/cube-build/systems/1'],
            ['GET', 'ai-generator/Cube-Build/systems/1/snapshot'], ['POST', 'ai-generator/cube-build/systems/1/preview']] as [$method, $path]) {
            $r = $this->send($method, $path);
            $this->assertSame([404, 'CUBE_DISABLED'], [$r->getStatusCode(), $r->json('code')], $path);
        }
        $this->assertSame(400, $this->send('POST', 'ai-generator//cube-build/runs/3/stop')->getStatusCode(), '双斜杠在更前面的守卫就被拒了');
        $r = $this->send('GET', 'ai-generator/cube-build/status');
        $this->assertSame([200, false, false], [$r->getStatusCode(), $r->json('data.enabled'), $r->json('data.can_use')]);
        $this->assertSame([], $this->asked);
        $this->assertSame([], array_filter($this->writes, static fn ($w) => str_contains($w->url(), 'cube-build')));
    }

    /** @return array<string, array{0: ?array{0: int, 1: array<string, mixed>}, 1: int, 2: string}> */
    public static function refusals(): array
    {
        return [
            '用过的凭证' => [[403, ['code' => 'CUBE_TICKET_INVALID', 'message' => '许可已经用过']], 403, 'CUBE_TICKET_INVALID'],
            '执行权丢了' => [[409, ['code' => 'CUBE_LEASE_LOST', 'message' => '换人了']], 409, 'CUBE_LEASE_LOST'],
            '后台开关关着' => [[404, ['code' => 'CUBE_DISABLED', 'message' => 'x']], 403, 'CUBE_WRITE_FORBIDDEN'],
            '内部口令不对' => [[401, ['message' => 'internal secret detail']], 503, 'CUBE_CHECK_FAILED'],
            '后台出错' => [[500, ['message' => 'SQLSTATE boom']], 503, 'CUBE_CHECK_FAILED'],
            '回答不像样' => [[200, ['ok' => true]], 503, 'CUBE_CHECK_FAILED'],
            '连不上' => [null, 503, 'CUBE_CHECK_FAILED'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_nothing_is_saved_when_the_ticket_does_not_check_out(?array $answer, int $status, string $code): void
    {
        $this->consume = $answer;
        $r = $this->send('POST', 'system-apps/1/columns', ['node_type' => 'form', 'name' => 'x'], self::TICKET);
        $this->assertSame([$status, $code], [$r->getStatusCode(), $r->json('code')]);
        $this->assertStringNotContainsString('SQLSTATE', (string) $r->getContent());
        $this->assertStringNotContainsString('secret detail', (string) $r->getContent());
        $this->assertSame([], $this->writes);
    }

    public function test_the_idempotency_number_comes_only_from_the_backend(): void
    {
        $this->send('POST', 'system-apps/1/columns', ['node_type' => 'form', 'name' => 'x', 'client_node_id' => 'forged'], self::TICKET)->assertOk();
        $this->assertSame('ai-fixed', $this->writes[0]['client_node_id'] ?? null);
    }

    public function test_a_failed_report_does_not_hurt_the_save(): void
    {
        $this->reportDown = true;
        $this->send('POST', 'system-apps/1/columns', ['node_type' => 'form', 'name' => 'x'], self::TICKET)->assertOk();
        $this->assertCount(1, $this->writes);
    }

    /** 凭证不带来任何多出来的权限：没有搭建范围的先被挡住，凭证都不会被用掉；没有维护权限的，凭证对也存不进去 */
    public function test_a_ticket_gives_no_extra_permission(): void
    {
        $this->assertSame(403, $this->json('POST', '/api/v1/system-apps/2/columns', ['node_type' => 'form', 'name' => 'x'], self::AUTH + ['X-System-Id' => '2'] + self::TICKET)->getStatusCode());
        $this->assertSame([], $this->asked);
        $this->maintain = 'none';
        $this->assertSame(403, $this->send('POST', 'forms/designer/definitions', ['system_id' => 1, 'column_id' => 7, 'schema' => ['formSchema' => ['title' => 't'], 'fieldSchema' => []]], self::TICKET)->getStatusCode());
        $this->assertSame([], $this->writes);
    }

    /** 同一条路换个写法，不能绕过去 */
    public function test_odd_paths_do_not_get_around_it(): void
    {
        foreach (['approval-flows//3/enable', 'approval-flows/3/enable/', 'approval-flows/%33/enable', 'system-apps/1/columns/../../../approval-flows/3/enable', 'approval-flows/3%2Fenable', 'ai-generator/cube-build/../sessions/3/publish', 'ai-generator/cube-build/%2e%2e/sessions/3/publish'] as $path) {
            $r = $this->call('POST', '/api/v1/'.$path, [], [], [], $this->transformHeadersToServerVars(self::AUTH + self::TICKET + ['X-System-Id' => '1']));
            $this->assertContains($r->getStatusCode(), [400, 403, 404, 405], $path.' '.$r->getContent());
        }
        $this->assertSame([[], []], [$this->writes, array_filter($this->asked, static fn ($r) => str_contains($r->url(), 'publish'))]);
    }

    public function test_delegates_cannot_use_the_ai(): void
    {
        foreach ([Jdy2DelegationGuard::ATTR, Jdy2SupportViewGuard::ATTR] as $attr) {
            $req = Request::create('/api/v1/system-apps/1/columns', 'POST', [], [], [], ['HTTP_X_JDY2_CUBE_ACTOR' => 'ai', 'HTTP_X_JDY2_CUBE_TICKET' => '9.secret']);
            $req->attributes->set($attr, ['id' => 1]);
            $r = (new Jdy2CubeActorGuard)->handle($req, fn () => $this->fail('放过去了'));
            $this->assertSame([403, 'CUBE_DELEGATE_FORBIDDEN'], [$r->getStatusCode(), json_decode((string) $r->getContent(), true)['code']]);
        }
    }

    /** 上游以后新加的写接口也要默认挡住：api/v1 下每一条写路由都挂着守卫 */
    public function test_every_write_route_has_the_guard(): void
    {
        $missing = [];
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with(trim($route->uri(), '/'), 'api/v1/') && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [] && ! in_array(Jdy2CubeActorGuard::class, $route->gatherMiddleware(), true)) {
                $missing[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }
        $this->assertSame([], $missing);
    }

    /** @return list<array<string, mixed>> */
    private function spooled(): array
    {
        $out = [];
        foreach (glob($this->spool.'/log-*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $out[] = json_decode($line, true);
            }
        }

        return $out;
    }
}
