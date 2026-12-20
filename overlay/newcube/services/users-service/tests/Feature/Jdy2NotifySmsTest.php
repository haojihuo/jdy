<?php

namespace Tests\Feature;

use App\Jdy2Notify\NotifySmsService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（合作伙伴 I 包）：内部通知短信接口 POST /api/v1/internal/jdy2/notify-sms。
 * 跑法：php vendor/bin/phpunit --filter Jdy2NotifySmsTest（需要 51-partner-users.mjs 打上 Provider 注册）。
 */
class Jdy2NotifySmsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/internal/jdy2/notify-sms';

    private const H = ['X-Notify-Token' => 'nt-test', 'Accept' => 'application/json'];

    /** @var list<ClientRequest> */
    private array $smsCalls = [];

    /** @var list<ClientRequest> */
    private array $billingCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy2_notify_sms.token' => 'nt-test',
            'jdy2_notify_sms.per_phone_hourly' => 10,
            'sms.driver' => 'smsbao',
            'sms.smsbao.user' => 'u',
            'sms.smsbao.password' => 'p',
            'sms.smsbao.endpoint' => 'http://sms.test/sms',
            'sms.smsbao.signature' => '测试签名',
            'jdy2_billing.enabled' => true,
            'jdy2_billing.url' => 'http://billing.test',
            'jdy2_billing.token' => 't',
        ]);
        $this->smsCalls = [];
        $this->billingCalls = [];
        Http::fake(function (ClientRequest $r) {
            if (str_contains($r->url(), 'sms.test')) {
                $this->smsCalls[] = $r;

                return Http::response('0', 200);
            }
            if (str_contains($r->url(), 'billing.test')) {
                $this->billingCalls[] = $r;

                return Http::response(['code' => 'OK', 'data' => []], 200);
            }

            return Http::response('unexpected', 500);
        });
    }

    public function test_token_required(): void
    {
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'x'])->assertStatus(403)->assertJson(['code' => 'NOTIFY_TOKEN_REQUIRED']);
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'x'], ['X-Notify-Token' => 'wrong'])->assertStatus(403);
        config(['jdy2_notify_sms.token' => '', 'services.internal.token' => '']);
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'x'], ['X-Notify-Token' => ''])->assertStatus(403);
        $this->assertSame([], $this->smsCalls);
    }

    public function test_internal_service_token_also_accepted(): void
    {
        config(['services.internal.token' => 'ist']);
        $this->postJson(self::URL, ['template' => 'ping', 'dry_run' => true], ['X-Internal-Service-Token' => 'ist'])->assertOk()->assertJson(['reason' => 'DRY_RUN']);
        $this->postJson(self::URL, ['template' => 'ping', 'dry_run' => true], ['X-Internal-Service-Token' => 'bad'])->assertStatus(403);
        config(['services.internal.token' => '']);
        $this->postJson(self::URL, ['template' => 'ping', 'dry_run' => true], ['X-Internal-Service-Token' => ''])->assertStatus(403);
    }

    public function test_not_configured_returns_sent_false(): void
    {
        config(['sms.driver' => 'log']);
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'x', 'vars' => ['title' => 'a']], self::H)
            ->assertOk()->assertJson(['sent' => false, 'reason' => 'NOT_CONFIGURED', 'data' => ['sent' => false, 'reason' => 'NOT_CONFIGURED']]);
        config(['sms.driver' => 'smsbao', 'sms.smsbao.password' => '']);
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'x'], self::H)->assertOk()->assertJson(['reason' => 'NOT_CONFIGURED']);
        $this->assertSame([], $this->smsCalls);
    }

    public function test_sends_rendered_template_without_billing_for_platform_notice(): void
    {
        config(['jdy2_notify_sms.templates' => ['PARTNER_DUE' => '您的伙伴年费将于{date}到期：{name}', 'default' => '{title}']]);
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'PARTNER_DUE', 'vars' => ['date' => '12-31', 'name' => '【伪造签名】某公司']], self::H)
            ->assertOk()->assertJson(['sent' => true, 'segments' => 1]);
        $this->assertCount(1, $this->smsCalls);
        $q = [];
        parse_str((string) parse_url($this->smsCalls[0]->url(), PHP_URL_QUERY), $q);
        $this->assertSame('13800000000', $q['m']);
        $this->assertSame('【测试签名】您的伙伴年费将于12-31到期：伪造签名某公司', $q['c']);
        $this->assertSame([], $this->billingCalls, '平台通知（不带 bill_company_id）不计企业额度');
    }

    public function test_bill_company_records_sms_usage(): void
    {
        $this->postJson(self::URL, ['phone' => '13800000000', 'template' => 'any', 'vars' => ['title' => '你有一条新的合作请求'], 'bill_company_id' => 12, 'ref_id' => 'outbox-9'], self::H)
            ->assertOk()->assertJson(['sent' => true]);
        $this->assertCount(1, $this->billingCalls);
        $b = $this->billingCalls[0];
        $this->assertSame('sms', $b['meter']);
        $this->assertSame(1, $b['qty']);
        $this->assertSame(['12'], $b->header('X-Company-Id'));
    }

    public function test_user_id_lookup_and_no_phone(): void
    {
        $u = User::query()->forceCreate(['username' => 'n1', 'email' => 'n1@example.test', 'mobile' => '13911112222', 'name' => 'n', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->postJson(self::URL, ['user_id' => $u->id, 'template' => 'x', 'vars' => ['title' => 't']], self::H)->assertOk()->assertJson(['sent' => true]);
        parse_str((string) parse_url($this->smsCalls[0]->url(), PHP_URL_QUERY), $q);
        $this->assertSame('13911112222', $q['m']);

        $this->postJson(self::URL, ['user_id' => 999999, 'template' => 'x'], self::H)->assertOk()->assertJson(['sent' => false, 'reason' => 'NO_PHONE']);
        $this->postJson(self::URL, ['template' => 'x'], self::H)->assertStatus(422);
    }

    public function test_provider_rejection_and_rate_limit(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(['sms.test/*' => Http::response('41', 200)]);
        $this->postJson(self::URL, ['phone' => '13800000001', 'template' => 'x'], self::H)->assertOk()->assertJson(['sent' => false, 'reason' => 'SEND_FAILED', 'detail' => '余额不足']);

        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        Http::fake(['sms.test/*' => Http::response('0', 200)]);
        config(['jdy2_notify_sms.per_phone_hourly' => 2]);
        $this->postJson(self::URL, ['phone' => '13800000002', 'template' => 'x'], self::H)->assertJson(['sent' => true]);
        $this->postJson(self::URL, ['phone' => '13800000002', 'template' => 'x'], self::H)->assertJson(['sent' => true]);
        $this->postJson(self::URL, ['phone' => '13800000002', 'template' => 'x'], self::H)->assertJson(['sent' => false, 'reason' => 'RATE_LIMITED']);
    }

    public function test_dry_run_reports_configured(): void
    {
        $this->postJson(self::URL, ['template' => 'ping', 'dry_run' => true], self::H)->assertOk()->assertJson(['sent' => false, 'reason' => 'DRY_RUN', 'configured' => true]);
        $this->assertSame([], $this->smsCalls);
    }

    public function test_segments(): void
    {
        $this->assertSame(1, NotifySmsService::segments(str_repeat('字', 70)));
        $this->assertSame(2, NotifySmsService::segments(str_repeat('字', 71)));
    }
}
