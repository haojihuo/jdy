<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * X3 / 契约 23 E4：customer-stats 独立统计口令（X-Customer-Stats-Token）网关绝不附带。
 *   1) 网关不持有它：网关源码 / 配置里没有 JDY2_CUSTOMER_STATS_TOKEN；
 *   2) 正常转发：客户端自己塞的 X-Customer-Stats-Token 到不了任何下游（出站全局中间件一律去掉）；
 *      网关代码就算自己往出站请求上加，也会被去掉；
 *   3) 路径穿越：经 weboffice / survey / survey-public / ai-generator 透传想拼到下游 internal/*\/customer-stats 的，网关直接拒，不发出站请求。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2CustomerStatsTokenIsolationTest
 * 不用 Http::swap：要测的就是 Jdy2GatewayGuardServiceProvider 注册在 Http 工厂上的全局出站中间件。
 */
class Jdy2CustomerStatsTokenIsolationTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|x3-test', 'Accept' => 'application/json'];

    private const STATS = 'X-Customer-Stats-Token';

    /** @var list<ClientRequest> 发往 users / company 以外的出站请求 */
    private array $calls = [];

    /** 同 Jdy2CustopsGatewayTest：按线上顺序先建 HTTP Kernel 再启动 Provider */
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
        GatewayIdentity::flushMemo();
        Cache::flush();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.oss_url' => 'http://oss.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.print_url' => 'http://print.stub',
            'atomic.ai_url' => 'http://ai.stub',
            'atomic.weboffice_url' => 'http://weboffice.stub',
            'atomic.survey_url' => 'http://survey.stub',
            'jdy2_guard.internal_service_token' => 'svc-x3',
            'jdy2_guard.gateway_internal_token' => 'gw-x3',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
        ]);
        $this->calls = [];
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业超级管理员', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }
            $this->calls[] = $request;

            return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => []], 200);
        });
    }

    /** @return list<ClientRequest> 发往某个下游的出站请求 */
    private function callsTo(string $host): array
    {
        return array_values(array_filter($this->calls, fn (ClientRequest $r) => str_contains($r->url(), $host)));
    }

    public function test_gateway_does_not_hold_the_stats_token(): void
    {
        $hits = [];
        foreach (['app', 'config', 'routes', 'bootstrap'] as $dir) {
            $base = base_path($dir);
            if (! is_dir($base)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && ! str_contains($f->getPathname(), '/bootstrap/cache/')
                    && str_contains((string) file_get_contents($f->getPathname()), 'CUSTOMER_STATS_TOKEN')) {
                    $hits[] = substr($f->getPathname(), strlen(base_path()) + 1);
                }
            }
        }
        $this->assertSame([], $hits, '网关不读 JDY2_CUSTOMER_STATS_TOKEN（只有 custops 与各源服务持有）');
        $flat = json_encode(config()->all());
        $this->assertStringNotContainsString('customer_stats_token', strtolower((string) $flat));
    }

    public function test_client_supplied_stats_token_is_stripped_on_normal_forwarding(): void
    {
        $h = self::AUTH + [self::STATS => 'forged-stats-token'];
        $this->withHeaders($h)->getJson('/api/v1/weboffice/files/1?x=1')->assertOk();
        $this->withHeaders($h)->getJson('/api/v1/survey/surveys?page=1')->assertOk();
        $this->withHeaders([self::STATS => 'forged-stats-token', 'Accept' => 'application/json'])->getJson('/api/v1/survey-public/s/abc')->assertOk();

        $this->assertCount(1, $this->callsTo('weboffice.stub'));
        $this->assertCount(2, $this->callsTo('survey.stub'));
        foreach ($this->calls as $r) {
            $this->assertFalse($r->hasHeader(self::STATS), $r->url().' 不该带统计口令');
        }
        // 正常的网关口令仍照常加（证明出站中间件确实跑过）
        $this->assertSame(['gw-x3'], $this->callsTo('weboffice.stub')[0]->header('X-Gateway-Internal-Token'));
    }

    public function test_gateway_code_cannot_attach_it_to_any_downstream(): void
    {
        $targets = ['users', 'company', 'rules', 'forms', 'workflow', 'oss', 'datafactory', 'print', 'ai', 'weboffice', 'survey'];
        foreach ($targets as $t) {
            Http::withHeaders([self::STATS => 'leak', 'X-Service-Name' => 'gateway'])->get('http://'.$t.'.stub/api/v1/internal/'.$t.'/customer-stats?company_ids=1');
        }
        Http::withHeaders([self::STATS => 'leak'])->get('http://custops.stub/api/v1/platform/customer-center/customers');
        Http::withHeaders([self::STATS => 'leak'])->get('https://api.external.example/anything');

        $this->assertCount(count($targets) + 2, $this->calls);
        foreach ($this->calls as $r) {
            $this->assertFalse($r->hasHeader(self::STATS), $r->url().' 不该带统计口令');
        }
        $this->assertSame(['svc-x3'], $this->callsTo('forms.stub')[0]->header('X-Internal-Service-Token'));
    }

    public function test_traversal_to_customer_stats_is_rejected_without_outbound_call(): void
    {
        $h = self::AUTH + [self::STATS => 'forged-stats-token'];
        $paths = [
            '/api/v1/weboffice/%2e%2e/%2e%2e/internal/weboffice/customer-stats?company_ids=1',
            '/api/v1/weboffice/files/..%2f..%2f..%2finternal/weboffice/customer-stats?company_ids=1',
            '/api/v1/weboffice/a/%252e%252e/internal/weboffice/customer-stats/1/inventory',
            '/api/v1/survey/%2e%2e/%2e%2e/internal/survey/customer-stats?company_ids=1',
            '/api/v1/survey/x/..%5c..%5cinternal/survey/customer-stats?company_ids=1',
            '/api/v1/survey-public/%2e%2e/%2e%2e/%2e%2e/internal/survey/customer-stats?company_ids=1',
            '/api/v1/ai-generator/internal/customer-stats?company_ids=1',
            '/api/v1/ai-generator/%2e%2e/ai/internal/customer-stats?company_ids=1',
            '/api/v1/ai-generator/tools/%2e%2e/internal/customer-stats/1/inventory',
        ];
        foreach ($paths as $p) {
            $status = $this->withHeaders($h)->getJson($p)->getStatusCode();
            $this->assertContains($status, [400, 403, 404], $p.' 应被网关拒绝（实际 '.$status.'）');
        }
        foreach (['weboffice.stub', 'survey.stub', 'ai.stub'] as $host) {
            $this->assertSame([], array_map(fn ($r) => $r->url(), $this->callsTo($host)), '穿越请求不该发到 '.$host);
        }
        foreach ($this->calls as $r) {
            $this->assertStringNotContainsString('customer-stats', $r->url());
        }
    }
}
