<?php

namespace Tests\Modules\Trade;

use App\Modules\License\Fulfillers\InstallFulfiller;
use App\Modules\Trade\Contracts\LineFulfiller;
use App\Modules\Trade\Services\Fulfillers;
use App\Modules\Trade\Services\Orders;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 已付款订单逐行开通：一行出错不影响其他行，失败的行自动重试 / 可手动重试 / 只退这一行，成功的不重复开通（M1 §8） */
class FulfilIsolationTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
        FlakyFulfiller::$fail = [];
        FlakyFulfiller::$starts = [];
        FlakyFulfiller::$afterGrant = false;
        Fulfillers::register('INSTALL', FlakyFulfiller::class);
    }

    protected function tearDown(): void
    {
        Fulfillers::register('INSTALL', InstallFulfiller::class);
        parent::tearDown();
    }

    /** 三件商品，第二件开通会报错；返回 [订单号, 第二件的 sku] */
    private function paidOrder(): array
    {
        $skus = array_map(fn ($c) => $this->makeProduct([], ['list_price_cents' => $c])[1], [1000, 2000, 3000]);
        FlakyFulfiller::$fail = [$skus[1]];
        $no = $this->buy(5, array_map(fn ($s) => ['sku_id' => $s], $skus));
        $this->billingPaid($no);
        $this->payCallback($no)->assertOk();

        return [$no, $skus[1]];
    }

    private function payCallback(string $no)
    {
        return $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => bin2hex(random_bytes(4))]);
    }

    /** @return list<string> */
    private function statuses(string $no): array
    {
        return DB::table('mkt_order_lines')->where('order_no', $no)->orderBy('line_no')->pluck('status')->all();
    }

    private function sweep(): void
    {
        $this->artisan('market:trade-sweep')->assertExitCode(0);
    }

    public function test_one_failed_line_does_not_stop_the_rest(): void
    {
        [$no] = $this->paidOrder();
        $this->assertSame(['TO_INSTALL', 'INSTALL_FAILED', 'TO_INSTALL'], $this->statuses($no));
        $this->assertSame(2, DB::table('lic_licenses')->where('company_id', 5)->count());
        $this->assertStringContainsString('开通失败', DB::table('mkt_order_logs')->where('order_no', $no)->where('line_no', 2)->where('to', 'INSTALL_FAILED')->value('reason'));
        $l = $this->getJson("/api/v1/market/orders/{$no}", $this->gw(5))->assertOk()->json('data.lines.1');
        $this->assertSame(['open', true], [$l['install']['stage'], $l['install']['can_retry']]);
    }

    /** 同一退款键同时来两次、另一笔退款同时到账：不报错，也不少记已退金额（用 SQL 监听在中间插一脚） */
    public function test_simultaneous_refunds_do_not_crash_or_lose_amounts(): void
    {
        [$no] = $this->paidOrder();
        $order = DB::table('mkt_orders')->where('order_no', $no)->first();
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 3)->first();
        $step = 0;
        DB::listen(function ($q) use (&$step, $no, $line) {
            if ($step === 0 && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'mkt_refunds') && in_array('rk-same', $q->bindings, true)) {
                $step = 1; // 别的进程先落了同一个键
                DB::table('mkt_refunds')->insert(['refund_key' => 'rk-same', 'order_no' => $no, 'company_id' => 5, 'source' => 'AFTERSALE', 'lines' => json_encode([['line_no' => 3, 'amount_cents' => 1000, 'revoke' => true]]),
                    'amount_cents' => 1000, 'reason' => '退', 'responsible' => 'PLATFORM', 'status' => 'PENDING', 'operator_id' => 900, 'approver_id' => 901, 'created_at' => now(), 'updated_at' => now()]);
            } elseif ($step === 1 && str_starts_with($q->sql, 'update') && str_contains($q->sql, 'mkt_refunds') && in_array('SUCCESS', $q->bindings, true)) {
                $step = 2;
            } elseif ($step === 2 && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'mkt_order_lines')) {
                $step = 3; // 读完这一行之后，另一笔 500 到账
                DB::table('mkt_order_lines')->where('id', $line->id)->increment('refunded_cents', 500);
            }
        });
        app(Orders::class)->refund($order, [['line_no' => 3, 'amount_cents' => 1000]], '退', 'rk-same', 'AFTERSALE', null, 900, 'PLATFORM', 901);
        $this->assertSame(3, $step);
        $this->assertSame(1, DB::table('mkt_refunds')->where('refund_key', 'rk-same')->count());
        $this->assertSame(1500, (int) DB::table('mkt_order_lines')->where('id', $line->id)->value('refunded_cents'));
    }

    public function test_auto_retry_opens_only_the_failed_line_and_replay_is_harmless(): void
    {
        [$no] = $this->paidOrder();
        FlakyFulfiller::$fail = [];
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame(['TO_INSTALL', 'TO_INSTALL', 'TO_INSTALL'], $this->statuses($no));
        $this->payCallback($no)->assertOk();
        app(Orders::class)->fulfil($no);
        $this->sweep();
        $this->assertSame(3, DB::table('lic_licenses')->where('company_id', 5)->count());
        $this->assertSame([1, 2, 1], array_values(FlakyFulfiller::$starts), '成功的行只开通一次');
        $this->travelBack();
    }

    public function test_customer_retries_a_failed_line(): void
    {
        [$no] = $this->paidOrder();
        $url = "/api/v1/market/orders/{$no}/lines/2/retry-install";
        $this->postJson($url, [], $this->gw(6))->assertStatus(404);
        $this->postJson($url, [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'INSTALL_FAILED');
        FlakyFulfiller::$fail = [];
        $this->postJson($url, [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'TO_INSTALL');
        $this->postJson($url, [], $this->gw(5))->assertStatus(409);
        $this->assertSame(3, DB::table('lic_licenses')->where('company_id', 5)->count());
    }

    /** 一直开通不了：只退这一行的钱，其他行照常 */
    public function test_only_the_failed_line_is_refunded(): void
    {
        [$no] = $this->paidOrder();
        foreach ([1, 2, 3] as $i) {
            $this->travel(40)->minutes();
            $this->sweep();
        }
        $this->assertNull(DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 2)->value('next_retry_at'));
        $this->assertSame(1, DB::table('mkt_notifications')->where('event', 'market.install.customer_failed')->count());
        $this->travel(49)->hours();
        $this->sweep();
        $this->sweep();
        $this->assertSame(['TO_INSTALL', 'REFUNDED', 'TO_INSTALL'], $this->statuses($no));
        $this->assertSame([0, 2000, 0], DB::table('mkt_order_lines')->where('order_no', $no)->orderBy('line_no')->pluck('refunded_cents')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2000, (int) DB::table('mkt_orders')->where('order_no', $no)->value('refunded_cents'));
        $this->assertSame(2, DB::table('lic_licenses')->where('company_id', 5)->where('state', 'ACTIVE')->count());
        $this->travelBack();
    }

    /** 授权已发出、后一步才报错：重试不重复发；最后退款时把它收回 */
    public function test_half_opened_line_is_not_granted_twice_and_is_revoked_on_refund(): void
    {
        FlakyFulfiller::$afterGrant = true;
        [$no] = $this->paidOrder();
        $this->assertSame(['TO_INSTALL', 'INSTALL_FAILED', 'TO_INSTALL'], $this->statuses($no));
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame(3, DB::table('lic_licenses')->where('company_id', 5)->count());
        $order = DB::table('mkt_orders')->where('order_no', $no)->first();
        app(Orders::class)->refund($order, [['line_no' => 2]], '退', 'rk-half', 'AFTERSALE', null, 900, 'PLATFORM', 901);
        $this->assertSame('REFUNDED', $this->statuses($no)[1]);
        $this->assertSame(2, DB::table('lic_licenses')->where('company_id', 5)->where('state', 'ACTIVE')->count());
        $this->travelBack();
    }

    /** 别的进程正在开通：不重复做；那个进程死了：占用过期后由定时任务接着做 */
    public function test_lease_blocks_concurrent_start_and_expires(): void
    {
        [$no] = $this->paidOrder();
        FlakyFulfiller::$fail = [];
        FlakyFulfiller::$starts = [];
        DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 2)->update(['status' => 'CREATED', 'next_retry_at' => Clock::now()->addMinutes(10)->format('Y-m-d H:i:s')]);
        app(Orders::class)->fulfil($no);
        $this->sweep();
        $this->assertSame([], FlakyFulfiller::$starts);
        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame('TO_INSTALL', $this->statuses($no)[1]);
        $this->travelBack();
    }

    /** 依赖失败行的行被挡住；前一行恢复并交付后继续 */
    public function test_dependent_of_failed_line_is_blocked(): void
    {
        $skus = array_map(fn ($c) => $this->makeProduct([], ['list_price_cents' => $c])[1], [1000, 2000]);
        FlakyFulfiller::$fail = [$skus[0]];
        $no = $this->buy(5, array_map(fn ($s) => ['sku_id' => $s], $skus));
        DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 2)->update(['depends_on_line_no' => 1]);
        $this->billingPaid($no);
        $this->payCallback($no)->assertOk();
        $this->assertSame(['INSTALL_FAILED', 'BLOCKED'], $this->statuses($no));
        DB::table('mkt_order_lines')->where('order_no', $no)->where('line_no', 1)->update(['next_retry_at' => null, 'failed_at' => Clock::now()->subHours(49)->format('Y-m-d H:i:s')]);
        $this->sweep();
        $this->assertSame(['REFUNDED', 'REFUNDED'], $this->statuses($no));
        $this->assertSame(3000, (int) DB::table('mkt_orders')->where('order_no', $no)->value('refunded_cents'));
    }
}

