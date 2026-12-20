<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Support\BundleAllocator;
use App\Support\MarketException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OutboxTest extends TestCase
{
    public function test_cache_bust_goes_direct_with_internal_token(): void
    {
        Http::fake(['gateway.test/*' => Http::response(['code' => 'OK', 'data' => []])]);
        $ob = app(Outbox::class);
        $ob->enqueue('GATEWAY_CACHE_BUST', ['company_id' => 5], 'bust:5:x');
        $ob->enqueue('GATEWAY_CACHE_BUST', ['company_id' => 5], 'bust:5:x'); // 去重
        $this->assertSame(['done' => 1, 'failed' => 0, 'skipped' => 0], $ob->run());
        Http::assertSent(fn (Request $r) => $r->url() === 'http://gateway.test/api/v1/internal/market/cache-bust' && $r->header('X-Market-Internal-Token')[0] === 'test-internal-token'
            && $r->header('X-Forwarded-For') === [] && $r['company_id'] === 5);
    }

    public function test_failure_backs_off(): void
    {
        Http::fake(['gateway.test/*' => Http::response('boom', 500)]);
        $ob = app(Outbox::class);
        $ob->enqueue('GATEWAY_CACHE_BUST', ['company_id' => 5], 'bust:5:y');
        $this->assertSame(1, $ob->run()['failed']);
        $row = DB::table('mkt_outbox')->first();
        $this->assertSame('PENDING', $row->status);
        $this->assertSame(1, (int) $row->tries);
        $this->assertSame(0, $ob->run()['failed'] + $ob->run()['done']); // 还没到下次时间
    }

    public function test_bundle_hard_lines(): void
    {
        $items = [['base_cents' => 30000, 'mode' => 'BY_LIST_PRICE'], ['base_cents' => 20000, 'mode' => 'BY_LIST_PRICE'], ['base_cents' => 10000, 'mode' => 'BY_LIST_PRICE']];
        $r = BundleAllocator::allocate(48000, $items);
        $this->assertSame(48000, array_sum($r['alloc']));
        $this->assertSame(60000, $r['sum_base']);
        foreach ([[60000, 'PRICE_OUT_OF_RANGE'], [30000, 'BUNDLE_DISCOUNT_EXCEEDS_CAP']] as [$price, $code]) {
            try {
                BundleAllocator::allocate($price, $items);
                $this->fail('应拒绝 '.$price);
            } catch (MarketException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        try {
            BundleAllocator::allocate(48000, [['base_cents' => 30000, 'mode' => 'BY_LIST_PRICE', 'floor_cents' => 29000], ['base_cents' => 30000, 'mode' => 'BY_LIST_PRICE', 'floor_cents' => 29000]]);
            $this->fail('底价合计超组合价应拒绝');
        } catch (MarketException $e) {
            $this->assertSame('BUNDLE_BELOW_FLOOR', $e->errorCode);
        }
    }
}
