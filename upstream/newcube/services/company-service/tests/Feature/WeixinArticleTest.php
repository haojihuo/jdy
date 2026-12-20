<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinArticleService;
use App\Domain\Weixin\WeixinBroadcastCapabilityService;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use App\Models\Tenant\WeixinArticle;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WeixinArticleTest extends TestCase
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
            ->create('weixin_article', function (Blueprint $table): void {
                $table->id();
                $table->string('biz_type', 16);
                $table->string('title', 64);
                $table->string('description', 255)->nullable();
                $table->string('link_url', 512)->nullable();
                $table->string('image_url', 512)->nullable();
                $table->mediumText('content')->nullable();
                $table->boolean('enabled')->default(true);
                $table->integer('sort_no')->default(0);
                $table->string('broadcast_status', 16)->nullable();
                $table->string('broadcast_msg_id', 64)->nullable();
                $table->string('broadcast_error', 512)->nullable();
                $table->timestamp('broadcast_at')->nullable();
                $table->timestamps();
            });
    }

    public function test_create_and_list_message_articles(): void
    {
        $this->prepareTenantSqlite();
        $service = app(WeixinArticleService::class);

        $created = $service->create([
            'biz_type' => 'message',
            'title' => 'Launch',
            'description' => 'desc',
            'link_url' => 'https://example.com',
            'image_url' => 'https://example.com/cover.jpg',
            'content' => '<p>hello</p>',
        ]);

        $this->assertSame('message', $created['biz_type']);
        $this->assertSame('Launch', $created['title']);
        $this->assertSame('draft', $created['broadcast_status']);

        $page = $service->list('message', 'Launch', 1, 15, 'updated_at', 'desc');
        $this->assertSame(1, $page['total']);
        $this->assertSame('Launch', $page['items'][0]['title']);

        $publishPage = $service->list('publish', '', 1, 15, 'updated_at', 'desc');
        $this->assertSame(0, $publishPage['total']);
    }

    public function test_message_requires_cover_image(): void
    {
        $this->prepareTenantSqlite();
        $service = app(WeixinArticleService::class);

        $this->expectException(ValidationException::class);
        $service->create([
            'biz_type' => 'message',
            'title' => 'Launch',
            'description' => 'desc',
            'link_url' => 'https://example.com',
        ]);
    }

    public function test_publish_requires_content(): void
    {
        $this->prepareTenantSqlite();
        $service = app(WeixinArticleService::class);

        $this->expectException(ValidationException::class);
        $service->create([
            'biz_type' => 'publish',
            'title' => 'Only title',
            'content' => '   ',
        ]);
    }

    public function test_update_and_delete_publish(): void
    {
        $this->prepareTenantSqlite();
        $service = app(WeixinArticleService::class);

        $created = $service->create([
            'biz_type' => 'publish',
            'title' => 'News',
            'content' => '<p>body</p>',
        ]);

        $updated = $service->update((int) $created['id'], [
            'title' => 'News 2',
            'content' => '<p>body2</p>',
        ]);
        $this->assertSame('News 2', $updated['title']);

        $service->delete((int) $created['id'], 'publish');
        $this->assertSame(0, WeixinArticle::query()->count());
    }

    public function test_broadcast_falls_back_to_draft_when_uploadnews_unauthorized(): void
    {
        $this->prepareTenantSqlite();
        Cache::flush();

        $company = Company::query()->create([
            'name' => 'Broadcast Co',
            'code' => 'WX-BC-001',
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

        $service = app(WeixinArticleService::class);
        $created = $service->create([
            'biz_type' => 'message',
            'title' => 'Mass News',
            'description' => 'desc',
            'link_url' => 'https://example.com/a',
            'image_url' => 'https://example.com/cover.jpg',
            'content' => '<p>body</p>',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, '/cgi-bin/stable_token')) {
                return Http::response(['access_token' => 'token', 'expires_in' => 7200], 200);
            }
            if (str_contains($url, 'example.com/cover.jpg')) {
                return Http::response(str_repeat('x', 64), 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_contains($url, '/cgi-bin/media/upload') && ! str_contains($url, 'uploadnews')) {
                return Http::response(['media_id' => 'tmp_thumb'], 200);
            }
            if (str_contains($url, '/cgi-bin/media/uploadnews')) {
                return Http::response(['errcode' => 48001, 'errmsg' => 'api unauthorized'], 200);
            }
            if (str_contains($url, '/cgi-bin/material/add_material')) {
                return Http::response(['media_id' => 'perm_thumb'], 200);
            }
            if (str_contains($url, '/cgi-bin/draft/add')) {
                return Http::response(['media_id' => 'draft_media'], 200);
            }
            if (str_contains($url, '/cgi-bin/message/mass/sendall')) {
                return Http::response(['errcode' => 0, 'msg_id' => 99], 200);
            }

            return Http::response(['errcode' => 0], 200);
        });

        $result = $service->broadcastToAll((int) $company->id, (int) $created['id']);
        $this->assertSame('success', $result['broadcast_status']);
        $this->assertSame('99', $result['broadcast_msg_id']);
    }

    public function test_capability_probe_marks_unauthorized(): void
    {
        Cache::flush();
        $company = Company::query()->create([
            'name' => 'Cap Co',
            'code' => 'WX-CAP-001',
            'provision_status' => 'ready',
        ]);
        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'appid' => 'wx_cap',
            'appsecret' => 'wx_secret',
            'token' => 'tok',
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        Http::fake([
            'https://api.weixin.qq.com/cgi-bin/stable_token*' => Http::response([
                'access_token' => 'token',
                'expires_in' => 7200,
            ], 200),
            'https://api.weixin.qq.com/cgi-bin/media/uploadnews*' => Http::response([
                'errcode' => 48001,
                'errmsg' => 'api unauthorized',
            ], 200),
            'https://api.weixin.qq.com/cgi-bin/draft/count*' => Http::response([
                'errcode' => 48001,
                'errmsg' => 'api unauthorized',
            ], 200),
            'https://api.weixin.qq.com/cgi-bin/message/mass/sendall*' => Http::response([
                'errcode' => 48001,
                'errmsg' => 'api unauthorized',
            ], 200),
        ]);

        $cap = app(WeixinBroadcastCapabilityService::class)->get((int) $company->id, true);
        $this->assertFalse($cap['can_broadcast']);
        $this->assertFalse($cap['uploadnews_allowed']);
        $this->assertFalse($cap['mass_send_allowed']);
        $this->assertSame('probe', $cap['source']);
    }
}
