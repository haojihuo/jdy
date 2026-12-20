<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinPushService;
use App\Jobs\SendWeixinPushJob;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use App\Models\Tenant\WeixinInboundMessage;
use App\Models\Tenant\WeixinPush;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WeixinPushTest extends TestCase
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
        config(['queue.default' => 'sync']);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create('weixin_push', function (Blueprint $table): void {
                $table->id();
                $table->string('push_mode', 32);
                $table->string('title', 64);
                $table->string('link_url', 512)->nullable();
                $table->string('image_url', 512)->nullable();
                $table->text('content');
                $table->json('target_openids');
                $table->string('status', 16)->default('pending');
                $table->unsignedInteger('success_count')->default(0);
                $table->unsignedInteger('fail_count')->default(0);
                $table->json('result_detail')->nullable();
                $table->text('error_message')->nullable();
                $table->dateTime('sent_at')->nullable();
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
                $table->string('wechat_msg_id', 64)->nullable();
                $table->mediumText('raw_payload')->nullable();
                $table->boolean('replied')->default(false);
                $table->dateTime('received_at');
                $table->timestamps();
            });
    }

    public function test_list_recipients_from_inbound(): void
    {
        $this->prepareTenantSqlite();

        WeixinInboundMessage::query()->create([
            'openid' => 'oid_a',
            'nickname' => 'Alice',
            'avatar_url' => null,
            'msg_type' => 'text',
            'content' => 'hi',
            'event_key' => null,
            'wechat_msg_id' => 'm1',
            'raw_payload' => null,
            'replied' => false,
            'received_at' => '2026-07-31 10:00:00',
        ]);
        WeixinInboundMessage::query()->create([
            'openid' => 'oid_a',
            'nickname' => 'Alice',
            'avatar_url' => null,
            'msg_type' => 'text',
            'content' => 'hi2',
            'event_key' => null,
            'wechat_msg_id' => 'm2',
            'raw_payload' => null,
            'replied' => false,
            'received_at' => '2026-07-31 11:00:00',
        ]);
        WeixinInboundMessage::query()->create([
            'openid' => 'oid_b',
            'nickname' => null,
            'avatar_url' => null,
            'msg_type' => 'text',
            'content' => 'x',
            'event_key' => null,
            'wechat_msg_id' => 'm3',
            'raw_payload' => null,
            'replied' => false,
            'received_at' => '2026-07-31 09:00:00',
        ]);

        $items = app(WeixinPushService::class)->listRecipients();
        $this->assertCount(2, $items);
        $this->assertSame('oid_a', $items[0]['openid']);
        $this->assertSame('Alice', $items[0]['nickname']);
        $this->assertArrayHasKey('within_48h', $items[0]);
        $this->assertSame('oid_b', $items[1]['openid']);
        $this->assertSame('微信用户·id_b', $items[1]['nickname']);

        $filtered = app(WeixinPushService::class)->listRecipients(200, 'Alice');
        $this->assertCount(1, $filtered);
        $this->assertSame('oid_a', $filtered[0]['openid']);
    }

    public function test_create_and_dispatch_sends_customer_service_text(): void
    {
        $this->prepareTenantSqlite();
        Cache::flush();
        Bus::fake();

        $company = Company::query()->create([
            'name' => 'Push Co',
            'code' => 'WX-PUSH-001',
            'provision_status' => 'ready',
        ]);
        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'appid' => 'wx_app',
            'appsecret' => 'wx_secret',
            'token' => 'tok',
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        Http::fake([
            'api.weixin.qq.com/cgi-bin/stable_token*' => Http::response([
                'access_token' => 'atok',
                'expires_in' => 7200,
            ], 200),
            'api.weixin.qq.com/cgi-bin/message/custom/send*' => Http::response([
                'errcode' => 0,
                'errmsg' => 'ok',
            ], 200),
        ]);

        $service = app(WeixinPushService::class);
        $created = $service->createAndDispatch((int) $company->id, [
            'push_mode' => 'customer_service',
            'title' => 'Hello',
            'content' => 'World',
            'target_openids' => ['oid_zhang'],
        ]);

        $this->assertSame(WeixinPush::STATUS_PENDING, $created['status']);
        Bus::assertDispatched(SendWeixinPushJob::class);

        $service->executePush((int) $company->id, (int) $created['id']);

        $row = WeixinPush::query()->find($created['id']);
        $this->assertNotNull($row);
        $this->assertSame(WeixinPush::STATUS_SUCCESS, $row->status);
        $this->assertSame(1, $row->success_count);
        $this->assertSame(0, $row->fail_count);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/cgi-bin/message/custom/send')
                && ($request['touser'] ?? null) === 'oid_zhang'
                && ($request['msgtype'] ?? null) === 'text';
        });
    }
}
