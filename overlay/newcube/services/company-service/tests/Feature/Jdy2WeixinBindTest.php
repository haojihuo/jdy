<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinAccessService;
use App\Domain\Weixin\WeixinOfficialAccountClient;
use App\Jdy2Weixin\BindService;
use App\Jdy2Weixin\BindTickets;
use App\Jdy2Weixin\WeixinErrors;
use App\Models\Company;
use App\Models\CompanyWeixinDomainVerify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 公众号绑定向导（契约 product/31）。微信是 fakeWeixin() 里的假服务，不碰真公众号。 */
class Jdy2WeixinBindTest extends TestCase
{
    use RefreshDatabase;

    private const APPID = 'wx0123456789abcdef';

    private const SECRET = '0123456789abcdef0123456789ABCDEF';

    private const SITE = 'https://site.test';

    private const FILE = 'MP_verify_AbCd1234.txt';

    /** @var array<string, array<string, mixed>> 路径片段 => 要让假微信回的错误 */
    private array $wxError = [];

    /** @var array<string, mixed>|null 假微信现在的菜单（读接口的原样） */
    private ?array $wxMenu = null;

    /** @var list<string> */
    private array $wxCalls = [];

    private int $published = 0;

    private bool $siteDown = false;

    /** @var array<string, string> AppID => 正确的密钥 */
    private array $wxAccounts = [self::APPID => self::SECRET, 'wxffffffffffffffff' => 'ffffffffffffffffffffffffffffffff'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'weixin.domain_verify_base_url' => self::SITE,
            'jdy2_weixin.egress_ips' => ['10.9.8.7'],
            'jdy2_weixin.lock_wait' => 0,
            'services.platform.url' => 'http://gateway.test',
        ]);
        $this->mock(WeixinAccessService::class, function ($m): void {
            $m->shouldReceive('canEdit')->andReturnUsing(fn (int $c, int $u): bool => $u !== 99);
        });
        $this->fakeWeixin();
    }

    private function fakeWeixin(): void
    {
        Http::fake(function (Request $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if (str_starts_with($r->url(), self::SITE.'/MP_verify_')) {
                return $this->siteDown ? Http::response('not found', 404)
                    : Http::response((string) CompanyWeixinDomainVerify::query()->where('filename', basename($path))->value('content'));
            }
            $this->wxCalls[] = $path;
            foreach ($this->wxError as $part => $body) {
                if (str_contains($path, $part)) {
                    return isset($body['http']) ? Http::response('<html>', $body['http']) : Http::response($body);
                }
            }
            $d = $r->data();
            if (str_ends_with($path, '/stable_token')) {
                $this->assertFalse($d['force_refresh']);
                if (! isset($this->wxAccounts[$d['appid']])) {
                    return Http::response(['errcode' => 40013, 'errmsg' => 'invalid appid']);
                }

                return $this->wxAccounts[$d['appid']] === $d['secret']
                    ? Http::response(['access_token' => 'AT-'.$d['appid'], 'expires_in' => 7200])
                    : Http::response(['errcode' => 40125, 'errmsg' => 'invalid appsecret']);
            }
            if (str_ends_with($path, '/get_current_selfmenu_info')) {
                return Http::response($this->wxMenu === null ? ['is_menu_open' => 0, 'selfmenu_info' => ['button' => []]] : ['is_menu_open' => 1, 'selfmenu_info' => $this->wxMenu]);
            }
            if (str_ends_with($path, '/menu/create')) {
                $this->published++;
                // 读出来的形状：子菜单多包一层 list
                $this->wxMenu = ['button' => array_map(fn ($b) => isset($b['sub_button']) ? ['name' => $b['name'], 'sub_button' => ['list' => $b['sub_button']]] : $b, json_decode($r->body(), true)['button'])];

                return Http::response(['errcode' => 0, 'errmsg' => 'ok']);
            }
            if (str_ends_with($path, '/sns/oauth2/access_token')) {
                return Http::response(($d['code'] ?? '') === 'GOOD' ? ['access_token' => 'U', 'openid' => 'OPENID-SECRET'] : ['errcode' => 40029, 'errmsg' => 'invalid code']);
            }

            return Http::response('unexpected '.$path, 500);
        });
    }

    private function company(string $code = 'WXB-1'): int
    {
        return (int) Company::query()->create(['name' => '测试企业'.$code, 'code' => $code, 'status' => 'active'])->id;
    }

    private function call_(int $cid, string $method, string $path, array $body = [], int $uid = 7): TestResponse
    {
        return $this->withHeaders(['X-Company-Id' => (string) $cid, 'X-User-Id' => (string) $uid])->json($method, '/api/v1/weixin/bind'.$path, $body);
    }

    private function version(int $cid): int
    {
        return (int) $this->call_($cid, 'GET', '')->json('version');
    }

    private function saveCred(int $cid, string $appid = self::APPID, string $secret = self::SECRET): TestResponse
    {
        return $this->call_($cid, 'POST', '/credentials', ['appid' => $appid, 'appsecret' => $secret, 'version' => $this->version($cid)]);
    }

    /** 走到第 5 步，拿二维码里的票据 */
    private function ticket(int $cid): array
    {
        $r = $this->call_($cid, 'POST', '/test-ticket')->assertOk();
        $this->assertSame(1, preg_match('#^'.self::SITE.'/m/\#/pages/login/wechat-test\?ticket=([A-Za-z0-9]{32,200})$#', $r->json('url'), $m));

        return [$r->json('ticket'), $m[1]];
    }

    private function finish(int $cid): void
    {
        $this->call_($cid, 'POST', '/account', ['kind' => 'service'])->assertOk();
        $this->saveCred($cid)->assertOk();
        $this->call_($cid, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234'])->assertOk();
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => false, 'version' => $this->version($cid)])->assertOk();
        [, $secret] = $this->ticket($cid);
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])->assertOk();
    }

    private function oaLogin(int $cid): bool
    {
        return $this->getJson('/api/v1/weixin/h5-entry?cid='.$cid)->assertOk()->json('oa_login');
    }

    // ------------------------------------------------------------ 整条路

    public function test_full_flow(): void
    {
        $cid = $this->company();
        $s = $this->call_($cid, 'GET', '')->assertOk()
            ->assertJsonPath('step', 1)->assertJsonPath('h5_url', self::SITE.'/m/?cid='.$cid)->assertJsonPath('auth_domain', 'site.test')
            ->assertJsonPath('server_ips', ['10.9.8.7'])->assertJsonPath('appsecret_set', false)->assertJsonPath('version', 0);
        $this->assertFalse($this->oaLogin($cid));

        $this->call_($cid, 'POST', '/account', ['kind' => 'unsure'])->assertOk()->assertJsonPath('step', 2)->assertJsonPath('account_kind', 'unsure');
        $r = $this->saveCred($cid)->assertOk()->assertJsonPath('step', 3)->assertJsonPath('appid', self::APPID)->assertJsonPath('appsecret_set', true);
        $this->assertStringNotContainsString(self::SECRET, (string) $r->getContent());
        $this->assertDatabaseHas('company_weixin_config', ['company_id' => $cid, 'appsecret' => self::SECRET]);

        $this->call_($cid, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => "AbCd1234\n"])->assertOk()->assertJsonPath('step', 4);
        $this->call_($cid, 'GET', '/menu')->assertOk()->assertJsonPath('current', null)->assertJsonPath('readable', true)
            ->assertJsonPath('preview.0.url', self::SITE.'/m/?cid='.$cid.'#/pages/work/index')
            ->assertJsonPath('preview.1.url', self::SITE.'/m/?cid='.$cid.'#/pages/approval/list?approvalType=1')
            ->assertJsonPath('preview.2.url', self::SITE.'/m/?cid='.$cid.'#/pages/mine/index');
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => false, 'version' => $this->version($cid)])
            ->assertOk()->assertJsonPath('step', 5)->assertJsonPath('menu_mode', 'default')->assertJsonPath('has_menu_backup', false);

        [$id, $secret] = $this->ticket($cid);
        $this->assertNotSame($id, $secret);
        $this->call_($cid, 'GET', '/test-ticket/'.$id)->assertJsonPath('status', 'waiting');
        $this->getJson('/api/v1/weixin/bind/test-entry?ticket='.$secret)->assertOk()->assertExactJson(['company_id' => $cid]);
        $this->call_($cid, 'GET', '/test-ticket/'.$id)->assertJsonPath('status', 'scanned');
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])->assertOk();
        $this->call_($cid, 'GET', '/test-ticket/'.$id)->assertJsonPath('status', 'success');
        $this->call_($cid, 'GET', '')->assertJsonPath('step', 'done')->assertJsonPath('login_enabled', true);
        $this->assertTrue($this->oaLogin($cid));

        $this->call_($cid, 'POST', '/login', ['enabled' => false])->assertOk()->assertJsonPath('login_enabled', false)->assertJsonPath('step', 'done');
        $this->assertFalse($this->oaLogin($cid));
        $this->call_($cid, 'POST', '/login', ['enabled' => true])->assertOk();
        $this->assertTrue($this->oaLogin($cid));
        unset($s);
    }

    public function test_who_may_call(): void
    {
        $cid = $this->company();
        $this->call_($cid, 'GET', '', [], 99)->assertStatus(403);
        // 没带用户：上游中间件会放行，这里必须挡住
        $this->flushHeaders()->withHeader('X-Company-Id', (string) $cid)->getJson('/api/v1/weixin/bind')->assertStatus(401);
        // 企业号只认头，不认 query
        $this->flushHeaders()->withHeader('X-User-Id', '7')->getJson('/api/v1/weixin/bind?company_id='.$cid)->assertStatus(401);
        $other = $this->company('WXB-2');
        $this->flushHeaders();
        $this->call_($cid, 'GET', '?company_id='.$other)->assertJsonPath('company_id', $cid);
    }

    // ------------------------------------------------------------ 凭据

    public function test_bad_credentials_are_not_saved_and_progress_is_kept(): void
    {
        $cid = $this->company();
        $this->finish($cid);
        $v = $this->version($cid);
        $this->call_($cid, 'POST', '/credentials', ['appid' => self::APPID, 'appsecret' => str_repeat('0', 32), 'version' => $v])
            ->assertStatus(422)->assertJsonPath('code', 'APPSECRET_INVALID');
        $this->wxError = ['stable_token' => ['http' => 502]];
        $this->call_($cid, 'POST', '/credentials', ['appid' => self::APPID, 'appsecret' => self::SECRET, 'version' => $v])
            ->assertStatus(422)->assertJsonPath('code', 'WEIXIN_UNREACHABLE')->assertJsonPath('retryable', true);
        $this->call_($cid, 'GET', '')->assertJsonPath('step', 'done')->assertJsonPath('version', $v);
        $this->assertTrue($this->oaLogin($cid));
        $this->assertDatabaseHas('company_weixin_config', ['company_id' => $cid, 'appsecret' => self::SECRET]);
    }

    public function test_blank_secret_rules(): void
    {
        $cid = $this->company();
        $this->saveCred($cid, self::APPID, '')->assertStatus(422)->assertJsonPath('code', 'APPSECRET_REQUIRED');
        $this->saveCred($cid, "  wx0123456789abcdef\n", ' '.self::SECRET.' ')->assertOk();
        $this->saveCred($cid, self::APPID, '')->assertOk();
        $this->assertDatabaseHas('company_weixin_config', ['company_id' => $cid, 'appsecret' => self::SECRET]);
        $this->saveCred($cid, 'wxffffffffffffffff', '')->assertStatus(422)->assertJsonPath('code', 'APPSECRET_REQUIRED');
        $this->saveCred($cid, 'gh_0123456789abcdef')->assertStatus(422)->assertJsonPath('code', 'APPID_FORMAT');
        $this->saveCred($cid, self::APPID, 'short')->assertStatus(422)->assertJsonPath('code', 'APPSECRET_FORMAT');
    }

    public function test_changing_account_restarts_later_steps(): void
    {
        $cid = $this->company();
        $this->finish($cid);
        $this->saveCred($cid, 'wxffffffffffffffff', str_repeat('f', 32))->assertOk()
            ->assertJsonPath('step', 3)->assertJsonPath('login_enabled', false)->assertJsonPath('menu_mode', null);
        $this->assertFalse($this->oaLogin($cid));
    }

    /** 从「高级设置」换密钥：没有谁来通知向导，自动登录也必须马上停 */
    public function test_changing_secret_elsewhere_turns_login_off(): void
    {
        $cid = $this->company();
        $this->finish($cid);
        $h = ['X-Company-Id' => (string) $cid, 'X-User-Id' => '7'];
        $this->withHeaders($h)->putJson('/api/v1/weixin/config', ['address' => '只改地址'])->assertOk();
        $this->assertTrue($this->oaLogin($cid));
        $this->withHeaders($h)->putJson('/api/v1/weixin/config', ['appid' => self::APPID, 'appsecret' => str_repeat('1', 32)])->assertOk();
        $this->assertFalse($this->oaLogin($cid));
        $this->call_($cid, 'GET', '')->assertJsonPath('step', 2)->assertJsonPath('login_enabled', false);
        $this->call_($cid, 'POST', '/login', ['enabled' => true])->assertStatus(409)->assertJsonPath('code', 'LOGIN_NOT_VERIFIED');
        $this->call_($cid, 'POST', '/test-ticket')->assertStatus(409)->assertJsonPath('code', 'STEP_REQUIRED');
    }

    public function test_version_conflict_and_repeated_click(): void
    {
        $cid = $this->company();
        $first = ['appid' => self::APPID, 'appsecret' => self::SECRET, 'version' => 0];
        $this->call_($cid, 'POST', '/credentials', $first)->assertOk()->assertJsonPath('version', 1);
        $n = count($this->wxCalls);
        $this->call_($cid, 'POST', '/credentials', $first)->assertOk()->assertJsonPath('version', 1);
        $this->assertCount($n, $this->wxCalls, '重复点击不该再问微信');
        $this->call_($cid, 'POST', '/credentials', ['appid' => 'wxffffffffffffffff', 'appsecret' => str_repeat('f', 32), 'version' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');
        $this->call_($cid, 'POST', '/credentials', ['appid' => self::APPID, 'appsecret' => self::SECRET])->assertStatus(409);

        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'version' => 1])->assertOk();
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'version' => 1])->assertOk();
        $this->assertSame(1, $this->published, '重复点击不该重复发布');
    }

    public function test_busy_company_gets_a_plain_answer(): void
    {
        $cid = $this->company();
        $lock = Cache::lock('jdy2:wxbind:company:'.$cid, 10);
        $lock->get();
        $this->saveCred($cid)->assertStatus(409)->assertJsonPath('code', 'BIND_BUSY');
        $lock->release();
        $this->saveCred($cid)->assertOk();
    }

    // ------------------------------------------------------------ 域名文件

    /** @return array<string, array{string, string, string}> */
    public static function badFiles(): array
    {
        return [
            '重复下载的文件名' => ['MP_verify_AbCd1234 (1).txt', 'AbCd1234', 'DOMAIN_FILE_NAME'],
            '路径' => ['../MP_verify_AbCd1234.txt', 'AbCd1234', 'DOMAIN_FILE_NAME'],
            '中间换行' => ["MP_verify_AbCd\n1234.txt", 'AbCd1234', 'DOMAIN_FILE_NAME'],
            '别的后缀' => ['MP_verify_AbCd1234.php', 'AbCd1234', 'DOMAIN_FILE_NAME'],
            '空内容' => [self::FILE, '', 'DOMAIN_FILE_CONTENT'],
            '网页' => [self::FILE, '<script>alert(1)</script>', 'DOMAIN_FILE_CONTENT'],
            '太大' => [self::FILE, str_repeat('a', 1025), 'DOMAIN_FILE_CONTENT'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_bad_domain_file_is_refused(string $name, string $content, string $code): void
    {
        $cid = $this->company();
        $this->saveCred($cid)->assertOk();
        $this->call_($cid, 'POST', '/domain-file', ['filename' => $name, 'content' => $content])->assertStatus(422)->assertJsonPath('code', $code);
        $this->assertSame(0, CompanyWeixinDomainVerify::query()->count());
    }

    public function test_domain_file_needs_step_2_and_a_working_site(): void
    {
        $cid = $this->company();
        $f = ['filename' => self::FILE, 'content' => 'AbCd1234'];
        $this->call_($cid, 'POST', '/domain-file', $f)->assertStatus(409)->assertJsonPath('code', 'STEP_REQUIRED');
        $this->saveCred($cid);
        $this->siteDown = true;
        $this->call_($cid, 'POST', '/domain-file', $f)->assertStatus(422)->assertJsonPath('code', 'DOMAIN_FILE_UNREACHABLE');
        $this->call_($cid, 'GET', '')->assertJsonPath('steps.domain', false)->assertJsonPath('steps.credentials', true);
        $this->siteDown = false;
        $this->call_($cid, 'POST', '/domain-file', $f)->assertOk()->assertJsonPath('steps.domain', true);
    }

    public function test_domain_file_shared_by_two_companies(): void
    {
        [$a, $b] = [$this->company('WXB-A'), $this->company('WXB-B')];
        $this->saveCred($a);
        $this->saveCred($b);
        $this->call_($a, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234'])->assertOk();
        $this->call_($b, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'Other999'])->assertStatus(422)->assertJsonPath('code', 'DOMAIN_FILE_TAKEN');
        $this->call_($b, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234'])->assertOk()->assertJsonPath('steps.domain', true);
    }

    // ------------------------------------------------------------ 菜单

    private const OLD_MENU = ['button' => [
        ['type' => 'view', 'name' => '官网', 'url' => 'https://old.example.com/'],
        ['name' => '更多', 'sub_button' => ['list' => [['type' => 'click', 'name' => '联系', 'key' => 'K1'], ['type' => 'text', 'name' => '问候', 'value' => '你好']]]],
    ]];

    public function test_existing_menu_needs_confirmation_then_is_backed_up_and_restored(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->wxMenu = self::OLD_MENU;
        $v = $this->version($cid);
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => false, 'version' => $v])
            ->assertStatus(409)->assertJsonPath('code', 'MENU_EXISTS')->assertJsonPath('current.0.name', '官网');
        $this->assertSame(0, $this->published);

        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => $v])->assertOk()->assertJsonPath('has_menu_backup', true);
        // 再发两次（现在线上是我们自己的菜单）：不用再确认，也不能盖掉最早的备份
        foreach ([1, 2] as $_) {
            $this->travel(5)->minutes();
            $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'version' => $this->version($cid)])->assertOk();
        }
        // 用户又自己改过菜单，再替换一次：最早那份仍然不动
        $this->wxMenu = ['button' => [['type' => 'view', 'name' => '第二版', 'url' => 'https://two.example.com/']]];
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => $this->version($cid)])->assertOk();
        $backup = json_decode((string) DB::table('jdy2_weixin_bind')->value('menu_backup'), true);
        $this->assertSame(self::OLD_MENU, $backup['first']['raw']);
        $this->assertSame('第二版', $backup['last']['raw']['button'][0]['name']);

        $this->call_($cid, 'POST', '/menu/restore')->assertOk()->assertJsonPath('skipped', ['问候'])->assertJsonPath('menu_mode', 'manual');
        $this->assertSame('官网', $this->wxMenu['button'][0]['name']);
        $this->assertSame([['type' => 'click', 'name' => '联系', 'key' => 'K1']], $this->wxMenu['button'][1]['sub_button']['list']);
    }

    public function test_unreadable_menu_is_never_replaced(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->wxError = ['get_current_selfmenu_info' => ['errcode' => 48001, 'errmsg' => 'api unauthorized']];
        $this->call_($cid, 'GET', '/menu')->assertOk()->assertJsonPath('readable', false)->assertJsonPath('error.code', 'NO_MENU_PERMISSION');
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => $this->version($cid)])->assertStatus(422);
        $this->assertSame(0, $this->published);
        // 没权限也能走「我自己加链接」
        $this->call_($cid, 'POST', '/menu', ['mode' => 'manual', 'version' => $this->version($cid)])->assertOk()->assertJsonPath('menu_mode', 'manual');
        $this->assertSame(0, $this->published);
    }

    public function test_publish_failure_keeps_backup_and_version(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->wxMenu = self::OLD_MENU;
        $v = $this->version($cid);
        $this->wxError = ['menu/create' => ['errcode' => 45009, 'errmsg' => 'reach max api daily quota limit']];
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => $v])->assertStatus(422)->assertJsonPath('code', 'QUOTA_EXCEEDED');
        $this->call_($cid, 'GET', '')->assertJsonPath('version', $v)->assertJsonPath('menu_mode', null)->assertJsonPath('has_menu_backup', true);
        $this->wxError = [];
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => $v])->assertOk();
    }

    /** 换了公众号：旧号的菜单备份不能发到新号上；换回来又能用 */
    public function test_backup_belongs_to_one_account(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->wxMenu = self::OLD_MENU;
        $this->call_($cid, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => $this->version($cid)])->assertOk();
        $this->saveCred($cid, 'wxffffffffffffffff', str_repeat('f', 32))->assertOk()->assertJsonPath('has_menu_backup', false);
        $this->call_($cid, 'POST', '/menu/restore')->assertStatus(409)->assertJsonPath('code', 'NO_MENU_BACKUP');
        $this->saveCred($cid)->assertOk()->assertJsonPath('has_menu_backup', true);
    }

    public function test_stale_token_is_refreshed_once(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->wxCalls = [];
        $this->wxError = ['get_current_selfmenu_info' => ['errcode' => 40001, 'errmsg' => 'invalid credential']];
        $this->call_($cid, 'GET', '/menu')->assertJsonPath('readable', false);
        $this->assertSame(2, count(array_filter($this->wxCalls, fn ($p) => str_contains($p, 'selfmenu'))));
        $this->assertSame(1, count(array_filter($this->wxCalls, fn ($p) => str_contains($p, 'stable_token'))));
    }

    // ------------------------------------------------------------ 票据

    public function test_ticket_is_single_use_and_bound_to_company(): void
    {
        $a = $this->company('WXB-A');
        $b = $this->company('WXB-B');
        $this->finish($a);
        [$id, $secret] = $this->ticket($a);
        // 别的企业查不到；拿轮询号当票据用也不行
        $this->call_($b, 'GET', '/test-ticket/'.$id)->assertOk()->assertJsonPath('status', 'expired')->assertJsonPath('code', 'TICKET_EXPIRED');
        $this->getJson('/api/v1/weixin/bind/test-entry?ticket='.$id)->assertStatus(410);
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $id, 'code' => 'GOOD'])->assertStatus(410);
        // 内部的门：票据只对发它的企业有效
        $gate = fn (int $cid) => $this->flushHeaders()->withHeader('X-Company-Id', (string) $cid)->postJson('/api/v1/internal/weixin-bind/gate', ['ticket' => $secret]);
        $gate($a)->assertOk()->assertExactJson(['login_enabled' => true, 'ticket_ok' => true, 'site' => self::SITE]);
        $gate($b)->assertOk()->assertExactJson(['login_enabled' => false, 'ticket_ok' => false, 'site' => self::SITE]);

        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])->assertOk();
        $n = count($this->wxCalls);
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])->assertStatus(410)->assertJsonPath('code', 'TICKET_EXPIRED');
        $this->getJson('/api/v1/weixin/bind/test-entry?ticket='.$secret)->assertStatus(410);
        $this->assertCount($n, $this->wxCalls, '用过的票据不该再去问微信');
        $gate($a)->assertJsonPath('ticket_ok', false);
        $this->assertFalse($this->oaLogin($b));
    }

    private function gateTicket(int $cid, string $secret): array
    {
        $r = $this->flushHeaders()->withHeader('X-Company-Id', (string) $cid)->postJson('/api/v1/internal/weixin-bind/gate', ['ticket' => $secret])->assertOk();

        return [$r->json('login_enabled'), $r->json('ticket_ok')];
    }

    /** 还没打开自动登录时，内部的门只认「有效、没过期、没用过、属于本企业」的票据 */
    public function test_gate_accepts_only_a_live_ticket_while_login_is_off(): void
    {
        $cid = $this->company('WXB-A');
        $other = $this->company('WXB-B');
        $this->saveCred($cid);
        $this->saveCred($other);
        $this->call_($cid, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234'])->assertOk();

        [$id, $live] = $this->ticket($cid);
        $this->assertSame([false, true], $this->gateTicket($cid, $live));
        $this->assertSame([false, false], $this->gateTicket($cid, ''));
        $this->assertSame([false, false], $this->gateTicket($cid, str_repeat('x', 48)));
        $this->assertSame([false, false], $this->gateTicket($cid, $id), '轮询号不是票据');
        $this->assertSame([false, false], $this->gateTicket($other, $live), '别家企业的票据');

        // 用过（哪怕那次没成功）
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $live, 'code' => 'BAD'])->assertStatus(422);
        $this->assertSame([false, false], $this->gateTicket($cid, $live));

        // 过期
        config(['jdy2_weixin.ticket_ttl' => 1]);
        [, $old] = $this->ticket($cid);
        sleep(2);
        $this->assertSame([false, false], $this->gateTicket($cid, $old));
        config(['jdy2_weixin.ticket_ttl' => 600]);

        // 发票之后换了密钥
        [, $stale] = $this->ticket($cid);
        $this->saveCred($cid, 'wxffffffffffffffff', str_repeat('f', 32))->assertOk();
        $this->assertSame([false, false], $this->gateTicket($cid, $stale));
    }

    /** 扫码测试只证明「授权走得通」：不登录、不绑人，openid 和令牌都不往外回 */
    public function test_confirm_neither_logs_in_nor_binds_anyone(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->call_($cid, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234'])->assertOk();
        [, $secret] = $this->ticket($cid);
        $this->wxCalls = [];
        $this->mock(\App\Domain\Weixin\WeixinMemberBindService::class)->shouldNotReceive('bindUserByOpenid', 'confirmByState');
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])
            ->assertOk()->assertExactJson(['status' => 'success', 'message' => '测试成功。']);
        $this->assertSame(['/sns/oauth2/access_token'], $this->wxCalls);
    }

    public function test_ticket_claim_is_atomic(): void
    {
        $t = app(BindTickets::class);
        $x = $t->issue(1, 'fp');
        $this->assertTrue($t->claim($x['id']));
        $this->assertFalse($t->claim($x['id']));
        $this->assertNull($t->open($x['secret']));
    }

    public function test_ticket_expires(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->call_($cid, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234']);
        config(['jdy2_weixin.ticket_ttl' => 1]);
        [$id, $secret] = $this->ticket($cid);
        sleep(2);
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])->assertStatus(410);
        $this->call_($cid, 'GET', '/test-ticket/'.$id)->assertJsonPath('status', 'expired');
    }

    public function test_failed_scan_reports_to_the_computer(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $this->call_($cid, 'POST', '/domain-file', ['filename' => self::FILE, 'content' => 'AbCd1234']);
        [$id, $secret] = $this->ticket($cid);
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'BAD'])->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
        $r = $this->call_($cid, 'GET', '/test-ticket/'.$id)->assertJsonPath('status', 'failed');
        $this->assertNotEmpty($r->json('message'));
        $this->assertNotEmpty($r->json('action'));
        $this->assertFalse($this->oaLogin($cid));
        $this->assertDatabaseHas('jdy2_weixin_bind', ['company_id' => $cid, 'last_error_code' => 'CODE_EXPIRED']);
    }

    /** 扫码期间密钥被换掉：这次成功不能算到新密钥头上 */
    public function test_credentials_changed_while_scanning(): void
    {
        $cid = $this->company();
        $this->finish($cid);
        [, $secret] = $this->ticket($cid);
        $this->saveCred($cid, 'wxffffffffffffffff', str_repeat('f', 32))->assertOk();
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'GOOD'])->assertStatus(409)->assertJsonPath('code', 'CREDENTIALS_CHANGED');
        $this->assertFalse($this->oaLogin($cid));
    }

    // ------------------------------------------------------------ 跨企业、公开口、解绑

    /** 填别家的 AppID：没有对的密钥存不进来，也用不到别家缓存的令牌 */
    public function test_foreign_appid_needs_its_secret(): void
    {
        $a = $this->company('WXB-A');
        $b = $this->company('WXB-B');
        $this->finish($a);
        $this->saveCred($b, self::APPID, str_repeat('0', 32))->assertStatus(422)->assertJsonPath('code', 'APPSECRET_INVALID');
        $this->saveCred($b, self::APPID, '')->assertStatus(422)->assertJsonPath('code', 'APPSECRET_REQUIRED');
        $this->assertDatabaseMissing('company_weixin_config', ['company_id' => $b]);
        $this->call_($b, 'POST', '/menu', ['mode' => 'default', 'confirm_replace' => true, 'version' => 0])->assertStatus(409);
        $this->assertSame(1, $this->published);
    }

    public function test_h5_entry_reveals_nothing(): void
    {
        $cid = $this->company();
        foreach ([(string) $cid, '999999', '0', '-1', 'abc', '', '1%27', '99999999999999999999999'] as $q) {
            $this->getJson('/api/v1/weixin/h5-entry?cid='.$q)->assertOk()->assertExactJson(['oa_login' => false]);
        }
        $this->getJson('/api/v1/weixin/h5-entry?cid[]=1')->assertOk()->assertExactJson(['oa_login' => false]);
        $this->finish($cid);
        Company::query()->whereKey($cid)->update(['status' => 'suspended']);
        $this->assertFalse($this->oaLogin($cid));
    }

    public function test_unbind_keeps_menu_and_message_settings(): void
    {
        $cid = $this->company();
        $this->withHeaders(['X-Company-Id' => (string) $cid, 'X-User-Id' => '7'])->putJson('/api/v1/weixin/config', ['token' => 'msg-token', 'address' => '某地'])->assertOk();
        $this->finish($cid);
        $n = $this->published;
        $r = $this->call_($cid, 'DELETE', '')->assertOk()->assertJsonPath('step', 1)->assertJsonPath('appid', null)->assertJsonPath('appsecret_set', false)->assertJsonPath('login_enabled', false);
        $this->assertStringContainsString('菜单没有动', $r->json('message'));
        $this->assertSame($n, $this->published);
        $this->assertFalse($this->oaLogin($cid));
        $this->assertDatabaseHas('company_weixin_config', ['company_id' => $cid, 'appid' => null, 'appsecret' => null, 'token' => 'msg-token', 'address' => '某地']);
        $this->assertDatabaseHas('companies', ['id' => $cid, 'wechat_appsecret' => null]);
        $this->call_($cid, 'DELETE', '')->assertOk();
    }

    /** 走完全程（含失败），日志里不能出现密钥、票据、code、openid */
    public function test_nothing_secret_is_logged(): void
    {
        $lines = [];
        Log::listen(function ($m) use (&$lines): void {
            $lines[] = $m->message.' '.json_encode($m->context, JSON_UNESCAPED_UNICODE);
        });
        $cid = $this->company();
        $this->finish($cid);
        [$id, $secret] = $this->ticket($cid);
        $this->postJson('/api/v1/weixin/bind/test-confirm', ['ticket' => $secret, 'code' => 'BADCODE-1'])->assertStatus(422);
        $this->call_($cid, 'DELETE', '');
        $all = implode("\n", $lines);
        foreach (['credentials_saved', 'menu_published', 'login_verified', 'unbound'] as $a) {
            $this->assertStringContainsString('weixin.bind.'.$a, $all);
        }
        foreach ([self::SECRET, $secret, 'GOOD', 'BADCODE-1', 'OPENID-SECRET', 'AT-'] as $s) {
            $this->assertStringNotContainsString($s, $all);
        }
    }

    public function test_migration_can_run_twice(): void
    {
        $file = 'database/migrations/2026_12_16_100001_create_jdy2_weixin_bind_table.php';
        $cid = $this->company();
        $this->call_($cid, 'POST', '/account', ['kind' => 'service'])->assertOk();
        (require base_path($file))->up();
        DB::table('migrations')->where('migration', 'like', '%jdy2_weixin_bind%')->delete();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => $file]));
        $this->assertTrue(Schema::hasTable('jdy2_weixin_bind'));
        $this->call_($cid, 'GET', '')->assertJsonPath('account_kind', 'service');
    }

    // ------------------------------------------------------------ 微信错误码 → 人话

    /** @return list<array{int, string, string, string}> */
    public static function weixinErrors(): array
    {
        $c = WeixinErrors::CREDENTIALS;
        $m = WeixinErrors::MENU;
        $t = WeixinErrors::TEST;

        return [
            [40164, 'invalid ip 1.2.3.4 ipv6 ::ffff:1.2.3.4, not in whitelist rid: 6', $c, 'IP_NOT_ALLOWED'],
            [61004, 'access clientip is not registered', $c, 'IP_NOT_ALLOWED'],
            [40013, 'invalid appid', $c, 'APPID_INVALID'], [41002, 'appid missing', $c, 'APPID_INVALID'],
            [40125, 'invalid appsecret', $c, 'APPSECRET_INVALID'], [40001, '', $m, 'APPSECRET_INVALID'], [41004, '', $c, 'APPSECRET_INVALID'],
            [40243, 'AppSecret frozen', $c, 'APPSECRET_FROZEN'],
            [89503, '', $c, 'ADMIN_CONFIRM_REQUIRED'], [89501, '', $c, 'ADMIN_CONFIRM_REQUIRED'],
            [50002, 'user limited', $m, 'ACCOUNT_RESTRICTED'], [50007, '', $c, 'ACCOUNT_RESTRICTED'], [48004, '', $m, 'ACCOUNT_RESTRICTED'],
            [48001, 'api unauthorized', $m, 'NO_MENU_PERMISSION'], [48001, 'api unauthorized', $t, 'NO_OAUTH_PERMISSION'], [10005, '', $t, 'NO_OAUTH_PERMISSION'],
            [10003, 'redirect_uri域名与后台配置不一致', $t, 'DOMAIN_NOT_SET'],
            [45009, 'reach max api daily quota limit', $m, 'QUOTA_EXCEEDED'], [45011, 'api minute-quota reach limit', $c, 'QUOTA_EXCEEDED'],
            [-1, 'system error', $m, 'WEIXIN_BUSY'],
            [40029, 'invalid code', $t, 'CODE_EXPIRED'], [40163, 'code been used', $t, 'CODE_EXPIRED'],
            [40055, 'invalid button url', $m, 'MENU_REJECTED'], [40007, 'invalid media_id', WeixinErrors::RESTORE, 'MENU_REJECTED'],
            [99999, 'never seen', $m, 'WEIXIN_ERROR'],
        ];
    }

    #[DataProvider('weixinErrors')]
    public function test_weixin_error_becomes_plain_words(int $code, string $raw, string $during, string $expect): void
    {
        $e = WeixinErrors::make($code, $raw, $during);
        $this->assertSame($expect, $e->errorCode);
        $this->assertPlain($e->getMessage(), $e->action);
        if ($expect === 'IP_NOT_ALLOWED') {
            $ip = $code === 40164 ? '1.2.3.4' : '10.9.8.7'; // 微信没说是哪个 IP 时用配置里的
            $this->assertSame($ip, $e->extra['ip']);
            $this->assertStringContainsString($ip, $e->getMessage());
        }
        if ($expect === 'DOMAIN_NOT_SET') {
            $this->assertStringContainsString('site.test', $e->action);
        }
        $this->assertPlain(WeixinErrors::unreachable($during)->getMessage(), WeixinErrors::unreachable($during)->action);
    }

    private function assertPlain(string $message, string $action): void
    {
        $this->assertNotSame('', $message);
        $this->assertNotSame('', $action);
        $this->assertDoesNotMatchRegularExpression('/errcode|errmsg|oauth|token|回调|access|redirect|invalid/iu', $message.$action);
        // AppID / AppSecret 只能跟着微信后台的中文叫法一起出现
        $this->assertDoesNotMatchRegularExpression('/(?<!开发者ID\()AppID|(?<!开发者密码\()AppSecret/u', $message.$action);
    }

    /** 上游的菜单 / 推送和向导共用同一份令牌 */
    public function test_upstream_client_shares_the_token(): void
    {
        $cid = $this->company();
        $this->saveCred($cid);
        $n = count($this->wxCalls);
        $this->assertSame('AT-'.self::APPID, app(WeixinOfficialAccountClient::class)->getAccessToken($cid));
        $this->assertCount($n, $this->wxCalls);
        $this->assertInstanceOf(BindService::class, app(BindService::class));
    }
}
