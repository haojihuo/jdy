<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\CompanyDirectory;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MailSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Jdy2\OpsClient\SameStaff;
use Tests\TestCase;

/** 上线准备（product/32 C1）：发信邮箱、第二个审核人、演练用测试企业 */
class LaunchPrepTest extends TestCase
{
    private const PASS = 'abcdefghijklmnop-authcode';

    protected function setUp(): void
    {
        parent::setUp();
        config(['partner.launch.mail_transport' => 'array', 'partner.dual_review_post' => 'PARTNER_REVIEW', 'partner.system_operator_id' => 1]);
        $this->app->instance(CompanyDirectory::class, new class extends CompanyDirectory
        {
            public function enabled(): bool
            {
                return true;
            }

            public function company(int $companyId): ?array
            {
                return match ($companyId) {
                    88 => ['id' => 88, 'name' => '演练测试企业', 'status' => 'active'],
                    89 => ['id' => 89, 'name' => '停用企业', 'status' => 'suspended'],
                    default => null,
                };
            }

            public function admins(int $companyId): ?array
            {
                return [['user_id' => 1, 'name' => '系统', 'super' => true], ['user_id' => 900, 'name' => '甲', 'super' => true], ['user_id' => 901, 'name' => '乙', 'super' => false], ['user_id' => 902, 'name' => '乙的小号', 'super' => false]];
            }
        });
    }

    protected function tearDown(): void
    {
        SameStaff::useMap(null);
        parent::tearDown();
    }

    private function mail(array $o = []): array
    {
        return $o + ['host' => 'smtp.example.com', 'port' => '465', 'username' => 'notice@example.com', 'password' => self::PASS, 'from_address' => 'notice@example.com', 'from_name' => '平台通知'];
    }

