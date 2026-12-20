<?php

namespace Tests\Modules\Referral;

use App\Modules\Coop\Ports\CompanyPort;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Referral\Binding\Ports\CentralPort;
use App\Modules\Referral\Contracts\ReferralLinks;
use Carbon\CarbonImmutable;
use Database\Seeders\CoopSeeder;
use Illuminate\Testing\TestResponse;
use Tests\Modules\Coop\Fakes\FakeCompanyPort;
use Tests\Modules\Core\CoreTestCase;

/**
 * PR 包测试基类：Core 种子 + 假 billing（CoreTestCase）+ Coop 种子；中心只读库换成 FakeCentral，Coop 的 CompanyPort 换成假实现。
 * 推广开关默认打开（关开关的用例自己改）；「有效客户」不查 billing 付费。时间固定在 2026-12-14 10:00（北京时间）。
 */
abstract class ReferralTestCase extends CoreTestCase
{
    protected FakeCentral $central;

    protected FakeCompanyPort $coopCompanies;

    protected const LANDING = '/m/#/pages/invite/index';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'Asia/Shanghai'));
        $this->seed(CoopSeeder::class);
        Cfg::flush();
        config([
            'referral.enabled' => true,
            'referral.public_base' => 'jdy.example.com',
            'referral.effective_paid' => false,
            'referral.effective_active_days' => 3,
            'referral.company_within_days' => 7,
        ]);
        $this->central = new FakeCentral();
        $this->app->instance(CentralPort::class, $this->central);
        $this->coopCompanies = new FakeCompanyPort();
        $this->app->instance(CompanyPort::class, $this->coopCompanies);
    }

    protected function tearDown(): void
    {
        Cfg::flush();
        parent::tearDown();
    }

    /** 建一个有效服务商（企业主体），返回 [subject_id, membership_id, 当前邀请码] */
    protected function partner(int $companyId = 100): array
    {
        $mid = $this->activeMembership($companyId);
        $sid = $this->subjectId($mid);

        return [$sid, $mid, (string) app(ReferralLinks::class)->activeCode($sid)];
    }

    protected function scan(string $code, ?string $s = null, string $ip = '10.0.0.1', string $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Mobile MicroMessenger/8.0'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['User-Agent' => $ua])
            ->get('/api/v1/partner-public/referral/r/'.$code.($s !== null ? '?s='.$s : ''));
    }

    /** 扫码拿到票据原文 */
    protected function ticket(string $code, ?string $s = null, string $ip = '10.0.0.1'): string
    {
        $res = $this->scan($code, $s, $ip);
        $res->assertStatus(302);
        $loc = (string) $res->headers->get('Location');
        $this->assertStringStartsWith(self::LANDING.'?t=', $loc);

        return substr($loc, strlen(self::LANDING.'?t='));
    }

    /** 网关：注册成功 → attach-user（用户在中心库里的注册时间 = 现在） */
    protected function register(int $userId, string $ticket, ?string $mobile = null): TestResponse
    {
        $this->central->addUser($userId, now()->toDateTimeString(), $mobile);

        return $this->postJson('/api/v1/internal/partner/referral/attach-user', ['ticket' => $ticket, 'user_id' => $userId], $this->internal());
    }

    /** 网关：create-enterprise 成功 → bind（企业在中心库里的创建时间 = 现在） */
    protected function createCompany(int $userId, int $companyId, ?string $ticket = null): TestResponse
    {
        $this->central->addCompany($companyId, $userId, now()->toDateTimeString());

        return $this->bindCall($userId, $companyId, $ticket);
    }

    protected function bindCall(int $userId, int $companyId, ?string $ticket = null): TestResponse
    {
        return $this->postJson('/api/v1/internal/partner/referral/bind', array_filter(['user_id' => $userId, 'company_id' => $companyId, 'ticket' => $ticket]), $this->internal());
    }

    protected function assertResult(TestResponse $res, string $result, ?string $reason = null): void
    {
        $res->assertOk();
        $this->assertSame($result, $res->json('data.result'), (string) json_encode($res->json('data'), JSON_UNESCAPED_UNICODE));
        if ($reason !== null) {
            $this->assertSame($reason, $res->json('data.reason'));
        }
    }
}
