<?php

namespace App\Market\Tests;

use App\Market\Support\MarketClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * ME（MD 复核 S4）：installer → market 的 installer-events、install-token/verify 用 installer 专用口令 INSTALLER_MARKET_TOKEN
 * （market 只认这一把）；网关 platform-info 仍用网关的 MARKET_INTERNAL_TOKEN。
 */
final class MarketTokenTest extends MarketTestBase
{
    public function test_events_and_token_verify_use_installer_market_token(): void
    {
        config(['installer_market.market.url' => 'http://market.test', 'installer_market.market.token' => 'tok-installer', 'installer_market.gateway.url' => 'http://gw.test',
            'installer_market.gateway.token' => 'tok-public']);
        Http::fake([
            'market.test/api/v1/internal/market/install-token/verify*' => Http::response(['code' => 'OK', 'data' => ['company_id' => 5, 'license_id' => 7, 'version_id' => 1, 'package_sha256' => str_repeat('a', 64), 'mode' => 'COPY']]),
            'market.test/*' => Http::response(['code' => 'OK', 'data' => ['accepted' => true]]),
            'gw.test/*' => Http::response(['code' => 'OK', 'data' => ['version' => '1.0.0']]),
        ]);
        $c = new MarketClient();
        $c->verifyToken('t1');
        DB::table('ins_task_events')->insert(['task_id' => 1, 'event_uid' => 'u1', 'type' => 'sign.done', 'payload_json' => json_encode(['event_uid' => 'u1', 'type' => 'sign.done']),
            'status' => 'PENDING', 'tries' => 0, 'next_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, $c->flush());
        $c->platformInfo();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'install-token/verify') && $r->header('X-Market-Internal-Token') === ['tok-installer']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'installer-events') && $r->header('X-Market-Internal-Token') === ['tok-installer']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'platform-info') && $r->header('X-Market-Internal-Token') === ['tok-public']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'market.test') && $r->header('X-Market-Internal-Token') === ['tok-public']);
    }
}
