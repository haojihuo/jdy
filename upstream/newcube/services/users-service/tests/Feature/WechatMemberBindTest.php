<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WechatMemberBindTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_ID = 12;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.company.url' => 'http://company.test',
            'wechat.open_platform.app_id' => 'wx_open_app_id',
            'wechat.open_platform.secret' => 'wx_open_secret',
            'wechat.open_platform.timeout' => 5,
        ]);
    }

    public function test_member_bind_ticket_and_confirm_binds_target_user(): void
    {
        Http::fake([
            'http://company.test/api/v1/org/internal/platform-users/5/profile' => Http::response([
                'user_id' => 5,
                'display_name' => '管理员',
                'permission_level' => 'admin',
            ]),
            'http://company.test/api/v1/org/internal/platform-users/8/profile' => Http::response([
                'user_id' => 8,
                'display_name' => '目标成员',
                'permission_level' => 'employee',
            ]),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-delegate-openid',
                'unionid' => 'u-delegate-unionid',
            ]),
        ]);

        $operator = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        $target = User::factory()->create([
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
            'mobile' => '13893257615',
        ]);

        UserCompany::query()->create([
            'user_id' => $operator->id,
            'company_id' => self::COMPANY_ID,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
        ]);
        UserCompany::query()->create([
            'user_id' => $target->id,
            'company_id' => self::COMPANY_ID,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
        ]);

        $token = $operator->createToken('auth', ['*']);
        $token->accessToken->company_id = self::COMPANY_ID;
        $token->accessToken->save();
        Sanctum::actingAs($operator);

        $ticketResponse = $this->postJson('/api/v1/auth/wechat/member-bind-ticket', [
            'target_user_id' => (int) $target->id,
            'channel' => 'open_platform',
        ]);

        $ticketResponse->assertOk()
            ->assertJsonPath('target_user_id', (int) $target->id)
            ->assertJsonPath('target_display_name', '目标成员')
            ->assertJsonPath('target_mobile_masked', '138****7615')
            ->assertJsonPath('redirect_path', '/user-center/wechat-member-bind-callback');

        $bindTicket = (string) $ticketResponse->json('bind_ticket');
        $this->assertNotSame('', $bindTicket);

        $confirmResponse = $this->postJson('/api/v1/auth/wechat/member-bind-confirm', [
            'bind_ticket' => $bindTicket,
            'code' => 'qrconnect-code-delegate',
            'channel' => 'open_platform',
        ]);

        $confirmResponse->assertOk()
            ->assertJsonPath('user_id', (int) $target->id)
            ->assertJsonPath('wechat_bound', true)
            ->assertJsonPath('bind_source', 'admin_delegate')
            ->assertJsonPath('operator_user_id', (int) $operator->id);

        $target->refresh();
        $this->assertSame('u-delegate-unionid', $target->wechat_unionid);
        $this->assertSame('o-delegate-openid', $target->wechat_openid);
        $this->assertNull(Cache::get('wechat_member_bind_ticket:'.$bindTicket));
    }

    public function test_member_bind_ticket_rejects_non_admin_operator(): void
    {
        Http::fake([
            'http://company.test/api/v1/org/internal/platform-users/3/profile' => Http::response([
                'user_id' => 3,
                'display_name' => '普通员工',
                'permission_level' => 'employee',
            ]),
        ]);

        $operator = User::factory()->create();
        $token = $operator->createToken('auth', ['*']);
        $token->accessToken->company_id = self::COMPANY_ID;
        $token->accessToken->save();
        Sanctum::actingAs($operator);

        $response = $this->postJson('/api/v1/auth/wechat/member-bind-ticket', [
            'target_user_id' => 8,
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', '当前账号无权为其他成员发起微信代绑。');
    }

    public function test_member_bind_confirm_rejects_reused_ticket(): void
    {
        Http::fake([
            'http://company.test/api/v1/org/internal/platform-users/5/profile' => Http::response([
                'user_id' => 5,
                'display_name' => '管理员',
                'permission_level' => 'admin',
            ]),
            'http://company.test/api/v1/org/internal/platform-users/8/profile' => Http::response([
                'user_id' => 8,
                'display_name' => '目标成员',
                'permission_level' => 'employee',
            ]),
            'api.weixin.qq.com/sns/oauth2/access_token*' => Http::response([
                'openid' => 'o-delegate-openid-2',
                'unionid' => 'u-delegate-unionid-2',
            ]),
        ]);

        $operator = User::factory()->create();
        $target = User::factory()->create();
        UserCompany::query()->create([
            'user_id' => $target->id,
            'company_id' => self::COMPANY_ID,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
        ]);

        $token = $operator->createToken('auth', ['*']);
        $token->accessToken->company_id = self::COMPANY_ID;
        $token->accessToken->save();
        Sanctum::actingAs($operator);

        $ticketResponse = $this->postJson('/api/v1/auth/wechat/member-bind-ticket', [
            'target_user_id' => (int) $target->id,
        ]);
        $bindTicket = (string) $ticketResponse->json('bind_ticket');

        $this->postJson('/api/v1/auth/wechat/member-bind-confirm', [
            'bind_ticket' => $bindTicket,
            'code' => 'qrconnect-code-once',
            'channel' => 'open_platform',
        ])->assertOk();

        $second = $this->postJson('/api/v1/auth/wechat/member-bind-confirm', [
            'bind_ticket' => $bindTicket,
            'code' => 'qrconnect-code-once-2',
            'channel' => 'open_platform',
        ]);

        $second->assertStatus(422)
            ->assertJsonValidationErrors(['bind_ticket']);
    }
}
