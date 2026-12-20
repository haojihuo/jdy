<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinMenuService;
use App\Domain\Weixin\WeixinOfficialAccountClient;
use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use App\Models\Tenant\WeixinMenu;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WeixinMenuTest extends TestCase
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
            ->create('weixin_menu', function (Blueprint $table): void {
                $table->id();
                $table->string('node_key', 64)->unique();
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->string('name', 16);
                $table->string('menu_type', 16);
                $table->string('url', 255)->nullable();
                $table->string('event_key', 128)->nullable();
                $table->integer('sort_no')->default(0);
                $table->boolean('enabled')->default(true);
                $table->dateTime('synced_at')->nullable();
                $table->timestamps();
            });
    }

    private function sampleTree(): array
    {
        return [
            [
                'id' => 'menu-1',
                'name' => '业务端',
                'type' => 'none',
                'url' => '',
                'key' => '',
                'sort' => 1,
                'enabled' => true,
                'children' => [
                    [
                        'id' => 'menu-1-1',
                        'name' => '应用中心',
                        'type' => 'link',
                        'url' => 'https://example.com/about',
                        'key' => '',
                        'sort' => 1,
                        'enabled' => true,
                        'children' => [],
                    ],
                ],
            ],
            [
                'id' => 'menu-2',
                'name' => '云平台',
                'type' => 'click',
                'url' => '',
                'key' => 'CONTACT_US',
                'sort' => 2,
                'enabled' => true,
                'children' => [],
            ],
        ];
    }

    public function test_menu_service_save_and_load_tree(): void
    {
        $this->prepareTenantSqlite();

        $service = app(WeixinMenuService::class);
        $saved = $service->saveTree($this->sampleTree());

        $this->assertCount(2, $saved);
        $this->assertSame('menu-1', $saved[0]['id']);
        $this->assertSame('link', $saved[0]['children'][0]['type']);
        $this->assertSame('click', $saved[1]['type']);
        $this->assertSame(2, WeixinMenu::query()->whereNull('parent_id')->count());
        $this->assertSame(1, WeixinMenu::query()->whereNotNull('parent_id')->count());
        $this->assertSame('view', WeixinMenu::query()->where('node_key', 'menu-1-1')->value('menu_type'));
    }

    public function test_menu_publish_calls_wechat_api(): void
    {
        $this->prepareTenantSqlite();
        Cache::flush();

        $company = Company::query()->create([
            'name' => 'Menu Co',
            'code' => 'WX-MENU-001',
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
            'https://api.weixin.qq.com/cgi-bin/stable_token*' => Http::response([
                'access_token' => 'token_abc',
                'expires_in' => 7200,
            ]),
            'https://api.weixin.qq.com/cgi-bin/menu/create*' => Http::response([
                'errcode' => 0,
                'errmsg' => 'ok',
            ]),
        ]);

        $service = app(WeixinMenuService::class);
        $result = $service->publishTree((int) $company->id, $this->sampleTree());

        $this->assertNotEmpty($result['published_at']);
        $this->assertNotNull(WeixinMenu::query()->whereNotNull('synced_at')->first());

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/cgi-bin/menu/create')) {
                return false;
            }

            $raw = $request->body();
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                return false;
            }

            // WeChat rejects \uxxxx escapes (40033); body must keep UTF-8 literals.
            $hasUnicodeEscape = (bool) preg_match('/\\\\u[0-9a-fA-F]{4}/', $raw);

            return ($decoded['button'][0]['name'] ?? null) === '业务端'
                && str_contains($raw, '"name":"业务端"')
                && ! $hasUnicodeEscape
                && ($decoded['button'][0]['sub_button'][0]['type'] ?? null) === 'view'
                && ($decoded['button'][1]['type'] ?? null) === 'click';
        });
    }

    public function test_access_token_cached(): void
    {
        Cache::flush();
        $company = Company::query()->create([
            'name' => 'Token Co',
            'code' => 'WX-TOK-001',
        ]);
        CompanyWeixinConfig::query()->create([
            'company_id' => $company->id,
            'appid' => 'wx_cache',
            'appsecret' => 'sec',
            'enable_visitor' => false,
            'enable_cube' => false,
        ]);

        Http::fake([
            'https://api.weixin.qq.com/cgi-bin/stable_token*' => Http::sequence()
                ->push(['access_token' => 't1', 'expires_in' => 7200])
                ->push(['access_token' => 't2', 'expires_in' => 7200]),
        ]);

        $client = app(WeixinOfficialAccountClient::class);
        $this->assertSame('t1', $client->getAccessToken((int) $company->id));
        $this->assertSame('t1', $client->getAccessToken((int) $company->id));
        Http::assertSentCount(1);
    }
}
