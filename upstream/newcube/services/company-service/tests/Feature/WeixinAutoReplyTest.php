<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinAutoReplyService;
use App\Domain\Weixin\WeixinCallbackService;
use App\Domain\Weixin\WeixinConfigService;
use App\Domain\Weixin\WeixinFollowerService;
use App\Domain\Weixin\WeixinOfficialAccountClient;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use App\Models\Tenant\WeixinAutoReply;
use App\Models\Tenant\WeixinInboundMessage;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class WeixinAutoReplyTest extends TestCase
{
    use RefreshDatabase;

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
    }

    public function test_match_contain_and_build_text_reply(): void
    {
        $this->prepareTenantSqlite();

        WeixinAutoReply::query()->create([
            'keyword' => 'hello',
            'match_mode' => 'contain',
            'title' => 'Greeting',
            'description' => 'desc',
            'link_url' => null,
            'image_url' => null,
            'content' => '<p>Hi there</p>',
            'enabled' => true,
            'sort_no' => 10,
        ]);

        $service = app(WeixinAutoReplyService::class);
        $rule = $service->matchRule([
            'msg_type' => 'text',
            'content' => 'say hello please',
            'event' => null,
            'event_key' => null,
        ]);
        $this->assertNotNull($rule);
        $this->assertSame('hello', $rule->keyword);

        $xml = $service->buildReplyXml($rule, 'openid_user', 'gh_oa');
        $this->assertNotNull($xml);
        $this->assertStringContainsString('<MsgType><![CDATA[text]]></MsgType>', $xml);
        $this->assertStringContainsString('Hi there', $xml);
        $this->assertStringContainsString('<ToUserName><![CDATA[openid_user]]></ToUserName>', $xml);
        $this->assertStringContainsString('<FromUserName><![CDATA[gh_oa]]></FromUserName>', $xml);
    }

    public function test_callback_returns_reply_xml_and_marks_replied(): void
    {
        $this->prepareTenantSqlite();

        $company = Company::query()->create([
            'name' => 'Auto Reply Co',
            'code' => 'WX-AR-001',
            'provision_status' => 'ready',
        ]);
        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'token' => 'tok',
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        WeixinAutoReply::query()->create([
            'keyword' => '??',
            'match_mode' => 'contain',
            'title' => 'Promo',
            'description' => 'promo desc',
            'link_url' => 'https://example.com/promo',
            'image_url' => 'https://example.com/a.jpg',
            'content' => 'body',
            'enabled' => true,
            'sort_no' => 1,
        ]);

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
  <Content><![CDATA[???????]]></Content>
  <MsgId>9988776655443322</MsgId>
</xml>
XML;

        $result = $service->persistInboundXml((int) $company->id, $xml);
        $this->assertTrue($result['stored']);
        $this->assertNotNull($result['reply_xml']);
        $this->assertStringContainsString('<MsgType><![CDATA[news]]></MsgType>', (string) $result['reply_xml']);
        $this->assertStringContainsString('Promo', (string) $result['reply_xml']);

        $row = WeixinInboundMessage::query()->find($result['id']);
        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->replied);
    }

    public function test_subscribe_keyword_matches_follow_event(): void
    {
        $this->prepareTenantSqlite();

        WeixinAutoReply::query()->create([
            'keyword' => '??',
            'match_mode' => 'exact',
            'title' => 'Welcome',
            'description' => 'welcome desc',
            'content' => 'thanks for follow',
            'enabled' => true,
            'sort_no' => 0,
        ]);

        $service = app(WeixinAutoReplyService::class);
        $rule = $service->matchRule([
            'msg_type' => 'event',
            'content' => null,
            'event' => 'subscribe',
            'event_key' => null,
        ]);
        $this->assertNotNull($rule);
        $this->assertSame('??', $rule->keyword);
    }
}
