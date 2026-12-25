<?php

namespace Tests\Feature;

use App\Support\Jdy2\AmapProxy;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 高德地图配置和转发（overlay 新增文件）。高德一律是假的响应；密钥是编的。
 * 跑法：DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit --filter Jdy2AmapGatewayTest
 */
class Jdy2AmapGatewayTest extends TestCase
{
    private const KEY = 'testkey0testkey0testkey0testAAAA';

    private const CODE = 'testcode0testcode0testcode0tBBBB';

    private const GEO = '/api/v1/amap/_AMapService/v3/geocode/geo';

    /** @var list<ClientRequest> */
    private array $sent = [];

    /** @var array<string, mixed>|string|\Throwable */
    private $amap = ['status' => '1', 'info' => 'OK', 'infocode' => '10000', 'geocodes' => [['location' => '116.48,39.99']]];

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
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub', 'atomic.rules_url' => 'http://rules.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_log.enabled' => false,
            'jdy2_ops.enforce' => 'off', 'jdy2_ops.stepup_enforce' => 'off',
        ]);
        Schema::dropIfExists('jdy2_amap_settings');
        (require base_path('database/migrations/2026_12_24_600001_create_jdy2_amap_settings_table.php'))->up();
        $this->login();
    }

    private function login(string $identity = '企业超级管理员', bool $platform = true, int $company = 24): void
    {
        GatewayIdentity::flushMemo();
        \Illuminate\Support\Facades\Cache::flush(); // 「是不是平台企业」会缓存，换身份前清掉
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $r) use ($identity, $platform, $company) {
            $url = $r->url();
            if (str_starts_with($url, 'https://restapi.amap.com/')) {
                $this->sent[] = $r;
                if ($this->amap instanceof \Throwable) {
                    throw $this->amap;
                }

                return Http::response($this->amap, 200);
            }
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $company, 'username' => 'u5', 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'admin', 'perm_keys' => []], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
        $this->withHeader('Authorization', 'Bearer t');
    }

    private function fill(): void
    {
        $this->postJson('/api/v1/ops/config/amap', ['key' => self::KEY, 'security_code' => self::CODE])->assertOk();
    }

    /** 领通行 Cookie，之后的请求不再带登录口令（和高德脚本一样） */
    private function pass(): string
    {
        $res = $this->getJson('/api/v1/amap/config')->assertOk();
        $cookie = collect($res->headers->getCookies())->first(fn ($c) => $c->getName() === AmapProxy::COOKIE);
        $this->assertNotNull($cookie);
        $this->withoutHeader('Authorization');

        return $cookie->getValue();
    }

    private function hitProxy(string $url, ?string $cookie)
    {
        return $this->call('GET', $url, [], $cookie === null ? [] : [AmapProxy::COOKIE => $cookie]);
    }

    /** @return array<string, string> */
    private function query(int $i = 0): array
    {
        parse_str((string) parse_url($this->sent[$i]->url(), PHP_URL_QUERY), $q);

        return $q;
    }

    public function test_empty_config_says_not_configured_and_gives_no_pass(): void
    {
        $res = $this->getJson('/api/v1/amap/config')->assertOk()->assertJsonPath('data.configured', false)->assertJsonPath('data.key', '');
        $this->assertSame([], $res->headers->getCookies());
    }

    public function test_missing_table_is_not_configured_instead_of_500(): void
    {
        Schema::dropIfExists('jdy2_amap_settings');
        $this->getJson('/api/v1/amap/config')->assertOk()->assertJsonPath('data.configured', false);
        $this->getJson('/api/v1/ops/config/amap')->assertOk()->assertJsonPath('data.configured', false);
    }

    public function test_save_then_only_tails_are_shown_and_code_is_encrypted(): void
    {
        $res = $this->postJson('/api/v1/ops/config/amap', ['key' => ' '.self::KEY.' ', 'security_code' => self::CODE])->assertOk();
        $res->assertJsonPath('data.key_tail', 'AAAA')->assertJsonPath('data.security_tail', 'BBBB')->assertJsonPath('data.configured', true);
        $get = $this->getJson('/api/v1/ops/config/amap')->assertOk();
        foreach ([$res, $get] as $r) {
            $this->assertStringNotContainsString(self::KEY, $r->getContent());
            $this->assertStringNotContainsString(self::CODE, $r->getContent());
        }
        $row = DB::table('jdy2_amap_settings')->first();
        $this->assertStringNotContainsString(self::CODE, $row->security_code);
        $this->assertSame(self::CODE, Crypt::decryptString($row->security_code));
        $this->assertSame(5, (int) $row->updated_by);
    }

    public function test_save_rules(): void
    {
        $u = '/api/v1/ops/config/amap';
        $this->postJson($u, [])->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_SAVE');
        $this->postJson($u, ['key' => self::KEY])->assertStatus(422)->assertJsonPath('code', 'SECURITY_REQUIRED');
        $this->postJson($u, ['security_code' => self::CODE])->assertStatus(422)->assertJsonPath('code', 'KEY_REQUIRED');
        $this->postJson($u, ['key' => self::KEY, 'security_code' => self::KEY])->assertStatus(422)->assertJsonPath('code', 'SAME_VALUE');
        $this->postJson($u, ['key' => 'short', 'security_code' => self::CODE])->assertStatus(422)->assertJsonPath('code', 'BAD_FORMAT');
        $this->postJson($u, ['key' => ['a'], 'security_code' => self::CODE."\n<script>"])->assertStatus(422);
        $this->assertSame(0, DB::table('jdy2_amap_settings')->count());
        $this->fill();
        $this->postJson($u, ['key' => strrev(self::KEY)])->assertStatus(422)->assertJsonPath('code', 'SECURITY_REQUIRED');
        $this->postJson($u, ['security_code' => 'newcode0newcode0newcode0newcCCCC'])->assertOk()->assertJsonPath('data.key_tail', 'AAAA')->assertJsonPath('data.security_tail', 'CCCC');
    }

    public function test_clear(): void
    {
        $this->fill();
        $this->postJson('/api/v1/ops/config/amap/clear')->assertOk()->assertJsonPath('data.configured', false);
        $this->getJson('/api/v1/amap/config')->assertOk()->assertJsonPath('data.configured', false);
    }

    public function test_undecryptable_code_asks_to_fill_again(): void
    {
        $this->fill();
        DB::table('jdy2_amap_settings')->update(['security_code' => 'broken']);
        $this->getJson('/api/v1/ops/config/amap')->assertOk()->assertJsonPath('data.security_broken', true)->assertJsonPath('data.configured', false);
        $this->getJson('/api/v1/amap/config')->assertOk()->assertJsonPath('data.configured', false);
        $this->postJson('/api/v1/ops/config/amap', ['key' => self::KEY])->assertStatus(422);
    }

    public function test_only_platform_admin_can_touch_settings(): void
    {
        foreach ([['企业超级管理员', false], ['企业成员', true]] as [$identity, $platform]) {
            $this->login($identity, $platform);
            $this->getJson('/api/v1/ops/config/amap')->assertStatus(403);
            $this->postJson('/api/v1/ops/config/amap', ['key' => self::KEY, 'security_code' => self::CODE])->assertStatus(403);
            $this->postJson('/api/v1/ops/config/amap/clear')->assertStatus(403);
            $this->postJson('/api/v1/ops/config/amap/test')->assertStatus(403);
        }
        $this->login('管理员', true);
        $this->getJson('/api/v1/ops/config/amap')->assertOk();
        $this->withoutHeader('Authorization');
        $this->getJson('/api/v1/ops/config/amap')->assertStatus(401);
        $this->getJson('/api/v1/amap/config')->assertStatus(401);
        $this->assertSame(0, DB::table('jdy2_amap_settings')->count());
    }

    public function test_member_gets_key_and_pass_but_never_the_code(): void
    {
        $this->fill();
        $this->login('企业成员', false);
        $res = $this->getJson('/api/v1/amap/config')->assertOk()->assertJsonPath('data.configured', true)->assertJsonPath('data.key', self::KEY)
            ->assertJsonPath('data.service_path', '/api/v1/amap/_AMapService');
        $this->assertStringNotContainsString(self::CODE, $res->getContent().json_encode($res->headers->all()));
        $c = $res->headers->getCookies()[0];
        $this->assertTrue($c->isHttpOnly());
        $this->assertSame('strict', $c->getSameSite());
        $this->assertSame('/api/v1/amap', $c->getPath());
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    public function test_proxy_adds_code_on_server_and_wraps_callback(): void
    {
        $this->fill();
        $pass = $this->pass();
        $res = $this->hitProxy(self::GEO.'?key=someoneelse&jscode=zzz&callback=jsonp_1_&s=rsv3&city='.urlencode('全国').'&address='.urlencode('上海市人民广场').'&evil=1&appname=https%3A%2F%2Fx%2Fsecret-page', $pass);
        $res->assertOk();
        $this->assertStringStartsWith('/**/jsonp_1_({', $res->getContent());
        $this->assertStringStartsWith('application/javascript', (string) $res->headers->get('Content-Type'));
        $this->assertStringNotContainsString(self::CODE, $res->getContent());
        $q = $this->query();
        $this->assertSame(self::KEY, $q['key']);
        $this->assertSame(self::CODE, $q['jscode']);
        $this->assertSame('上海市人民广场', $q['address']);
        $this->assertSame('JSON', $q['output']);
        foreach (['evil', 'appname', 'callback'] as $gone) {
            $this->assertArrayNotHasKey($gone, $q);
        }
        $this->assertSame(['http://localhost/'], $this->sent[0]->header('Referer'));
        $this->assertSame([], $this->sent[0]->header('Authorization'));
        $this->assertSame([], $this->sent[0]->header('Cookie'));
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertOk()->assertJsonPath('status', '1');
    }

    public function test_proxy_needs_a_valid_pass(): void
    {
        $this->fill();
        $pass = $this->pass();
        $this->hitProxy(self::GEO.'?address=a', null)->assertStatus(401);
        $this->hitProxy(self::GEO.'?address=a', 'junk')->assertStatus(401);
        $this->hitProxy(self::GEO.'?address=a', Crypt::encryptString(json_encode(['p' => 'other', 'c' => 24, 'u' => 5, 'e' => time() + 99])))->assertStatus(401);
        $this->hitProxy(self::GEO.'?address=a', Crypt::encryptString(json_encode(['p' => 'amap', 'c' => 24, 'u' => 5, 'e' => time() - 1])))->assertStatus(401);
        $this->travel(16)->minutes();
        $this->assertCount(0, $this->sent);
        $this->travelBack();
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertOk();
    }

    public function test_proxy_only_forwards_listed_addresses(): void
    {
        $this->fill();
        $pass = $this->pass();
        foreach (['v3/place/text', 'v3/ip', 'v3/geocode/regeo', 'v3/geocode/geo/../../ip', 'v3/geocode//geo', 'V3/geocode/geo', 'v3/geocode/geo%2F..%2Fip',
            'https://evil.test/', '//evil.test', '@evil.test/', 'v3/geocode/geo%3Fx=1', 'v3/geocode/geo%00'] as $p) {
            $s = $this->hitProxy('/api/v1/amap/_AMapService/'.$p, $pass)->getStatusCode();
            $this->assertContains($s, [400, 404], $p);
        }
        $this->assertCount(0, $this->sent);
        $this->call('POST', self::GEO, [], [AmapProxy::COOKIE => $pass])->assertStatus(405);
        // 结尾多一个斜杠：框架会去掉，发出去的仍是名单里那一个地址
        $this->hitProxy(self::GEO.'/?address=a', $pass)->assertOk();
        $this->assertSame('/v3/geocode/geo', parse_url($this->sent[0]->url(), PHP_URL_PATH));
    }

    /** 换行、斜杠混在地址里也绕不过名单。直接交给框架内核处理，不经过测试工具对网址的整理 */
    public function test_newlines_and_slashes_cannot_escape_the_address_list(): void
    {
        $this->fill();
        $pass = $this->pass();
        $raw = function (string $tail) use ($pass): int {
            $req = \Illuminate\Http\Request::create('http://localhost', 'GET', [], [AmapProxy::COOKIE => $pass], [], ['HTTP_ACCEPT' => 'application/json']);
            $req->server->set('REQUEST_URI', self::GEO.$tail);
            $req->server->set('QUERY_STRING', (string) parse_url('http://localhost'.self::GEO.$tail, PHP_URL_QUERY));
            parse_str((string) $req->server->get('QUERY_STRING'), $q);
            $req->query->replace($q);

            return $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($req)->getStatusCode();
        };
        foreach (['%0A', '%0D%0A', '%0A/', '%0Av3/ip', '%0A/../../ip', '/%0A', '/../../ip', '/..%2F..%2Fip', '%0D%0AHost:%20evil.test', '%20', '%09', '%0B', '%C2%A0'] as $tail) {
            $code = $raw($tail.'?address=a');
            $this->assertContains($code, [400, 404], $tail);
        }
        $this->assertCount(0, $this->sent, '一个都不能发出去');
        // 只多斜杠：框架去掉后就是名单里那个地址，发出去的也只能是它
        foreach (['/', '//'] as $tail) {
            $raw($tail.'?address=a');
        }
        // 换行放在参数里：只会变成参数内容，改不了地址，也多不出请求头
        $this->assertSame(200, $raw('?address=a%0D%0AHost:%20evil.test%0D%0A%0D%0Ab&city=x%0A/../../ip'));
        $this->assertNotEmpty($this->sent);
        foreach ($this->sent as $r) {
            $this->assertStringStartsWith('https://restapi.amap.com/v3/geocode/geo?', $r->url());
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $r->url());
            $this->assertStringNotContainsString('evil', implode(',', $r->header('Host')));
        }
    }

    public function test_bad_callback_is_refused_and_body_cannot_break_out(): void
    {
        $this->fill();
        $pass = $this->pass();
        foreach (['alert(1)//', 'a;b', '<script>', "a\nb", "a\u{2028}b", 'a.', str_repeat('a', 80)] as $cb) {
            $this->hitProxy(self::GEO.'?address=a&callback='.urlencode($cb), $pass)->assertStatus(400);
        }
        $this->hitProxy(self::GEO.'?address=a&callback[]=x', $pass)->assertStatus(400);
        $this->assertCount(0, $this->sent);
        // 首尾空白框架会先去掉，回的是去掉以后的名字
        $this->assertStringStartsWith('/**/a({', $this->hitProxy(self::GEO.'?address=a&callback=a%0A', $pass)->getContent());
        $this->amap = ['status' => '1', 'info' => '</script><script>alert(1)</script>'];
        $this->assertStringNotContainsString('<script', $this->hitProxy(self::GEO.'?address=a&callback=cb', $pass)->getContent());
    }

    public function test_rate_limit_per_user(): void
    {
        config(['jdy2_amap.per_user_minute' => 3]);
        $this->fill();
        $pass = $this->pass();
        for ($i = 0; $i < 3; $i++) {
            $this->hitProxy(self::GEO.'?address=a', $pass)->assertOk();
        }
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertStatus(429);
        $this->assertStringContainsString('10004', $this->hitProxy(self::GEO.'?address=a&callback=cb', $pass)->assertOk()->getContent());
        $this->assertCount(3, $this->sent);
    }

    public function test_rate_limit_per_company_day(): void
    {
        config(['jdy2_amap.per_company_day' => 2]);
        $this->fill();
        $pass = $this->pass();
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertOk();
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertOk();
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertStatus(429);
        $this->assertCount(2, $this->sent);
    }

    public function test_upstream_failure_never_leaks_the_code(): void
    {
        $this->fill();
        $pass = $this->pass();
        $logged = '';
        Log::listen(function ($m) use (&$logged) {
            $logged .= $m->message.json_encode($m->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $this->amap = new ConnectionException('cURL error 28 for https://restapi.amap.com/v3/geocode/geo?jscode='.self::CODE);
        $a = $this->hitProxy(self::GEO.'?address=a', $pass)->assertStatus(502)->getContent();
        foreach (['<html>oops</html>', ['status' => '1', 'echo' => self::CODE]] as $bad) {
            $this->amap = $bad;
            $a .= $this->hitProxy(self::GEO.'?address=a&callback=cb', $pass)->assertOk()->getContent();
        }
        $this->assertStringContainsString('jdy2_amap.upstream_failed', $logged);
        $this->assertStringNotContainsString(self::CODE, $a.$logged);
        $this->assertStringNotContainsString(self::KEY, $a.$logged);
    }

    public function test_settings_cleared_after_pass_was_given(): void
    {
        $this->fill();
        $pass = $this->pass();
        DB::table('jdy2_amap_settings')->update(['web_key' => null, 'security_code' => null]);
        $this->hitProxy(self::GEO.'?address=a', $pass)->assertStatus(503);
        $this->assertCount(0, $this->sent);
    }

    public function test_try_button(): void
    {
        $u = '/api/v1/ops/config/amap/test';
        $this->postJson($u)->assertStatus(422);
        $this->fill();
        $this->postJson($u)->assertOk()->assertJsonPath('data.passed', true);
        foreach (['10008' => '对不上', '10006' => '域名', '10009' => 'Web端', '99999' => '99999'] as $code => $say) {
            $this->amap = ['status' => '0', 'info' => 'X', 'infocode' => (string) $code];
            $this->assertStringContainsString((string) $say, $this->postJson($u)->assertOk()->assertJsonPath('data.passed', false)->json('data.message'));
        }
        $this->amap = 'nope';
        $this->postJson($u)->assertOk()->assertJsonPath('data.passed', false);
        $this->postJson($u)->assertStatus(429);
    }
}
