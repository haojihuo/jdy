<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * S06-7（overlay 新增文件）：网关自己的几道限流互不占用；登录后的小程序码按「企业 + 人」算；保存审批流程带检查标记（S06-5）。
 * 框架的无名限流按 sha1(域名|IP) 计数，不带前缀时几组接口共用一个桶——修之前这里会失败。
 */
class Jdy2RateLimitIsolationTest extends TestCase
{
    /** @var list<ClientRequest> */
    private array $calls = [];

    /** 先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住（同 Jdy2WebsiteMenuGatewayTest） */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.workflow_url' => 'http://workflow.stub', 'atomic.billing_url' => 'http://billing.stub', 'atomic.billing_enforce' => false,
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_log.enabled' => false,
            'atomic.mp_appid' => 'wx-test', 'atomic.mp_appsecret' => 'test-only', 'atomic.mp_env_version' => 'release',
        ]);
        Cache::put('mp:wxacode:'.md5('release|pages/home/index|a=1|430'), 'PNG', 600);
        Http::fake(function (ClientRequest $r) {
            $this->calls[] = $r;
            if (str_contains($r->url(), '/auth/me')) {
                // 令牌写成「用户-企业」
                [$user, $company] = array_map('intval', explode('-', str_replace('Bearer ', '', $r->header('Authorization')[0] ?? '')) + [1 => 0]);

                return Http::response(['user_id' => $user, 'company_id' => $company, 'username' => 'u', 'identity' => '超级管理员', 'company_status' => 'active']);
            }

            return Http::response(['ok' => true, 'items' => [['id' => 3]], 'access' => 'edit', 'is_platform' => false, 'status' => 'active', 'readonly' => false]);
        });
    }

    public function test_public_groups_do_not_share_one_counter(): void
    {
        $seen = [];
        foreach (Route::getRoutes() as $route) {
            foreach (app('router')->gatherRouteMiddleware($route) as $m) {
                if (is_string($m) && preg_match('/ThrottleRequests:(\d+,\d+)(?:,(.+))?$/', $m, $x) === 1) {
                    $prefix = $x[2] ?? '';
                    $this->assertNotSame('', $prefix, $route->uri().' 的限流没有自己的前缀，会和别的接口共用一个计数');
                    $seen[$prefix] = ($seen[$prefix] ?? $x[1]);
                    $this->assertSame($x[1], $seen[$prefix], $prefix);
                }
            }
        }
        $this->assertGreaterThanOrEqual(7, count($seen));

        // 一个人把问卷公开页刷满，同一个办公室的人看官网素材图、分销落地页不受影响
        for ($i = 0; $i < 121; $i++) {
            $last = $this->getJson('/api/v1/survey-public/abc')->getStatusCode();
        }
        $this->assertSame(429, $last);
        $this->assertNotSame(429, $this->getJson('/api/v1/market/public/site-items/com.a.b/shots/1')->getStatusCode());
    }

    public function test_wxacode_counts_per_company_and_user(): void
    {
        $get = fn (string $token): int => $this->withHeaders(['Authorization' => 'Bearer '.$token])->get('/api/v1/mp/wxacode?scene=a%3D1')->getStatusCode();
        for ($i = 0; $i < 30; $i++) {
            $this->assertSame(200, $get('5-12'));
        }
        $this->assertSame(429, $get('5-12'));
        $this->assertSame(200, $get('6-12'), '同事不受影响');
        $this->assertSame(200, $get('9-13'), '别的企业不受影响');
    }

    public function test_saving_an_approval_flow_carries_the_check_flag(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer 5-12', 'X-Jdy2-Flow-Check' => '0'])->postJson('/api/v1/approval-flows', ['system_id' => 3, 'column_id' => 7, 'flow' => ['nodes' => [['id' => 'a']]]]);
        $saved = array_values(array_filter($this->calls, static fn (ClientRequest $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/api/v1/approval-flows')));
        $this->assertCount(1, $saved);
        $this->assertSame(['1'], $saved[0]->header('X-Jdy2-Flow-Check'));
    }
}
