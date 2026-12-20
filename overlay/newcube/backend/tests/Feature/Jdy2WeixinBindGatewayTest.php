<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（契约 product/31）：公众号绑定向导的网关入口，和公众号绑定入口的防猜密码。
 * 跑法（网关目录）：php vendor/bin/phpunit tests/Feature/Jdy2WeixinBindGatewayTest.php。users / company 都是假的。
 */
class Jdy2WeixinBindGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 9|wx-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $calls = [];

    private string $spool = '';

    private bool $companyDown = false;

    /** @var array{0: array<string, mixed>, 1: int} */
    private array $bindReply = [['code' => 'VALIDATION_FAILED', 'errors' => ['mobile' => ['WECHAT_MOBILE_OR_PASSWORD_WRONG']]], 422];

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
        $this->spool = sys_get_temp_dir().'/jdy2-wx-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub', 'atomic.billing_url' => 'http://billing.stub', 'atomic.billing_enforce' => false,
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_guard.throttle' => 'enforce',
            'jdy2_log.enabled' => true, 'jdy2_log.spool_dir' => $this->spool,
        ]);
        Http::fake(function (ClientRequest $r) {
            $this->calls[] = $r;
            $u = $r->url();
            if (str_contains($u, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active']);
            }
            if (str_contains($u, '/auth/wechat/oa-bindlogin')) {
                return Http::response(...$this->bindReply);
            }
            if (str_contains($u, '/api/v1/weixin/')) {
                if ($this->companyDown) {
                    throw new ConnectionException('cURL error 28 for '.$u);
                }

                return Http::response(['ok' => true]);
            }

            return Http::response(['ok' => true, 'is_platform' => false, 'status' => 'active', 'readonly' => false]);
        });
    }

    protected function tearDown(): void
    {
        // setUp 没走完时 spool 是空串，不能 glob('/*')：会删掉系统根目录下的 /bin 等链接
        array_map('unlink', $this->spool === '' ? [] : (glob($this->spool.'/*') ?: []));
        @rmdir($this->spool);
        parent::tearDown();
    }

    /** @return list<ClientRequest> */
    private function weixinCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (ClientRequest $r): bool => str_contains($r->url(), 'company.stub/api/v1/weixin/')));
    }

    private function bindLogin(string $mobile, string $password = 'badpass_1'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/wechat/oa-bindlogin', ['company_id' => 7, 'bind_ticket' => 'T', 'mobile' => $mobile, 'password' => $password]);
    }

    public function test_management_needs_login(): void
    {
        $this->getJson('/api/v1/weixin/bind')->assertStatus(401);
        $this->deleteJson('/api/v1/weixin/bind')->assertStatus(401);
        $this->assertSame([], $this->weixinCalls());
    }

    public function test_identity_comes_from_the_token_only(): void
    {
        $this->withHeaders(self::AUTH + ['X-Company-Id' => '999', 'X-User-Id' => '1'])
            ->postJson('/api/v1/weixin/bind/login?company_id=999', ['enabled' => true, 'company_id' => 999])->assertOk();
        $c = $this->weixinCalls()[0];
        $this->assertSame('http://company.stub/api/v1/weixin/bind/login', $c->url());
        $this->assertTrue($c->hasHeader('X-Company-Id', '12'));
        $this->assertTrue($c->hasHeader('X-User-Id', '5'));
        $this->assertSame(['enabled' => true], $c->data());
    }

    public function test_uploaded_file_reaches_company_service(): void
    {
        $this->withHeaders(self::AUTH)->post('/api/v1/weixin/bind/domain-file', ['file' => UploadedFile::fake()->createWithContent('MP_verify_Ab12.txt', 'Ab12')])->assertOk();
        $this->assertSame(['filename' => 'MP_verify_Ab12.txt', 'content' => 'Ab12'], $this->weixinCalls()[0]->data());
        // 大文件只带 1025 个字节过去，后面按「内容不对」拒绝
        $this->withHeaders(self::AUTH)->post('/api/v1/weixin/bind/domain-file', ['file' => UploadedFile::fake()->createWithContent('MP_verify_Ab12.txt', str_repeat('a', 50000))])->assertOk();
        $this->assertSame(1025, strlen($this->weixinCalls()[1]->data()['content']));
    }

    public function test_public_routes_carry_no_identity(): void
    {
        $fake = ['X-Company-Id' => '999', 'X-User-Id' => '1', 'Authorization' => 'Bearer x'];
        $this->withHeaders($fake)->getJson('/api/v1/weixin/h5-entry?cid=12')->assertOk();
        $this->withHeaders($fake)->getJson('/api/v1/weixin/bind/test-entry?ticket=abc')->assertOk();
        $this->withHeaders($fake)->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => 'abc', 'code' => 'c', 'extra' => 1])->assertOk();
        $calls = $this->weixinCalls();
        $this->assertCount(3, $calls);
        foreach ($calls as $c) {
            foreach (['X-Company-Id', 'X-User-Id', 'Authorization'] as $h) {
                $this->assertFalse($c->hasHeader($h), $h);
            }
        }
        $this->assertSame(['ticket' => 'abc', 'code' => 'c'], $calls[2]->data());
    }

    public function test_public_routes_are_throttled_separately(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => 'a', 'code' => 'b'])->assertOk();
        }
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => 'a', 'code' => 'b'])->assertStatus(429);
        $this->getJson('/api/v1/weixin/h5-entry?cid=1')->assertOk();
        $this->getJson('/api/v1/weixin/bind/test-entry?ticket=a')->assertOk();
    }

    public function test_company_service_down_gives_plain_words(): void
    {
        $this->companyDown = true;
        $r = $this->getJson('/api/v1/weixin/bind/test-entry?ticket=SECRET-TICKET')->assertStatus(503)->assertJsonPath('code', 'SERVICE_UNAVAILABLE');
        $this->assertStringNotContainsString('SECRET-TICKET', (string) $r->getContent());
    }

    public function test_authorize_url_passes_the_test_ticket(): void
    {
        $this->postJson('/api/v1/auth/wechat/authorize-url', ['company_id' => 7, 'redirect_uri' => 'https://site.test/m/', 'test_ticket' => 'TK'])->assertOk();
        $c = array_values(array_filter($this->calls, static fn ($r) => str_contains($r->url(), 'authorize-url')))[0];
        $this->assertSame('TK', $c->data()['test_ticket']);
    }

    /** 必修漏洞 3：按账号数输错次数在 users-service（LoginGuard）。网关要把来源带过去，它说锁了就原样返回 */
    public function test_bind_login_passes_the_source_and_the_lock_through(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->bindLogin('13800138701')->assertStatus(422);
        $c = array_values(array_filter($this->calls, static fn ($r) => str_contains($r->url(), 'oa-bindlogin')))[0];
        $this->assertSame('203.0.113.9', $c->header('X-Jdy2-Client-Ip')[0]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $c->header('X-Jdy2-Device')[0]);
        $this->bindReply = [['code' => 'AUTH_TOO_MANY_ATTEMPTS', 'message' => '密码输错次数过多'], 429];
        $this->bindLogin('13800138701')->assertStatus(429)->assertJsonPath('message', '密码输错次数过多');
    }

    /** 一个来源拿很多手机号各试一次，也要停 */
    public function test_bind_login_locks_the_ip(): void
    {
        config(['jdy2_guard.throttle_limits.oa_bind_ip_fails' => 5]);
        for ($i = 0; $i < 5; $i++) {
            $this->bindLogin('1380013880'.$i)->assertStatus(422);
        }
        $this->bindLogin('13800138809')->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->bindLogin('13800138809')->assertStatus(422);
    }

    /** 没试到密码的失败（票据过期、没打开自动登录）不占这个来源的次数 */
    public function test_failures_without_a_password_check_do_not_lock(): void
    {
        config(['jdy2_guard.throttle_limits.oa_bind_ip_fails' => 2]);
        foreach ([[['errors' => ['bind_ticket' => ['WECHAT_BIND_TICKET_INVALID']]], 422], [['code' => 'WECHAT_OA_LOGIN_DISABLED'], 403]] as $reply) {
            $this->bindReply = $reply;
            for ($i = 0; $i < 3; $i++) {
                $this->bindLogin('13800138703')->assertStatus($reply[1]);
            }
        }
    }

    public function test_writes_are_audited_without_the_body(): void
    {
        $secret = str_repeat('s', 32);
        $this->withHeaders(self::AUTH)->postJson('/api/v1/weixin/bind/credentials', ['appid' => 'wx0123456789abcdef', 'appsecret' => $secret, 'version' => 0])->assertOk();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/weixin/bind/menu', ['mode' => 'default', 'version' => 1])->assertOk();
        $this->withHeaders(self::AUTH)->postJson('/api/v1/weixin/bind/login', ['enabled' => false])->assertOk();
        $this->withHeaders(self::AUTH)->deleteJson('/api/v1/weixin/bind')->assertOk();
        $log = implode('', array_map('file_get_contents', glob($this->spool.'/*') ?: []));
        foreach (['credentials', 'menu', 'login', 'unbind'] as $a) {
            $this->assertStringContainsString('"weixin.bind.'.$a.'"', $log);
        }
        $this->assertStringNotContainsString($secret, $log);
    }
}
