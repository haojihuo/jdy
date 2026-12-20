<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinAutoReplyService;
use App\Domain\Weixin\WeixinCallbackService;
use App\Domain\Weixin\WeixinConfigService;
use App\Domain\Weixin\WeixinFollowerService;
use App\Domain\Weixin\WeixinInboundService;
use App\Domain\Weixin\WeixinOfficialAccountClient;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use App\Models\Tenant\WeixinInboundMessage;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class WeixinCallbackTest extends TestCase
{
    use RefreshDatabase;

    private function sign(string $token, string $timestamp, string $nonce): string
    {
        $parts = [$token, $timestamp, $nonce];
        sort($parts, SORT_STRING);

        return sha1(implode('', $parts));
    }

    private function seedCompanyWithToken(string $token = 'wx_token_demo'): Company
    {
        $company = Company::query()->create([
            'name' => 'Weixin Callback Co',
            'code' => 'WX-CB-001',
            'provision_status' => 'ready',
        ]);

        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'token' => $token,
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        return $company;
    }

    private function prepareTenantSqlite(): void
    {
        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('weixin_inbound_message', function (Blueprint $table): void {
                $table->id();
                $table->string('openid', 128);
                $table->string('nickname', 64)->nullable();
                $table->string('avatar_url', 512)->nullable();
                $table->string('msg_type', 32);
                $table->text('content')->nullable();
                $table->string('event_key', 128)->nullable();
                $table->string('wechat_msg_id', 64)->nullable()->unique();
                $table->mediumText('raw_payload')->nullable();
                $table->boolean('replied')->default(false);
                $table->dateTime('received_at');
                $table->timestamps();
            });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('weixin_follower', function (Blueprint $table): void {
                $table->id();
                $table->string('openid', 128)->unique();
                $table->string('unionid', 128)->nullable();
                $table->string('nickname', 64)->nullable();
                $table->string('avatar_url', 512)->nullable();
                $table->string('remark_name', 64)->nullable();
                $table->string('subscribe_status', 16)->default('subscribed');
                $table->string('source', 32)->default('inbound');
                $table->timestamp('last_interact_at')->nullable();
                $table->timestamp('profile_synced_at')->nullable();
                $table->timestamps();
            });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('weixin_auto_reply', function (Blueprint $table): void {
                $table->id();
                $table->string('keyword', 64);
                $table->string('match_mode', 16)->default('contain');
                $table->string('title', 64);
                $table->string('description', 255)->nullable();
                $table->string('link_url', 512)->nullable();
                $table->string('image_url', 512)->nullable();
                $table->mediumText('content')->nullable();
                $table->boolean('enabled')->default(true);
                $table->integer('sort_no')->default(0);
                $table->timestamps();
            });
    }

    public function test_callback_rejects_invalid_signature(): void
    {
        $company = $this->seedCompanyWithToken('secret_token');

        $this->get('/api/v1/weixin/callback?cid='.$company->id.'&signature=bad&timestamp=1&nonce=n&echostr=hello')
            ->assertStatus(403);
    }

    public function test_callback_get_echostr_with_valid_signature(): void
    {
        $company = $this->seedCompanyWithToken('secret_token');
        $timestamp = '1710000000';
        $nonce = 'nonce_abc';
        $signature = $this->sign('secret_token', $timestamp, $nonce);

        $this->get('/api/v1/weixin/callback?cid='.$company->id
            .'&signature='.$signature
            .'&timestamp='.$timestamp
            .'&nonce='.$nonce
            .'&echostr=hello_echo')
            ->assertOk()
            ->assertSee('hello_echo', false);
    }

    public function test_callback_service_persists_text_message(): void
    {
        $company = $this->seedCompanyWithToken('secret_token');
        $this->prepareTenantSqlite();

        $tenantConn = Mockery::mock(TenantConnectionManager::class);
        $tenantConn->shouldReceive('configureMysql')->andReturnNull();

        $tenantMig = Mockery::mock(TenantMysqlMigrationService::class);
        $tenantMig->shouldReceive('ensureSchema')->andReturnNull();

        $wechatClient = Mockery::mock(WeixinOfficialAccountClient::class);
        $wechatClient->shouldReceive('getUserInfo')->andReturn(null);
        $followers = new WeixinFollowerService($wechatClient);

        $service = new WeixinCallbackService(
            app(WeixinConfigService::class),
            $tenantConn,
            $tenantMig,
            app(WeixinAutoReplyService::class),
            $followers,
        );

        $xml = <<<'XML'
<xml>
  <ToUserName><![CDATA[gh_to]]></ToUserName>
  <FromUserName><![CDATA[openid_zhang]]></FromUserName>
  <CreateTime>1710000000</CreateTime>
  <MsgType><![CDATA[text]]></MsgType>
  <Content><![CDATA[hello weixin]]></Content>
  <MsgId>1234567890123456</MsgId>
</xml>
XML;

        $result = $service->persistInboundXml((int) $company->id, $xml);
        $this->assertTrue($result['stored']);
        $this->assertNotNull($result['id']);

        $row = WeixinInboundMessage::query()->find($result['id']);
        $this->assertNotNull($row);
        $this->assertSame('openid_zhang', $row->openid);
        $this->assertSame('text', $row->msg_type);
        $this->assertSame('hello weixin', $row->content);
        $this->assertSame('1234567890123456', $row->wechat_msg_id);

        $dup = $service->persistInboundXml((int) $company->id, $xml);
        $this->assertFalse($dup['stored']);
        $this->assertSame($result['id'], $dup['id']);
        $this->assertSame(1, WeixinInboundMessage::query()->count());
    }

    public function test_inbound_service_lists_with_keyword(): void
    {
        $this->prepareTenantSqlite();

        WeixinInboundMessage::query()->create([
            'openid' => 'oa_1',
            'nickname' => 'Zhang',
            'avatar_url' => null,
            'msg_type' => 'text',
            'content' => 'alpha',
            'event_key' => null,
            'wechat_msg_id' => 'm1',
            'raw_payload' => null,
            'replied' => false,
            'received_at' => '2026-07-30 10:00:00',
        ]);
        WeixinInboundMessage::query()->create([
            'openid' => 'oa_2',
            'nickname' => 'Li',
            'avatar_url' => null,
            'msg_type' => 'text',
            'content' => 'beta',
            'event_key' => null,
            'wechat_msg_id' => 'm2',
            'raw_payload' => null,
            'replied' => false,
            'received_at' => '2026-07-30 11:00:00',
        ]);

        $service = app(WeixinInboundService::class);
        $page = $service->list('Zhang', 1, 15, 'received_at', 'desc');
        $this->assertSame(1, $page['total']);
        $this->assertSame('oa_1', $page['items'][0]['openid']);
    }
}
