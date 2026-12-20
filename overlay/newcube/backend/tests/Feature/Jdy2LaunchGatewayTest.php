<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** 上线准备（product/32 C1）网关：谁能看、谁能改、二次验证、密钥不进日志、直连路径堵住、菜单 */
class Jdy2LaunchGatewayTest extends TestCase
{
    private const OVT = 'c1-test-ovt-secret';

    /** @var list<ClientRequest> */
    private array $down = [];

    private string $identity = '企业超级管理员';

    private bool $platform = true;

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
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub', 'atomic.rules_url' => 'http://rules.stub',
            'atomic.billing_url' => 'http://billing.stub', 'atomic.billing_gateway_token' => 'bt', 'atomic.partner_url' => 'http://partner.stub', 'atomic.partner_gateway_token' => 'pt',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_log.enabled' => false,
            'jdy2_ops.enforce' => 'off', 'jdy2_ops.stepup_enforce' => 'shadow', 'jdy2_ops.verify_secret' => self::OVT,
            'jdy2_launch.enabled' => true, 'jdy2_launch.egress_ips' => ['203.0.113.9'],
        ]);
        Http::fake(function (ClientRequest $r) {
            $u = $r->url();
            if (str_contains($u, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 'boss', 'display_name' => '老板', 'identity' => $this->identity, 'company_status' => 'active']);
            }
            if (str_contains($u, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $this->platform, 'readonly' => false, 'status' => 'active']);
            }
            if (str_contains($u, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'admin', 'perm_keys' => []]);
            }
            if (str_contains($u, 'billing.stub') || str_contains($u, 'partner.stub')) {
                $this->down[] = $r;
                $items = str_contains($u, 'billing') ? ['BANK_TRANSFER', 'WECHAT_PAY', 'ALIPAY'] : ['MAIL', 'REVIEWER', 'AGREEMENT', 'TEST_COMPANY'];

                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['items' => array_map(fn ($i) => ['item' => $i, 'state' => 'EMPTY', 'version' => 0, 'fields' => []], $items), 'admins' => [['user_id' => 5, 'name' => '老板', 'super' => true]]]]);
            }

            return Http::response([], 404);
        });
    }

    private function who(bool $verified = true): self
    {
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->flushHeaders();
        $h = ['Authorization' => 'Bearer 1|u5', 'Accept' => 'application/json'];
        if ($verified) {
            $b = fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
            $p = $b((string) json_encode(['sid' => 5, 'uid' => 5, 'iat' => time(), 'exp' => time() + 300, 'jti' => bin2hex(random_bytes(6))]));
            $h['X-Ops-Verify-Token'] = 'ovt1.'.$p.'.'.$b(hash_hmac('sha256', 'ovt1.'.$p, self::OVT, true));
        }

        return $this->withHeaders($h);
    }

    public function test_list_order_and_readonly_for_ordinary_admin(): void
    {
        $r = $this->who(false)->getJson('/api/v1/ops/launch')->assertOk()->assertJsonPath('data.can_edit', true)->assertJsonPath('data.total', 8)->assertJsonPath('data.done', 1);
        $this->assertSame(['BANK_TRANSFER', 'REVIEWER', 'AGREEMENT', 'WECHAT_PAY', 'ALIPAY', 'MAIL', 'EGRESS_IP', 'TEST_COMPANY'], array_column($r->json('data.items'), 'item'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        $this->identity = '管理员';
        $this->who(false)->getJson('/api/v1/ops/launch')->assertOk()->assertJsonPath('data.can_edit', false)->assertJsonPath('data.admins', null);
        $this->down = [];
        $this->who()->putJson('/api/v1/ops/launch/BANK_TRANSFER', ['version' => 0, 'values' => []])->assertStatus(403)->assertJsonPath('code', 'SUPER_ADMIN_REQUIRED');
        $this->who()->postJson('/api/v1/ops/launch/MAIL/test', ['version' => 0])->assertStatus(403);
        $this->who()->postJson('/api/v1/ops/launch/reviewer', ['user_id' => 5])->assertStatus(403);
        $this->who()->postJson('/api/v1/ops/launch/BANK_TRANSFER/preview', ['version' => 0])->assertStatus(403);
        $this->assertSame([], $this->down, '没权限时根本不转给下游');
    }

    public function test_other_companies_cannot_see(): void
    {
        $this->platform = false;
        $this->who()->getJson('/api/v1/ops/launch')->assertStatus(403);
        $this->who()->putJson('/api/v1/ops/launch/MAIL', ['version' => 0, 'values' => []])->assertStatus(403);
        $this->assertSame([], $this->down);
    }

    public function test_write_needs_second_factor_and_never_logs_values(): void
    {
        $lines = '';
        Log::listen(function ($m) use (&$lines): void {
            $lines .= $m->message.json_encode($m->context);
        });
        $body = ['version' => 0, 'values' => ['api_v3_key' => 'S3CRET-value-0123456789-abcdefgh']];
        $this->who(false)->putJson('/api/v1/ops/launch/WECHAT_PAY', $body)->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
        config(['jdy2_ops.stepup_enforce' => 'off']);
        $this->who(false)->putJson('/api/v1/ops/launch/WECHAT_PAY', $body)->assertStatus(403); // 网关那一道关了，控制器自己还拦
        $this->assertSame([], $this->down);
        $this->who()->putJson('/api/v1/ops/launch/WECHAT_PAY', $body)->assertOk();
        $r = $this->down[0];
        $this->assertSame('http://billing.stub/api/v1/launch/WECHAT_PAY', $r->url());
        $this->assertSame(['super_admin', '1', rawurlencode('老板')], [$r->header('X-Company-Role')[0], $r->header('X-Platform-Admin')[0], $r->header('X-Operator-Name')[0]]);
        $this->assertStringNotContainsString('S3CRET', $lines);
    }

    /** 下游的 /launch 不能从通用转发绕进去 */
    public function test_generic_bridges_do_not_reach_launch(): void
    {
        foreach (['billing/../launch', 'billing/admin/../../launch', 'partner/../launch', 'launch'] as $p) {
            $this->who()->getJson('/api/v1/'.$p);
        }
        foreach ($this->down as $r) {
            $this->assertStringNotContainsString('/v1/launch', $r->url());
        }
        $this->who()->postJson('/api/v1/ops/launch/EGRESS_IP/test', ['version' => 0])->assertStatus(404);
        $this->who()->postJson('/api/v1/ops/launch/WECHAT_PAY/preview', ['version' => 0])->assertStatus(404);
    }

    public function test_downstream_failure_shows_unknown_not_empty(): void
    {
        config(['atomic.billing_url' => '']);
        $this->who()->getJson('/api/v1/ops/launch')->assertOk()->assertJsonPath('data.items.0.state', 'UNKNOWN')->assertJsonPath('data.items.2.state', 'EMPTY');
        $this->who()->putJson('/api/v1/ops/launch/ALIPAY', ['version' => 0, 'values' => []])->assertStatus(503);
        config(['jdy2_launch.enabled' => false]);
        $this->who()->getJson('/api/v1/ops/launch')->assertStatus(404);
    }
}
