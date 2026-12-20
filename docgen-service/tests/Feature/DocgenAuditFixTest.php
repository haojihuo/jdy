<?php

namespace Tests\Feature;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 2026-12 审计修复的回归用例：
 *  - Z-044：调平台服务的每个请求都带企业号、用户号和平台内部口令；
 *  - Z-164：入站口令和出站口令拆开（过渡期回退、强制开关）、自动生成写审计日志；
 *  - Z-163：规则可选「要求操作人对目标栏目可新建」。
 * 口令都是只在测试里用的假值。
 */
class DocgenAuditFixTest extends TestCase
{
    use RefreshDatabase;

    private const SNAP = 'aaaaaaaaaaaaaaaaaaaa0001';

    private const R1 = 'cccccccccccccccccccc0001';

    private const GATEWAY_TOKEN = 'test-gateway-token';

    private const SERVICE_TOKEN = 'test-service-token';

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->install();
    }

    private function api(string $method, string $uri, array $data = [], int $user = 1, string $token = FakePlatform::TOKEN): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => $token, 'X-Company-Id' => '1', 'X-User-Id' => (string) $user,
        ]);
    }

    private function enabledRule(array $input): int
    {
        $id = $this->api('POST', '/rules', $input)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable")->assertOk();

        return $id;
    }

    private function drain(): void
    {
        $triggers = app(TriggerRunner::class);
        while (($t = $triggers->claim()) !== null) {
            $triggers->run($t);
        }
        $runner = app(JobRunner::class);
        while (($job = $runner->claim()) !== null) {
            $runner->run($job);
        }
    }

    private function rows(): array
    {
        return [['h_description' => '配电箱门未关', 'h_category' => '电气安全', 'h_risk_level' => '较大']];
    }

    /** 手工生成一轮 + 自动生成一轮，把各个出站入口都走到 */
    private function exerciseEverything(): void
    {
        $manual = $this->enabledRule(FakePlatform::ruleInput());
        $this->platform->addSnap(1, self::SNAP, 1, $this->rows());
        $preview = $this->api('POST', '/preview', ['rule_id' => $manual, 'record_ids' => [self::SNAP]])->assertOk();
        $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => array_column($preview->json('items'), 'key')])
            ->assertCreated();

        $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->platform->addRecord(1, 190, self::R1, 1, [
            'r_no' => 'ZG0001', 'title' => '配电箱门未关', 'handler' => ['id' => 102, 'name' => '成员102'],
            'checker' => ['id' => 103, 'name' => '成员103'], 'result' => '已整改',
        ]);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        app(TriggerScanner::class)->scan(300);
        $this->drain();
        $this->assertGreaterThanOrEqual(2, count($this->platform->creates));
    }

    public function test_every_outbound_request_carries_identity_and_service_token(): void
    {
        config(['docgen.internal_service_token' => self::SERVICE_TOKEN]);
        $this->exerciseEverything();

        $seen = ['forms.test' => 0, 'company.test' => 0, 'workflow.test' => 0];
        $paths = [];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            $host = (string) parse_url($request->url(), PHP_URL_HOST);
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $seen[$host] = ($seen[$host] ?? 0) + 1;
            $paths[$path] = true;
            $this->assertSame(self::SERVICE_TOKEN, $request->header('X-Internal-Service-Token')[0] ?? null, "缺平台内部口令：{$path}");
            if ($path === '/api/v1/internal/docgen/column-locks') {
                // 整批对账：服务对服务，没有「哪个人」，只带口令
                continue;
            }
            $this->assertSame('1', $request->header('X-Company-Id')[0] ?? null, "缺企业号：{$path}");
            $this->assertGreaterThan(0, (int) ($request->header('X-User-Id')[0] ?? 0), "缺用户号：{$path}");
            $this->assertSame($request->header('X-User-Id')[0], $request->header('X-Operator-Id')[0] ?? null, "操作人对不上：{$path}");
            if ($path === '/api/v1/internal/docgen/instances') {
                // 内部建单：用户号就是这张单据的创建人，不是缺省值
                $this->assertSame((string) $request->data()['created_by'], $request->header('X-User-Id')[0]);
                $this->assertSame(FakePlatform::TOKEN, $request->header('X-Docgen-Internal-Token')[0] ?? null);
            }
        }
        foreach ($seen as $host => $n) {
            $this->assertGreaterThan(0, $n, "没有调到 {$host}");
        }
        foreach (['/api/v1/forms/designer/definitions', '/api/v1/forms/instances/detail', '/api/v1/internal/docgen/instances', '/api/v1/internal/docgen/finished-instances'] as $must) {
            $this->assertArrayHasKey($must, $paths);
        }
    }

    public function test_service_token_header_is_omitted_when_not_configured(): void
    {
        config(['docgen.internal_service_token' => '']);
        $this->enabledRule(FakePlatform::ruleInput());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame([], $request->header('X-Internal-Service-Token'));
        }
    }

    public function test_gateway_token_split_with_legacy_fallback_and_strict_switch(): void
    {
        // 没配入站口令：和拆分以前一样，认共用的那把
        config(['docgen.gateway_token' => '', 'docgen.gateway_token_strict' => false]);
        $this->api('GET', '/rules')->assertOk();
        $this->api('GET', '/rules', token: self::GATEWAY_TOKEN)->assertStatus(403);

        // 配了入站口令、强制开关没开：新旧都认（网关还没换的过渡期）
        config(['docgen.gateway_token' => self::GATEWAY_TOKEN]);
        $this->api('GET', '/rules', token: self::GATEWAY_TOKEN)->assertOk();
        $this->api('GET', '/rules')->assertOk();
        $this->api('GET', '/rules', token: 'wrong')->assertStatus(403);

        // 强制开关打开：出站口令不能再冒充网关
        config(['docgen.gateway_token_strict' => true]);
        $this->api('GET', '/rules', token: self::GATEWAY_TOKEN)->assertOk();
        $this->api('GET', '/rules')->assertStatus(403);

        // 强制开关开着却没配入站口令：一律拒绝，不因为没配而放行
        config(['docgen.gateway_token' => '']);
        $this->api('GET', '/rules')->assertStatus(403);
        $this->api('GET', '/rules', token: '')->assertStatus(403);

        // 两把都没配：一律拒绝
        config(['docgen.gateway_token_strict' => false, 'docgen.internal_token' => '']);
        $this->api('GET', '/rules')->assertStatus(403);
        $this->api('GET', '/rules', token: '')->assertStatus(403);
    }

    public function test_health_reports_token_state_without_values(): void
    {
        config(['docgen.gateway_token' => self::GATEWAY_TOKEN]);
        $body = $this->getJson('/health')->assertOk()->assertJson(['gateway_token_configured' => true, 'gateway_token_strict' => false])->getContent();
        $this->assertStringNotContainsString(self::GATEWAY_TOKEN, $body);
        $this->assertStringNotContainsString(FakePlatform::TOKEN, $body);
    }

    public function test_require_target_create_is_optional_and_off_by_default(): void
    {
        // 成员 2 看得到来源（自己建的），对目标栏目没有新建权限
        $this->platform->access[1][2][185]['can_create'] = false;
        $this->platform->addSnap(1, self::SNAP, 2, $this->rows());

        // 缺省：不查目标栏目的新建权限（和以前一样）
        $loose = $this->enabledRule(FakePlatform::ruleInput());
        $this->assertFalse($this->api('GET', "/rules/{$loose}")->json('rule.config.require_target_create'));
        $this->api('POST', '/preview', ['rule_id' => $loose, 'record_ids' => [self::SNAP]], 2)->assertOk();

        // 打开以后：没有新建权限的人预览就被拒绝，也拿不到开始生成的凭证
        $strict = $this->enabledRule(FakePlatform::ruleInput(['name' => '要求新建权限', 'config' => ['require_target_create' => true]]));
        $this->api('POST', '/preview', ['rule_id' => $strict, 'record_ids' => [self::SNAP]], 2)->assertStatus(403);
        $this->assertCount(0, $this->platform->creates);

        // 有新建权限的人照常
        $this->platform->access[1][2][185]['can_create'] = true;
        $this->api('POST', '/preview', ['rule_id' => $strict, 'record_ids' => [self::SNAP]], 2)->assertOk();
    }

    public function test_require_target_create_cannot_be_combined_with_lock_target(): void
    {
        $this->api('POST', '/rules', FakePlatform::ruleInput(['config' => ['require_target_create' => true, 'lock_target' => true]]))
            ->assertStatus(422);
    }

    public function test_auto_generation_writes_audit_log_without_values(): void
    {
        $file = storage_path('logs/docgen-audit-test-'.bin2hex(random_bytes(4)).'.log');
        config(['logging.channels.docgen_audit' => ['driver' => 'single', 'path' => $file, 'level' => 'info']]);
        try {
            $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
            $this->platform->addRecord(1, 190, self::R1, 1, [
                'r_no' => 'ZG0001', 'title' => '配电箱门未关', 'handler' => ['id' => 102, 'name' => '成员102'],
                'checker' => ['id' => 103, 'name' => '成员103'], 'result' => '已整改',
            ]);
            $this->platform->finishFlow(1, 4, 190, self::R1);
            app(TriggerScanner::class)->scan(300);
            $this->drain();
            $this->assertCount(1, $this->platform->creates);

            $log = (string) file_get_contents($file);
            // 读：哪条规则、挂在谁名下、以系统身份读了哪张来源单据
            $this->assertStringContainsString('docgen.audit.auto_read', $log);
            $this->assertStringContainsString('"rule_id":'.$ruleId, $log);
            $this->assertStringContainsString('"rule_updated_by":1', $log);
            $this->assertStringContainsString('"read_as":"system"', $log);
            $this->assertStringContainsString('"source_record_id":"'.self::R1.'"', $log);
            // 写：以谁的名义、写到哪个目标栏目、结果
            $this->assertStringContainsString('docgen.audit.auto_write', $log);
            $this->assertStringContainsString('"created_as_user_id":3', $log);
            $this->assertStringContainsString('"target_column_id":191', $log);
            $this->assertStringContainsString('"outcome":"created"', $log);
            // 不记字段值、不记口令
            $this->assertStringNotContainsString('配电箱门未关', $log);
            $this->assertStringNotContainsString(FakePlatform::TOKEN, $log);
        } finally {
            @unlink($file);
        }
    }
}
