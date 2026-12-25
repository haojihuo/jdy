<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * XG（S02-1）：公众号自动登录只认本人输过密码的绑定，签出的令牌不能做账号级操作。company-service、微信、网关都是假的。
 * 不引用新增的类：拿到没打补丁的代码上跑，应当失败。
 */
class Jdy2OaLoginGuardTest extends TestCase
{
    use RefreshDatabase;

    private const CID = 7;

    private const TOKEN = ['X-Internal-Service-Token' => 'xg-token'];

    /** @var array<string, int> 企业库里的绑定：openid => user_id（管理员也能写） */
    private array $binds = [];

    /** @var list<string> */
    private array $gatewayCalls = [];

    /** @var array<string, int> 某台网关头几次不应答 */
    private array $gatewayDown = [];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2.oa_login_confirm' => true]);
        config(['services.company.url' => 'http://company.test', 'services.internal.token' => 'xg-token', 'jdy2.gateway_url' => 'http://gw1.test', 'jdy2.internal_write_guard' => 'enforce',
            'auth.default_provision_password' => '123456', 'wechat.open_platform.app_id' => 'wxopen', 'wechat.open_platform.secret' => 's']);
        Http::fake(function (Request $r) {
            $u = $r->url();
            if (str_contains($u, '/auth-cache/revoke')) {
                $host = (string) parse_url($u, PHP_URL_HOST);
                $this->gatewayCalls[] = $host;

                return ($this->gatewayDown[$host] ?? 0) > 0 && $this->gatewayDown[$host]-- > 0 ? Http::response('', 500) : Http::response(['ok' => true]);
            }
            if (str_contains($u, '/internal/weixin-bind/gate')) {
                return Http::response(['login_enabled' => true, 'ticket_ok' => false, 'site' => 'https://site.test']);
            }
            if (str_contains($u, '/internal/weixin-credentials')) {
                return Http::response(['company_id' => self::CID, 'appid' => 'wx0123456789abcdef', 'appsecret' => str_repeat('a', 32), 'token' => null]);
            }
            if (str_contains($u, '/sns/oauth2/access_token')) {
                return Http::response(['access_token' => 'x', 'openid' => 'O-'.($r->data()['code'] ?? '')]);
            }
            if (str_contains($u, '/find-by-openid')) {
                $id = $this->binds[(string) ($r->data()['openid'] ?? '')] ?? null;

                return $id === null ? Http::response(['message' => 'none'], 404)
                    : Http::response(['user_id' => $id, 'iam_user_id' => 1, 'openid' => $r->data()['openid'], 'unionid' => null, 'member_name' => 'x']);
            }
            if (str_contains($u, '/weixin-member-bind/bind')) {
                $this->binds = array_filter($this->binds, fn ($id) => $id !== (int) $r['user_id']);
                $this->binds[(string) $r['openid']] = (int) $r['user_id'];

                return Http::response(['bound' => true, 'user_id' => (int) $r['user_id'], 'openid' => $r['openid']]);
            }

            return str_contains($u, 'company.test') ? Http::response([], 500) : Http::response(['message' => 'missing'], 404); // 企业信息一时查不到，登录照常
        });
        $this->user = $this->member('13800138701', 'secret123');
        UserCompany::query()->create(['user_id' => $this->user->id, 'company_id' => 8, 'member_status' => AuthConstants::MEMBERSHIP_ACTIVE, 'is_owner' => true]);
    }

    private function member(string $mobile, string $password, array $more = []): User
    {
        $u = User::factory()->create(['mobile' => $mobile, 'password' => $password, 'status' => AuthConstants::USER_ACCOUNT_NORMAL]);
        $u->forceFill($more)->save();
        UserCompany::query()->create(['user_id' => $u->id, 'company_id' => self::CID, 'member_status' => AuthConstants::MEMBERSHIP_ACTIVE, 'is_owner' => false]);

        return $u;
    }

    private function oaLogin(string $wechat): TestResponse
    {
        return $this->postJson('/api/v1/auth/wechat/oa-login', ['company_id' => self::CID, 'code' => $wechat])->assertOk();
    }

    private function oaBind(string $wechat, string $mobile = '13800138701', string $password = 'secret123'): TestResponse
    {
        return $this->postJson('/api/v1/auth/wechat/oa-bindlogin', ['company_id' => self::CID, 'bind_ticket' => $this->oaLogin($wechat)->json('bind_ticket'), 'mobile' => $mobile, 'password' => $password]);
    }

    private function withTokenText(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token]);
    }

    /** 攻击路线第一步：企业库里有绑定（管理员代绑、老记录、替别人扫码），但本人没输过密码 */
    public function test_a_bind_the_member_never_confirmed_does_not_log_in(): void
    {
        $this->binds['O-admin'] = (int) $this->user->id;
        $r = $this->oaLogin('admin')->assertJsonPath('bound', false)->assertJsonMissingPath('token');
        $this->assertNotEmpty($r->json('bind_ticket'));
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_member_logs_in_silently_after_typing_the_password_once(): void
    {
        $this->oaBind('me')->assertOk()->assertJsonPath('bound', true);
        $this->oaLogin('me')->assertJsonPath('bound', true)->assertJsonPath('user_id', (int) $this->user->id);
        // 管理员把绑定换成自己的微信：他的进不来；换回来本人照常
        $this->binds = ['O-admin' => (int) $this->user->id];
        $this->oaLogin('admin')->assertJsonPath('bound', false);
    }

    public function test_changing_the_password_asks_for_it_again(): void
    {
        $this->oaBind('me')->assertOk();
        $this->user->refresh()->forceFill(['password' => 'Another_1'])->save();
        $this->oaLogin('me')->assertJsonPath('bound', false);
        $this->oaBind('me', password: 'Another_1')->assertOk();
        $this->oaLogin('me')->assertJsonPath('bound', true);
    }

    public function test_changing_wechat_ends_the_old_session(): void
    {
        $old = (string) $this->oaBind('phone1')->json('token');
        $new = (string) $this->oaBind('phone2')->json('token');
        $this->withTokenText($old)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withTokenText($new)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('session_scope', 'wechat_oa');
        $this->oaLogin('phone1')->assertJsonPath('bound', false);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function accountPaths(): array
    {
        return [
            '绑微信' => ['wechat/bind', ['code' => 'c']],
            '解绑微信' => ['wechat/unbind', []],
            '发起代绑' => ['wechat/member-bind-ticket', ['target_user_id' => 1]],
            '建企业' => ['create-enterprise', ['name' => 'x', 'code' => '123456']],
            '退出全部设备' => ['logout-all', []],
            '改密' => ['change-password', ['mobile' => '13800138701', 'code' => '123456', 'password' => 'Abcd_1234']],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('accountPaths')]
    public function test_silent_login_token_cannot_touch_the_account(string $path, array $body): void
    {
        $token = (string) $this->oaBind('me')->json('token');
        $this->withTokenText($token)->postJson('/api/v1/auth/'.$path, $body)->assertForbidden();
        $this->withTokenText($token)->getJson('/api/v1/auth/me')->assertOk(); // 只是不让做，不把人登出
    }

    public function test_silent_login_token_only_sees_its_own_company(): void
    {
        $token = (string) $this->oaBind('me')->json('token');
        $rows = $this->withTokenText($token)->getJson('/api/v1/auth/memberships')->assertOk()->json('memberships');
        $this->assertSame([self::CID], array_map(fn ($m) => (int) $m['company_id'], $rows));
    }

    public function test_tokens_issued_before_the_fix_stop_working(): void
    {
        $t = $this->user->createToken('auth:wechat_oa', ['*']);
        $t->accessToken->forceFill(['company_id' => self::CID])->save();
        $this->withTokenText($t->plainTextToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $pc = $this->user->createToken('auth:pc', ['*']);
        $pc->accessToken->forceFill(['company_id' => self::CID])->save();
        $this->withTokenText($pc->plainTextToken)->getJson('/api/v1/auth/me')->assertOk()->assertJsonMissingPath('session_scope');
    }

    /** 首次改密：从公众号进来的新员工能改，改完下次仍免密；而知道初始密码的外人绑的微信作废 */
    public function test_first_password_change_from_wechat(): void
    {
        $u = $this->member('13800138702', '123456', ['must_change_password' => true]);
        $token = (string) $this->oaBind('newbie', '13800138702', '123456')->assertOk()->json('token');
        $this->withTokenText($token)->postJson('/api/v1/auth/change-password', ['current_password' => '123456', 'password' => 'Abcd_1234'])->assertOk();
        $this->oaLogin('newbie')->assertJsonPath('bound', true);

        $u->refresh()->forceFill(['password' => '123456', 'must_change_password' => true])->save();
        $this->oaBind('stranger', '13800138702', '123456')->assertOk();
        $pc = $u->createToken('auth:pc', ['*']);
        $this->withTokenText($pc->plainTextToken)->postJson('/api/v1/auth/change-password', ['current_password' => '123456', 'password' => 'Efgh_5678'])->assertOk();
        $this->oaLogin('stranger')->assertJsonPath('bound', false);
    }

    /** 初始密码人人都知道：改掉之前不能绑开放平台微信；之前绑上去的，改密时清掉 */
    public function test_open_platform_bind_does_not_survive_activation(): void
    {
        $u = $this->member('13800138703', '123456', ['must_change_password' => true, 'wechat_openid' => 'ADMIN', 'wechat_unionid' => 'ADMIN-U', 'wechat_bound_at' => now()]);
        $pc = $u->createToken('auth:pc', ['*']);
        $pc->accessToken->forceFill(['company_id' => self::CID])->save();
        $this->withTokenText($pc->plainTextToken)->postJson('/api/v1/auth/wechat/bind', ['code' => 'c'])->assertForbidden();
        $this->withTokenText($pc->plainTextToken)->postJson('/api/v1/auth/change-password', ['current_password' => '123456', 'password' => 'Abcd_1234'])->assertOk();
        $this->assertNull($u->refresh()->wechat_openid);
        $this->assertNull($u->wechat_unionid);
        // 已经启用的账号改资料不受影响
        $this->user->forceFill(['wechat_openid' => 'MINE'])->save();
        $this->user->forceFill(['password' => 'Abcd_1234', 'must_change_password' => false])->save();
        $this->assertSame('MINE', $this->user->refresh()->wechat_openid);
    }

    public function test_revoke_endpoint(): void
    {
        $oa = (string) $this->oaBind('me')->json('token');
        $pc = $this->user->createToken('auth:pc', ['*']);
        $pc->accessToken->forceFill(['company_id' => self::CID])->save();
        $body = ['company_id' => self::CID, 'user_id' => (int) $this->user->id, 'forget' => true];
        $this->postJson('/api/v1/internal/jdy2/oa-login/revoke', $body)->assertForbidden();
        $this->gatewayCalls = [];
        $this->withHeaders(self::TOKEN)->postJson('/api/v1/internal/jdy2/oa-login/revoke', ['company_id' => 8, 'user_id' => (int) $this->user->id, 'forget' => true])->assertOk()->assertJsonPath('tokens_revoked', 0);
        $this->withHeaders(self::TOKEN)->postJson('/api/v1/internal/jdy2/oa-login/revoke', $body)->assertOk()->assertJsonPath('tokens_revoked', 1);
        $this->assertSame(['gw1.test'], $this->gatewayCalls);
        $this->withTokenText($oa)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withTokenText($pc->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->oaLogin('me')->assertJsonPath('bound', false);
        // 整家企业关掉自动登录：令牌没了，确认记录还在，再打开照常免密
        $oa = (string) $this->oaBind('me')->json('token');
        $this->withHeaders(self::TOKEN)->postJson('/api/v1/internal/jdy2/oa-login/revoke', ['company_id' => self::CID])->assertOk()->assertJsonPath('tokens_revoked', 1);
        $this->withTokenText($oa)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->oaLogin('me')->assertJsonPath('bound', true);
    }

    /** 几台网关各用各的缓存：每台都要通知到，没应答的再试一次 */
    public function test_every_gateway_is_told(): void
    {
        config(['jdy2.gateway_urls' => ['http://gw2.test/', 'http://gw1.test', 'http://gw3.test']]);
        $this->gatewayDown = ['gw2.test' => 1, 'gw3.test' => 9];
        $this->withHeaders(self::TOKEN)->patchJson('/api/v1/user-companies/member-status', ['user_id' => (int) $this->user->id, 'company_id' => self::CID, 'member_status' => 'frozen'])->assertOk();
        $this->assertSame(['gw1.test' => 1, 'gw2.test' => 2, 'gw3.test' => 2], (function () {
            $n = array_count_values($this->gatewayCalls);
            ksort($n);

            return $n;
        })());
    }

    public function test_idle_initial_password_switch(): void
    {
        $old = $this->member('13800138704', '123456', ['must_change_password' => true, 'created_at' => now()->subDays(8)]);
        $fresh = $this->member('13800138705', '123456', ['must_change_password' => true, 'created_at' => now()->subDays(6)]);
        $login = fn (User $u, string $p = '123456') => $this->postJson('/api/v1/auth/login', ['username' => $u->mobile, 'password' => $p, 'company_id' => self::CID]);
        $login($old)->assertOk(); // 缺省关：和以前一样
        $old->refresh()->forceFill(['last_login_at' => null])->save();

        config(['jdy2.stale_initial_password_lock' => true]);
        $login($old)->assertStatus(422)->assertJsonPath('code', 'AUTH_INITIAL_PASSWORD_EXPIRED');
        $this->postJson('/api/v1/auth/companies', ['username' => $old->mobile, 'password' => '123456'])->assertStatus(422)->assertJsonPath('code', 'AUTH_INITIAL_PASSWORD_EXPIRED');
        $this->oaBind('late', (string) $old->mobile, '123456')->assertStatus(422)->assertJsonPath('code', 'AUTH_INITIAL_PASSWORD_EXPIRED');
        $login($old, 'wrong_1')->assertJsonPath('code', fn ($c) => $c !== 'AUTH_INITIAL_PASSWORD_EXPIRED'); // 密码不对时不透露
        $login($fresh)->assertOk();
        $this->travel(3)->days();
        $fresh->refresh();
        $login($fresh)->assertOk(); // 登录过的不管
    }

    /** 开关缺省关：和以前一样有绑定就能进，令牌不受限；同时记下本人输过密码，打开后不用再输 */
    public function test_switch_off_keeps_old_behaviour_and_prepares_confirmation(): void
    {
        config(['jdy2.oa_login_confirm' => false]);
        $u = $this->member('13800138799', 'Abcd_9871');
        $this->assertTrue(\App\Support\Jdy2\OaLogin::allows(self::CID, ['user_id' => $u->id], 'nobody-confirmed'));
        $this->assertFalse(\App\Support\Jdy2\OaLogin::allows(self::CID, null, 'x'));
        $this->assertSame(['*'], \App\Support\Jdy2\OaLogin::abilitiesFor(\App\Support\Jdy2\OaLogin::tokenName()));
        $this->assertFalse(\App\Support\Jdy2\OaLogin::isOaToken((object) ['name' => \App\Support\Jdy2\OaLogin::tokenName()]));
        \App\Support\Jdy2\OaLogin::confirm(self::CID, $u, 'mine');
        config(['jdy2.oa_login_confirm' => true]);
        $this->assertTrue(\App\Support\Jdy2\OaLogin::allows(self::CID, ['user_id' => $u->id], 'mine'));
        $this->assertFalse(\App\Support\Jdy2\OaLogin::allows(self::CID, ['user_id' => $u->id], 'someone-else'));
    }
}
