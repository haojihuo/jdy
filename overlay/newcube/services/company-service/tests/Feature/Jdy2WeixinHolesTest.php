<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinOfficialAccountClient;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Throwable;

/**
 * 契约 product/31 第 7 节必修漏洞 1、2（company-service 一侧）。
 * 这个文件不引用任何新增的类：拿到没打补丁的代码上跑，每一条都应当失败（G1.md 有记录）。
 */
class Jdy2WeixinHolesTest extends TestCase
{
    use RefreshDatabase;

    private const APPID = 'wx0123456789abcdef';

    private static function secret(string $c): string
    {
        return str_repeat($c, 32);
    }

    private function company(string $code, ?string $appid, ?string $secret, ?string $token = null): Company
    {
        return Company::query()->create(['name' => $code, 'code' => $code, 'wechat_appid' => $appid, 'wechat_appsecret' => $secret, 'wechat_token' => $token]);
    }

    /** 漏洞 1：乙企业填甲的 AppID、密钥随便写，不能用到甲缓存的令牌 */
    public function test_wrong_secret_cannot_reuse_another_companys_cached_token(): void
    {
        $right = self::secret('a');
        Http::fake(function (Request $r) use ($right) {
            $secret = $r->data()['secret'] ?? '';

            return $secret === $right ? Http::response(['access_token' => 'TOKEN-OF-A', 'expires_in' => 7200]) : Http::response(['errcode' => 40125, 'errmsg' => 'invalid appsecret']);
        });
        $a = $this->company('A', self::APPID, $right);
        $b = $this->company('B', self::APPID, self::secret('b'));
        $client = app(WeixinOfficialAccountClient::class);
        $this->assertSame('TOKEN-OF-A', $client->getAccessToken((int) $a->id));

        $got = null;
        try {
            $got = $client->getAccessToken((int) $b->id);
        } catch (Throwable) {
        }
        $this->assertNull($got, '乙企业用错误的密钥拿到了甲企业的令牌');
        // 甲的缓存也不能被乙清掉
        $client->forgetAccessToken((int) $b->id);
        Http::fake(fn () => $this->fail('甲的令牌应当还在缓存里'));
        $this->assertSame('TOKEN-OF-A', $client->getAccessToken((int) $a->id));
    }

    /** 漏洞 2：配置接口不回密钥 */
    public function test_config_never_returns_the_secret(): void
    {
        $c = $this->company('C', self::APPID, self::secret('c'));
        $h = ['X-Company-Id' => (string) $c->id];
        $get = $this->withHeaders($h)->getJson('/api/v1/weixin/config')->assertOk()->assertJsonPath('appsecret_set', true);
        $put = $this->withHeaders($h)->putJson('/api/v1/weixin/config', ['appid' => self::APPID, 'appsecret' => self::secret('d')])->assertOk();
        $this->assertStringNotContainsString(self::secret('c'), (string) $get->getContent());
        $this->assertStringNotContainsString(self::secret('d'), (string) $put->getContent());
    }

    /** 漏洞 2：「高级设置」密钥留空 = 不变；换 AppID 必须重填 */
    public function test_blank_secret_is_kept(): void
    {
        $c = $this->company('D', self::APPID, self::secret('c'), 'msg-token');
        $h = ['X-Company-Id' => (string) $c->id];
        $this->withHeaders($h)->putJson('/api/v1/weixin/config', ['appid' => self::APPID, 'appsecret' => '', 'address' => '某地'])->assertOk()->assertJsonPath('address', '某地');
        $this->assertDatabaseHas('company_weixin_config', ['company_id' => $c->id, 'appid' => self::APPID, 'appsecret' => self::secret('c'), 'token' => 'msg-token']);
        $this->assertDatabaseHas('companies', ['id' => $c->id, 'wechat_appsecret' => self::secret('c'), 'wechat_token' => 'msg-token']);

        $this->withHeaders($h)->putJson('/api/v1/weixin/config', ['appid' => 'wxffffffffffffffff', 'appsecret' => ''])->assertStatus(422);
        $this->assertDatabaseHas('company_weixin_config', ['company_id' => $c->id, 'appid' => self::APPID, 'appsecret' => self::secret('c')]);
    }

    /** 漏洞 2：企业资料的新建、修改接口不带出密钥；users-service 的内部读取照常 */
    public function test_company_responses_do_not_carry_wechat_secrets(): void
    {
        $c = $this->company('E', self::APPID, self::secret('e'), 'msg-token-e');
        $json = $c->fresh()->toJson();
        $this->assertStringNotContainsString(self::secret('e'), $json);
        $this->assertStringNotContainsString('msg-token-e', $json);

        $this->withHeader('X-Company-Id', (string) $c->id)->getJson('/api/v1/internal/weixin-credentials')
            ->assertOk()->assertJsonPath('appsecret', self::secret('e'));
    }

    /** 连不上微信时，抛出来的信息里不能有密钥（上游会把它写进日志，个别接口还会原样返回） */
    public function test_connection_failure_does_not_expose_the_secret(): void
    {
        config(['weixin.api_base_url' => 'http://127.0.0.1:9', 'weixin.http_timeout' => 1]);
        $c = $this->company('F', self::APPID, self::secret('f'));
        foreach (['getAccessToken' => [(int) $c->id], 'exchangeOAuthCode' => [(int) $c->id, 'CODE-123']] as $fn => $args) {
            try {
                app(WeixinOfficialAccountClient::class)->{$fn}(...$args);
                $this->fail('应当失败');
            } catch (Throwable $e) {
                $this->assertNotInstanceOf(ConnectionException::class, $e);
                $this->assertStringNotContainsString(self::secret('f'), $e->getMessage());
                $this->assertStringNotContainsString('CODE-123', $e->getMessage());
            }
        }
    }
}
