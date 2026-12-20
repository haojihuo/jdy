<?php

namespace Tests\Support\CubeSim;

use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Models\AiAclGrant;
use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/** 搭建接口测试的公共部分：真的走路由和中间件，企业 / 表单 / 审批服务用 CubeWorld 假扮，网关那一段照守卫的做法核对凭证 */
trait CubeApi
{
    public const APP = 900;

    protected CubeWorld $world;

    protected SamplePlanner $planner;

    protected function bootCube(): void
    {
        config([
            'cube_build.enabled' => true, 'cube_build.rate_per_minute' => 100000, 'atomic.acl_enabled' => true,
            'atomic.company_url' => 'http://company.stub', 'atomic.forms_url' => 'http://forms.stub', 'atomic.workflow_url' => 'http://workflow.stub',
        ]);
        $this->world = new CubeWorld;
        $this->world->system(7, self::APP, '设备系统');
        $this->world->system(7, 901, '别人管的系统');
        $this->world->system(8, 990, '别的企业的系统');
        $this->world->user(7, 42, 'admin', [self::APP], true, '小周');
        $this->world->user(7, 43, 'super_admin', [], true, '老板');
        $this->world->user(7, 44, 'admin', [901], true, '小吴');
        $this->world->user(7, 45, 'admin', [self::APP], true, '小郑');
        $this->world->user(7, 46, 'employee', [self::APP], false, '员工');
        $this->world->user(8, 80, 'super_admin', [], true, '外人');
        foreach ([42, 44, 45, 46] as $id) {
            AiAclGrant::query()->create(['company_id' => 7, 'user_id' => $id, 'role' => 'editor', 'granted_by' => 43]);
        }
        $this->planner = new SamplePlanner;
        $this->app->instance(CubePlanner::class, $this->planner);
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $r) {
            $url = parse_url($r->url());
            if ($url['host'] === 'ai-self.test') {
                // 发布器回报给本服务自己的接口
                $mine = $this->json($r->method(), $url['path'], (array) $r->data(), array_map(static fn ($v) => $v[0], array_intersect_key($r->headers(), array_flip(['X-Company-Id', 'X-User-Id', 'X-Ai-Internal-Token']))));

                return Http::response($mine->json(), $mine->getStatusCode());
            }
            parse_str($url['query'] ?? '', $query);
            [$status, $body] = $this->world->handle($r->method(), $url['path'], $query + (array) $r->data(), (int) ($r->header('X-Company-Id')[0] ?? 0), (int) ($r->header('X-User-Id')[0] ?? 0));

            return Http::response($body, $status);
        });
    }

    protected function api(string $method, string $path, array $body = [], int $user = 42, int $company = 7, array $headers = []): TestResponse
    {
        return $this->json($method, '/api/v1/ai/cube-build/'.$path, $body, ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user] + $headers);
    }

    protected function executor(int $user = 42, int $company = 7, int $app = self::APP): HeadlessExecutor
    {
        return new HeadlessExecutor(
            function (string $method, string $path, array $body) use ($user, $company): array {
                $r = $this->api($method, $path, $body, $user, $company);

                return [$r->getStatusCode(), $r->json() ?? []];
            },
            $this->gateway($user, $company),
            $app,
        );
    }

    /** 和 Jdy2CubeActorGuard 同样的顺序：核对 → 转发 → 回报。网关自己的用例在 overlay 里 */
    protected function gateway(int $user = 42, int $company = 7): Closure
    {
        return function (string $method, string $path, array $body, ?string $ticket) use ($user, $company): array {
            if ($method === 'GET' || $ticket === null) {
                return $this->world->handle($method, $path, $body, $company, $user);
            }
            $grant = $this->consume($ticket, $method, $path, $body, $user, $company);
            if ($grant->getStatusCode() !== 200) {
                return [$grant->getStatusCode(), $grant->json()];
            }
            [$status, $json] = $this->world->handle($method, $path, (array) $grant->json('data.inject') + $body, $company, $user);
            $ids = match (true) {
                str_ends_with($path, '/columns') => ['column_id' => $json['id'] ?? null, 'name' => $json['name'] ?? null],
                str_ends_with($path, '/name') => ['column_id' => $json['id'] ?? null, 'name' => $json['name'] ?? null],
                str_starts_with($path, 'forms') => ['definition_id' => $json['id'] ?? null],
                default => ['flow_id' => $json['id'] ?? null, 'flow_updated_at' => $json['updated_at'] ?? null],
            };
            $this->report($ticket, (int) $grant->json('data.op'), $status, $status < 300 ? array_filter($ids) : [], $user, $company)->assertOk();

            return [$status, $json];
        };
    }

    protected function consume(string $ticket, string $method, string $path, array $body, int $user = 42, int $company = 7, string $token = 'test-internal-token'): TestResponse
    {
        return $this->postJson('/api/v1/ai/internal/cube/tickets/consume', ['ticket' => $ticket, 'company_id' => $company, 'user_id' => $user, 'request_id' => 'req-1', 'method' => $method, 'path' => $path, 'body' => $body], ['X-Ai-Internal-Token' => $token]);
    }

    protected function report(string $ticket, int $op, int $status, array $ids, int $user = 42, int $company = 7): TestResponse
    {
        return $this->postJson('/api/v1/ai/internal/cube/tickets/report', ['ticket' => $ticket, 'company_id' => $company, 'user_id' => $user, 'op' => $op, 'status' => $status, 'ids' => $ids], ['X-Ai-Internal-Token' => 'test-internal-token']);
    }

    /** 搭到某个动作面前停住，返回那一批和那一步 @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    protected function upTo(HeadlessExecutor $x, string $action, ?string $title = null): array
    {
        $at = [];
        $x->before = function (array $batch, array $step, HeadlessExecutor $me) use ($action, $title, &$at): ?string {
            if ($step['action'] !== $action || ($title !== null && $batch['title'] !== $title)) {
                return null;
            }
            $me->flush();
            $at = [$batch, $step];

            return 'halt';
        };
        $this->assertSame('halt', $x->build());
        [$x->before, $x->halted] = [null, null];

        return $at;
    }

    protected function ticket(HeadlessExecutor $x, array $step, ?int $base = null, int $user = 42, int $company = 7): TestResponse
    {
        return $this->api('POST', "runs/{$x->run}/steps/{$step['id']}/ticket", ['lease' => $x->lease] + ($base === null ? [] : ['base' => $base]), $user, $company);
    }

    protected function refused(string $code, int $status, TestResponse $r): void
    {
        $this->assertSame([$status, $code], [$r->getStatusCode(), $r->json('code')], (string) $r->getContent());
        $this->assertMatchesRegularExpression('/\p{Han}/u', (string) $r->json('message'));
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]{4,}/', str_replace('CUBE', '', (string) $r->json('message')), '给用户看的话里有英文');
    }

    protected function freshCache(): void
    {
        Cache::flush();
    }

    /** 同一个用例里换一种情况从头来 */
    protected function startOver(): void
    {
        foreach (['events', 'tickets', 'objects', 'steps', 'batches', 'runs', 'bindings', 'systems'] as $t) {
            DB::table('ai_cube_'.$t)->delete();
        }
        AiAclGrant::query()->delete();
        $this->travelBack();
        Cache::flush();
        $this->bootCube();
    }
}