    private function saveMail(int $version = 0, array $o = []): int
    {
        return $this->putJson('/api/v1/launch/MAIL', ['version' => $version, 'values' => $this->mail($o)], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED')->json('data.version');
    }

    public function test_mail_fill_test_and_used_by_notifications_without_leaking_password(): void
    {
        $lines = [];
        Log::listen(function ($m) use (&$lines): void {
            $lines[] = $m->message.json_encode($m->context);
        });
        $this->getJson('/api/v1/launch', $this->admin())->assertOk()->assertJsonPath('data.items.0.state', 'EMPTY');
        $v = $this->saveMail();
        app(MailSettings::class)->apply();
        $this->assertNotSame('smtp.example.com', config('mail.mailers.smtp.host'), '没测过的不能用来发通知');
        $r = $this->postJson('/api/v1/launch/MAIL/test', ['version' => $v, 'to' => 'other@example.com', 'email' => 'other@example.com'], $this->admin() + ['X-Operator-Email' => '13800000000@provision.newcube.local'])
            ->assertOk()->assertJsonPath('data.passed', true)->assertJsonPath('data.state', 'OK');
        $this->assertStringContainsString('发信邮箱自己', $r->json('data.message'));
        app(MailSettings::class)->apply();
        $this->assertSame(['smtp', 'smtp.example.com', 'smtps', 'notice@example.com'], [config('mail.default'), config('mail.mailers.smtp.host'), config('mail.mailers.smtp.scheme'), config('partner.notify.mail_from')]);

        $all = $r->getContent().$this->getJson('/api/v1/launch', $this->admin())->getContent().implode('', $lines)
            .DB::table('launch_config_revisions')->get()->toJson().DB::table('pt_audit_logs')->get()->toJson();
        $this->assertStringNotContainsString(self::PASS, $all);
        $this->assertStringContainsString('no••••@example.com', $this->getJson('/api/v1/launch', $this->admin())->json('data.items.0.fields.username.text'));

        // 停用：通知走「没配置 = 不发」，不会用旧密码
        $ver = (int) DB::table('launch_configs')->where('item', 'MAIL')->value('version');
        $this->postJson('/api/v1/launch/MAIL/disable', ['version' => $ver], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED');
        app(MailSettings::class)->apply();
        $this->assertSame('', config('mail.mailers.smtp.host'));
    }

    public function test_probe_sends_exactly_one_mail_to_self_only(): void
    {
        $got = [];
        $this->app['events']->listen(\Illuminate\Mail\Events\MessageSent::class, function ($e) use (&$got): void {
            foreach ($e->message->getTo() as $a) {
                $got[] = $a->getAddress();
            }
        });
        $this->postJson('/api/v1/launch/MAIL/test', ['version' => $this->saveMail()], $this->admin() + ['X-Operator-Email' => 'me@example.com'])->assertOk();
        $this->assertSame(['me@example.com'], $got);
    }

    public function test_mail_failure_keeps_old_and_explains(): void
    {
        $this->postJson('/api/v1/launch/MAIL/test', ['version' => $this->saveMail()], $this->admin())->assertJsonPath('data.state', 'OK');
        $active = DB::table('launch_configs')->where('item', 'MAIL')->value('active_rev_id');
        $ver = (int) DB::table('launch_configs')->where('item', 'MAIL')->value('version');
        // 换服务器不重填授权码：拒绝（不能把旧密码发给新服务器）
        $this->putJson('/api/v1/launch/MAIL', ['version' => $ver, 'values' => $this->mail(['host' => 'smtp.other.com', 'password' => ''])], $this->admin())->assertStatus(422)->assertJsonPath('data.errors.password', '换了服务器或登录邮箱，请重新填写授权码');
        $v = $this->saveMail($ver, ['host' => 'localhost.localdomain', 'port' => '1']);
        config(['partner.launch.mail_transport' => 'smtp']);
        $this->postJson('/api/v1/launch/MAIL/test', ['version' => $v], $this->admin())->assertOk()->assertJsonPath('data.passed', false)->assertJsonPath('data.state', 'PROBLEM')->assertJsonPath('data.code', 'UNREACHABLE');
        $this->assertEquals($active, DB::table('launch_configs')->where('item', 'MAIL')->value('active_rev_id'));
    }

    public function test_only_super_admin_and_second_editor_conflicts(): void
    {
        $ordinary = $this->gw(1, 901, 'admin', true);
        $this->getJson('/api/v1/launch', $ordinary)->assertOk();
        $this->putJson('/api/v1/launch/MAIL', ['version' => 0, 'values' => $this->mail()], $ordinary)->assertStatus(403);
        $this->postJson('/api/v1/launch/reviewer', ['user_id' => 901], $ordinary)->assertStatus(403);
        $this->getJson('/api/v1/launch', $this->gw(5))->assertStatus(403);
        $this->saveMail();
        $this->putJson('/api/v1/launch/MAIL', ['version' => 0, 'values' => $this->mail(['from_name' => '另一个'])], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'LAUNCH_CONFLICT');
    }

    public function test_reviewer_card_needs_two_real_people(): void
    {
        $state = fn () => $this->getJson('/api/v1/launch', $this->admin())->assertOk()->json('data.items.1.state');
        DB::table('pf_review_post_members')->delete();
        $this->assertSame('EMPTY', $state());
        $this->postJson('/api/v1/launch/reviewer', ['user_id' => 901], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED');
        $this->postJson('/api/v1/launch/reviewer', ['user_id' => 901], $this->admin())->assertOk();
        $this->assertFalse(DualReview::postStatus()['enough']);
        // 同一个人的另一个账号不算第二个人
        SameStaff::useMap([901 => 7, 902 => 7]);
        // 没登记为员工的不能审，也不算数
        $r = $this->postJson('/api/v1/launch/reviewer', ['user_id' => 900], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED')->assertJsonPath('data.people', 1);
        $this->assertStringContainsString('没有登记为平台员工', $r->json('data.message'));
        $this->deleteJson('/api/v1/launch/reviewer', ['user_id' => 900], $this->admin())->assertOk();
        SameStaff::useMap([900 => 9, 901 => 7, 902 => 7]);
        $this->postJson('/api/v1/launch/reviewer', ['user_id' => 902], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED')->assertJsonPath('data.people', 1);
        // 不是平台管理员的选不了
        $this->postJson('/api/v1/launch/reviewer', ['user_id' => 12345], $this->admin())->assertStatus(422)->assertJsonPath('code', 'NOT_PLATFORM_ADMIN');
        $this->postJson('/api/v1/launch/reviewer', ['user_id' => 900], $this->admin())->assertOk()->assertJsonPath('data.state', 'OK');
        $this->assertTrue(DualReview::postStatus()['enough']);
        $this->deleteJson('/api/v1/launch/reviewer', ['user_id' => 900], $this->admin())->assertOk()->assertJsonPath('data.state', 'UNTESTED');
        $this->assertDatabaseHas('pt_audit_logs', ['action' => 'launch.reviewer_add']);
    }

    public function test_test_company(): void
    {
        foreach ([1 => '不能用平台', 89 => '不是正常', 777 => '没有找到'] as $id => $msg) {
            $r = $this->putJson('/api/v1/launch/TEST_COMPANY', ['version' => 0, 'values' => ['company_id' => $id]], $this->admin())->assertStatus(422);
            $this->assertStringContainsString($msg, $r->json('data.errors.company_id'));
        }
        $v = $this->putJson('/api/v1/launch/TEST_COMPANY', ['version' => 0, 'values' => ['company_id' => 88]], $this->admin())->assertOk()->assertJsonPath('data.fields.company_name.text', '演练测试企业')->json('data.version');
        $this->artisan('partner:launch-value', ['name' => 'test_company_id'])->doesntExpectOutput('88');
        $this->postJson('/api/v1/launch/TEST_COMPANY/test', ['version' => $v], $this->admin())->assertOk()->assertJsonPath('data.state', 'OK');
        $this->artisan('partner:launch-value', ['name' => 'test_company_id'])->expectsOutput('88')->assertSuccessful();
        $this->artisan('partner:launch-value', ['name' => 'smtp_password'])->assertFailed();
    }
}
