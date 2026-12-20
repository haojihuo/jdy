<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2ReferralSpool;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * PR2 包：注册模式开关（JDY2_REGISTER_MODE）+ 注册 / 建企业链路的推广票据捕获（Jdy2ReferralCapture）+ spool 重投。
 * 跑法（网关目录下）：php vendor/bin/phpunit --filter Jdy2ReferralCaptureTest。users / partner 用 Http::fake 假装。
 */
class Jdy2ReferralCaptureTest extends TestCase
{
    private const TICKET = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde';

    private const OTHER = 'ZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ';

    private const AUTH = ['Authorization' => 'Bearer 9|prelogin', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $users = [];

    /** @var list<ClientRequest> */
    private array $partner = [];

    /** partner.stub 的应答方式：up | down | 500 */
    private string $partnerMode = 'up';

    /** ticket-check 认为有效的票据 */
    private array $validTickets = [self::TICKET];

    private string $spool;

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
        $this->spool = sys_get_temp_dir().'/jdy2-ref-spool-'.bin2hex(random_bytes(4));
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.partner_url' => 'http://partner.stub',
            'atomic.partner_internal_token' => 'pint-token',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_guard.throttle' => 'off',
            'jdy2_guard.register_mode' => 'invite_only',
            'jdy2_guard.public_sms_flows' => false,
            'jdy2_referral.capture' => true,
            'jdy2_referral.async' => false,
            'jdy2_referral.check_cache_ttl' => 0,
            'jdy2_referral.spool_dir' => $this->spool,
        ]);
        $this->users = [];
        $this->partner = [];
        $this->fake();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->spool);
        parent::tearDown();
    }

    private function fake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(function (ClientRequest $r) {
            $url = $r->url();
            if (str_contains($url, 'users.stub')) {
                if (str_contains($url, '/auth/me')) {
                    return Http::response(['user_id' => 77, 'company_id' => null, 'username' => '13800138001', 'identity' => ''], 200);
                }
                $this->users[] = $r;
                if (str_contains($url, '/auth/sms/register')) {
                    return ($r->data()['code'] ?? '') === '000000'
                        ? Http::response(['code' => 'SMS_CODE_INVALID', 'message' => '验证码错误或已失效'], 422)
                        : Http::response(['user_id' => 77, 'username' => '13800138001', 'mobile' => '13800138001'], 201);
                }
                if (str_contains($url, '/auth/create-enterprise')) {
                    return Http::response(['user_id' => 77, 'company_id' => 501, 'company_name' => '测试', 'token' => 'x', 'token_type' => 'Bearer'], 201);
                }
                if (str_contains($url, '/auth/sms/options')) {
                    return Http::response(['sms_login' => false, 'sms_reset_password' => false, 'sms_register' => true, 'channel_ready' => true], 200);
                }

                return Http::response(['message' => '如该手机号未注册，将收到短信验证码'], 200);
            }
            if (str_contains($url, 'partner.stub')) {
                $this->partner[] = $r;
                if ($this->partnerMode === 'down') {
                    throw new ConnectionException('down');
                }
                if ($this->partnerMode === '500') {
                    return Http::response(['code' => 'ERR'], 500);
                }
                if (str_contains($url, 'ticket-check')) {
                    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                    $ok = in_array($q['ticket'] ?? '', $this->validTickets, true);

                    return Http::response(['code' => 'OK', 'data' => $ok ? ['valid' => true, 'partner_display_name' => 'XX科技'] : ['valid' => false, 'reason' => 'ticket_expired']]);
                }
                if (str_contains($url, 'attach-user')) {
                    return Http::response(['code' => 'OK', 'data' => ['result' => 'attached', 'reason' => null]]);
                }

                return Http::response(['code' => 'OK', 'data' => ['result' => 'bound', 'reason' => null]]);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return list<ClientRequest> */
    private function partnerCalls(string $op): array
    {
        return array_values(array_filter($this->partner, fn (ClientRequest $r) => str_contains($r->url(), '/referral/'.$op)));
    }

    private function register(array $extra = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/sms/register', $extra + ['mobile' => '13800138001', 'code' => '123456', 'password' => 'abc123'], $headers);
    }

    // ---------- 注册模式 ----------

    public function test_register_mode_config_defaults_closed(): void
    {
        $read = static function (?string $v): string {
            $old = getenv('JDY2_REGISTER_MODE');
            $v === null ? putenv('JDY2_REGISTER_MODE') : putenv('JDY2_REGISTER_MODE='.$v);
            $v === null ? (function () { unset($_ENV['JDY2_REGISTER_MODE'], $_SERVER['JDY2_REGISTER_MODE']); })() : ($_ENV['JDY2_REGISTER_MODE'] = $_SERVER['JDY2_REGISTER_MODE'] = $v);
            try {
                return (string) (require base_path('config/jdy2_guard.php'))['register_mode'];
            } finally {
                $old === false ? putenv('JDY2_REGISTER_MODE') : putenv('JDY2_REGISTER_MODE='.$old);
                unset($_ENV['JDY2_REGISTER_MODE'], $_SERVER['JDY2_REGISTER_MODE']);
            }
        };
        $this->assertSame('closed', $read(null));
        $this->assertSame('closed', $read(''));
        $this->assertSame('closed', $read('bogus'));
        $this->assertSame('closed', $read('on'));
        $this->assertSame('invite_only', $read(' Invite_Only '));
        $this->assertSame('open', $read('open'));

        // 配置键缺失 = closed
        config(['jdy2_guard' => array_diff_key((array) config('jdy2_guard'), ['register_mode' => true])]);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(403)->assertJsonPath('code', 'REGISTER_CLOSED');
        $this->assertSame([], $this->users);
    }

    public function test_closed_blocks_new_register_and_register_code_only(): void
    {
        config(['jdy2_guard.register_mode' => 'closed']);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(403)->assertJsonPath('code', 'REGISTER_CLOSED');
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'register', 'ref_ticket' => self::TICKET])
            ->assertStatus(403)->assertJsonPath('code', 'REGISTER_CLOSED');
        $this->assertSame([], $this->users);
        // 登录 / 找回密码的发码不受影响
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'login'])->assertOk();
        $this->assertSame([], $this->partner);
    }

    public function test_public_sms_flows_on_does_not_open_register(): void
    {
        config(['jdy2_guard.register_mode' => 'closed', 'jdy2_guard.public_sms_flows' => true]);
        $this->register()->assertStatus(403)->assertJsonPath('code', 'REGISTER_CLOSED');
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'register'])->assertStatus(403);
        // 上游老入口：哪个开关都打不开
        foreach (['closed', 'invite_only', 'open'] as $mode) {
            config(['jdy2_guard.register_mode' => $mode]);
            $this->postJson('/api/v1/auth/register', ['username' => 'abc', 'mobile' => '13800138001', 'code' => '123456', 'password' => 'abc123', 'ref_ticket' => self::TICKET])
                ->assertStatus(403)->assertJsonPath('code', 'PUBLIC_SMS_FLOW_CLOSED');
            $this->postJson('/api/v1/auth/sms/send', ['mobile' => '13800138001', 'scene' => 'register', 'ref_ticket' => self::TICKET])
                ->assertStatus(403)->assertJsonPath('code', 'PUBLIC_SMS_FLOW_CLOSED');
        }
        $this->assertSame([], $this->users);
        // AUTH_PUBLIC_SMS_FLOWS 仍然管找回密码
        config(['jdy2_guard.public_sms_flows' => false]);
        $this->postJson('/api/v1/auth/sms/send', ['mobile' => '13800138001', 'scene' => 'reset_password'])
            ->assertStatus(403)->assertJsonPath('code', 'PUBLIC_SMS_FLOW_CLOSED');
    }

    public function test_invite_only_requires_valid_ticket(): void
    {
        // 不带票
        $this->register()->assertStatus(403)->assertJsonPath('code', 'REGISTER_INVITE_ONLY');
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'register'])
            ->assertStatus(403)->assertJsonPath('code', 'REGISTER_INVITE_ONLY');
        // 格式不对的票 = 没带（不去问 partner）
        $this->register(['ref_ticket' => 'short'])->assertStatus(403)->assertJsonPath('code', 'REGISTER_INVITE_ONLY');
        $this->assertSame([], $this->partner);
        // 假票（格式对，partner 说无效 / 过期）
        $this->register(['ref_ticket' => self::OTHER])->assertStatus(403)->assertJsonPath('code', 'REGISTER_INVITE_INVALID');
        // partner 不可用 → fail-closed
        $this->partnerMode = 'down';
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(503)->assertJsonPath('code', 'REGISTER_INVITE_UNAVAILABLE');
        $this->partnerMode = '500';
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(503);
        // 口令没配 → 同样拒
        $this->partnerMode = 'up';
        config(['atomic.partner_internal_token' => '']);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(503);
        $this->assertSame([], $this->users);
    }

    public function test_invite_only_valid_ticket_registers_and_attaches_user(): void
    {
        $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => 'register', 'ref_ticket' => self::TICKET])->assertOk();
        $res = $this->register(['ref_ticket' => self::TICKET], ['User-Agent' => 'UA-test']);
        $res->assertStatus(201)->assertJsonPath('user_id', 77);

        // 转给 users-service 的请求体里没有 ref_ticket
        $this->assertCount(2, $this->users);
        foreach ($this->users as $r) {
            $this->assertArrayNotHasKey('ref_ticket', $r->data());
        }
        $this->assertSame(['mobile', 'code', 'password'], array_keys($this->users[1]->data()));

        $attach = $this->partnerCalls('attach-user');
        $this->assertCount(1, $attach);
        $this->assertSame(self::TICKET, $attach[0]->data()['ticket']);
        $this->assertSame(77, $attach[0]->data()['user_id']);
        $this->assertSame('UA-test', $attach[0]->data()['user_agent']);
        $this->assertSame('pint-token', $attach[0]->header('X-Partner-Internal-Token')[0]);
        $this->assertSame('gateway', $attach[0]->header('X-Service-Name')[0]);
    }

    public function test_ticket_via_header(): void
    {
        $this->register([], ['X-Jdy2-Ref' => self::TICKET])->assertStatus(201);
        $this->assertCount(1, $this->partnerCalls('attach-user'));
    }

    public function test_failed_register_does_not_attach(): void
    {
        $this->register(['ref_ticket' => self::TICKET, 'code' => '000000'])->assertStatus(422);
        $this->assertSame([], $this->partnerCalls('attach-user'));
    }

    public function test_open_mode_without_ticket_registers_without_attach(): void
    {
        config(['jdy2_guard.register_mode' => 'open']);
        $this->register()->assertStatus(201);
        $this->assertSame([], $this->partner);
        // open 下带票照样挂（不问 ticket-check）
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(201);
        $this->assertSame([], $this->partnerCalls('ticket-check'));
        $this->assertCount(1, $this->partnerCalls('attach-user'));
    }

    public function test_capture_off_still_strips_field(): void
    {
        config(['jdy2_referral.capture' => false]);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(201);
        $this->assertArrayNotHasKey('ref_ticket', end($this->users)->data());
        $this->assertSame([], $this->partnerCalls('attach-user'));
    }

    // ---------- 建企业 ----------

    public function test_create_enterprise_binds_with_ticket_and_strips_field(): void
    {
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => '测试企业', 'code' => 'c1', 'ref_ticket' => self::TICKET], self::AUTH)
            ->assertStatus(201)->assertJsonPath('company_id', 501);
        $forward = array_values(array_filter($this->users, fn ($r) => str_contains($r->url(), 'create-enterprise')));
        $this->assertCount(1, $forward);
        $this->assertArrayNotHasKey('ref_ticket', $forward[0]->data());
        $bind = $this->partnerCalls('bind');
        $this->assertCount(1, $bind);
        $this->assertSame(['user_id' => 77, 'company_id' => 501, 'ticket' => self::TICKET], array_intersect_key($bind[0]->data(), ['user_id' => 1, 'company_id' => 1, 'ticket' => 1]));
    }

    public function test_create_enterprise_without_ticket_still_calls_bind(): void
    {
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => '测试企业', 'code' => 'c1'], self::AUTH)->assertStatus(201);
        $bind = $this->partnerCalls('bind');
        $this->assertCount(1, $bind);
        $this->assertArrayNotHasKey('ticket', $bind[0]->data());
    }

    // ---------- 失败 → spool → 重投 ----------

    public function test_partner_down_never_breaks_main_flow_and_spool_retries(): void
    {
        $this->partnerMode = 'down';
        config(['jdy2_guard.register_mode' => 'open']);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(201);
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => '测试企业', 'code' => 'c1', 'ref_ticket' => self::TICKET], self::AUTH)->assertStatus(201);

        $files = glob($this->spool.'/pending-*.jsonl');
        $this->assertCount(1, $files, implode(',', array_map('basename', glob($this->spool.'/*') ?: [])));
        $this->assertSame('640', substr(sprintf('%o', fileperms($files[0])), -3));
        $rows = array_map(fn ($l) => json_decode($l, true), file($files[0], FILE_IGNORE_NEW_LINES));
        $this->assertSame(['attach-user', 'bind'], array_column($rows, 'op'));

        // 还连不上：留着，attempts +1；本轮第二条不再逐条等超时
        $before = count($this->partner);
        $s = Jdy2ReferralSpool::flush(true);
        $this->assertSame(['sent' => 0, 'retried' => 2, 'dropped' => 0, 'files' => 1], $s);
        $this->assertSame($before + 1, count($this->partner));
        $rows = array_map(fn ($l) => json_decode($l, true), file(glob($this->spool.'/pending-*.jsonl')[0], FILE_IGNORE_NEW_LINES));
        $this->assertSame([2, 2], array_column($rows, 'attempts'));

        // 恢复：投出去，文件删掉
        $this->partnerMode = 'up';
        $this->artisan('jdy2:referral-spool-flush', ['--all' => true])->assertExitCode(0);
        $this->assertSame([], glob($this->spool.'/pending-*.jsonl'));
        // attach-user：首次（失败）+ 第一轮重投（失败）+ 第二轮（成功）；bind：首次（失败）+ 第二轮（成功），第一轮因 partner 不通没试
        $this->assertCount(3, array_filter($this->partnerCalls('attach-user'), fn ($r) => ($r->data()['ticket'] ?? '') === self::TICKET));
        $this->assertCount(2, $this->partnerCalls('bind'));
    }

    public function test_spool_drops_entries_older_than_max_age_and_skips_current_minute(): void
    {
        config(['jdy2_referral.spool_max_age_days' => 7]);
        Jdy2ReferralSpool::append(['op' => 'bind', 'body' => ['user_id' => 1, 'company_id' => 2], 'attempts' => 3, 'first_at' => time() - 8 * 86400]);
        // 当前分钟的文件默认不处理
        $this->assertSame(['sent' => 0, 'retried' => 0, 'dropped' => 0, 'files' => 0], Jdy2ReferralSpool::flush());
        $this->assertSame(['sent' => 0, 'retried' => 0, 'dropped' => 1, 'files' => 1], Jdy2ReferralSpool::flush(true));
        $this->assertSame([], $this->partner);
    }

    public function test_partner_500_on_bind_goes_to_spool(): void
    {
        $this->partnerMode = '500';
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => '测试企业', 'code' => 'c1'], self::AUTH)->assertStatus(201);
        $this->assertCount(1, glob($this->spool.'/pending-*.jsonl'));
    }

    public function test_partner_not_configured_skips_without_spool(): void
    {
        config(['atomic.partner_internal_token' => '', 'jdy2_guard.register_mode' => 'open']);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(201);
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => '测试企业', 'code' => 'c1'], self::AUTH)->assertStatus(201);
        $this->assertSame([], $this->partner);
        $this->assertSame([], glob($this->spool.'/pending-*.jsonl') ?: []);
    }

    // ---------- options / 路由 ----------

    public function test_options_carry_gateway_register_mode(): void
    {
        $this->getJson('/api/v1/auth/sms/options')->assertOk()->assertJson(['register_mode' => 'invite_only', 'sms_register' => true]);
        config(['jdy2_guard.register_mode' => 'closed']);
        $this->getJson('/api/v1/auth/sms/options')->assertOk()->assertJson(['register_mode' => 'closed', 'sms_register' => false]);
    }

    public function test_register_route_is_public(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/v1/auth/sms/register');
        $this->assertNotNull($route);
        foreach ($route->gatherMiddleware() as $mw) {
            $this->assertStringNotContainsString('users.service.token.auth', (string) $mw);
        }
    }

    // ---------- RP 复核修复 ----------

    /** R-11：scene 里夹 NUL / 空白，守卫按转发时同样 trim 后的值判断 */
    public function test_scene_with_nul_or_spaces_still_gated(): void
    {
        foreach (["register\0", " register ", "register\n"] as $scene) {
            $this->postJson('/api/v1/auth/sms/code', ['mobile' => '13800138001', 'scene' => $scene])
                ->assertStatus(403)->assertJsonPath('code', 'REGISTER_INVITE_ONLY');
        }
        $this->assertSame([], $this->users);
    }

    /** R-12：注册成功后清掉 ticket-check 缓存，同一张票据不能在缓存期内再注册 */
    public function test_successful_register_forgets_cached_ticket_check(): void
    {
        config(['jdy2_referral.check_cache_ttl' => 60]);
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(201);
        $this->validTickets = [];   // partner 侧票据已挂人，不再有效
        $this->register(['ref_ticket' => self::TICKET])->assertStatus(403)->assertJsonPath('code', 'REGISTER_INVITE_INVALID');
    }

    /** R-13：valid 只认真布尔 true */
    public function test_ticket_check_valid_must_be_real_true(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(['partner.stub/*' => Http::response(['code' => 'OK', 'data' => ['valid' => 'false']])]);
        $this->assertFalse(\App\Support\Jdy2\Jdy2ReferralClient::ticketCheck(self::TICKET)['valid']);
    }

    /** R-14：spool 文件一建出来就是 0640 */
    public function test_spool_file_created_with_0640(): void
    {
        $this->partnerMode = 'down';
        $this->postJson('/api/v1/auth/create-enterprise', ['name' => '测试企业', 'code' => 'c1', 'ref_ticket' => self::TICKET], self::AUTH)->assertStatus(201);
        $files = glob($this->spool.'/pending-*.jsonl') ?: [];
        $this->assertNotEmpty($files);
        $this->assertSame('0640', substr(sprintf('%o', fileperms($files[0])), -4));
    }
}