/** 对指定 sku 报错的安装行处理器；其余照真的做 */
final class FlakyFulfiller implements LineFulfiller
{
    /** @var list<int> */
    public static array $fail = [];

    /** @var array<int, int> 行号 => 开通次数 */
    public static array $starts = [];

    /** true = 授权已经发出去才报错 */
    public static bool $afterGrant = false;

    public function __construct(private readonly InstallFulfiller $real) {}

    public function start(object $line, object $order): void
    {
        self::$starts[(int) $line->line_no] = (self::$starts[(int) $line->line_no] ?? 0) + 1;
        ksort(self::$starts);
        if (in_array((int) $line->sku_id, self::$fail, true)) {
            if (self::$afterGrant) {
                app(\App\Modules\License\Services\Licenses::class)->grant(['company_id' => (int) $order->company_id, 'product_id' => (int) $line->product_id, 'sku_id' => (int) $line->sku_id,
                    'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'ol:'.$order->order_no.':'.$line->line_no, 'source_order_no' => $order->order_no, 'order_line_id' => (int) $line->id]);
            }
            throw new \RuntimeException('connection refused');
        }
        $this->real->start($line, $order);
    }

    public function onRefund(object $line, int $refundCents, string $reason): void
    {
        $this->real->onRefund($line, $refundCents, $reason);
    }
}
