<?php

namespace App\Billing\Points;

use App\Billing\AlertService;
use App\Billing\CompanyRegistry;
use App\Billing\EntitlementService;
use App\Billing\OrderService;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动续点（product/44 §2.5-6，默认关）：管理员打开后，点数不够开工时从企业余额自动买一个点数包（默认 500 点），再开工。
 * 走正常的下单 + 余额支付（OrderService），所以订单、流水、发票、佣金都和手动买一样。
 * 防失控：同一家企业两次至少隔 points.auto_topup.min_interval_seconds 秒，每天最多 max_per_day 次；
 * 失败（余额不够等）后退避 failure_backoff_seconds 秒、每天最多失败 max_failures_per_day 次；余额不够不下单；没付成的同款订单接着付。
 * 一次按缺口买够（最多 max_qty 个包）。
 */
class PointsTopup
{
    public function __construct(
        private readonly CompanyRegistry $companies,
    ) {}

    public static function settings(int $companyId): object
    {
        $row = DB::table('point_settings')->where('company_id', $companyId)->first();

        return $row ?? (object) ['company_id' => $companyId, 'auto_topup' => false, 'topup_pack_code' => null, 'last_topup_at' => null];
    }

    public static function packCode(object $settings): string
    {
        return (string) ($settings->topup_pack_code ?: config('points.auto_topup.pack', 'PACK_PTS_500'));
    }

    /** 这家企业现在能不能自动续一个包补上 $need 点的缺口（只判断，不买）：开关开着、包在售、余额够 */
    public function possible(int $companyId, int $need): bool
    {
        if (! PointsMode::on() || $this->companies->isPlatform($companyId)) {
            return false;
        }
        $s = self::settings($companyId);
        if (! $s->auto_topup) {
            return false;
        }
        $pack = DB::table('packs')->where('code', self::packCode($s))->where('status', 1)->where('meter_key', PointsMode::METER)->first();
        if ($pack === null) {
            return false;
        }

        if ($this->blocked($companyId, $s)) {
            return false;
        }

        return app(EntitlementService::class)->spendableCents($companyId) >= (int) $pack->price_cents * $this->qtyFor($companyId, $need, (int) $pack->amount);
    }

    /** 间隔 / 每天次数 / 失败退避：现在不该再自动买 */
    private function blocked(int $companyId, object $s): bool
    {
        $gap = (int) config('points.auto_topup.min_interval_seconds', 60);
        if ($s->last_topup_at !== null && now()->diffInSeconds($s->last_topup_at, true) < $gap) {
            return true;
        }
        if (Cache::has(self::backoffKey($companyId))) {
            return true;
        }
        if ((int) Cache::get(self::failKey($companyId), 0) >= (int) config('points.auto_topup.max_failures_per_day', 3)) {
            return true;
        }
        $today = DB::table('point_events')->where('company_id', $companyId)->where('kind', 'TOPUP')->where('created_at', '>=', now()->startOfDay())->count();

        return $today >= (int) config('points.auto_topup.max_per_day', 10);
    }

    private static function backoffKey(int $companyId): string
    {
        return 'points-topup-backoff:'.$companyId;
    }

    private static function failKey(int $companyId): string
    {
        return 'points-topup-fails:'.$companyId.':'.now()->format('Ymd');
    }

    /** 买几个包才够补上缺口（复测 L7）：缺口 ÷ 每包点数向上取整，最多 auto_topup.max_qty 个 */
    private function qtyFor(int $companyId, int $need, int $perPack): int
    {
        $available = PointEvents::available($companyId);
        $gap = $available === -1 ? 0 : max(0, $need - max(0, $available));

        return max(1, min((int) config('points.auto_topup.max_qty', 5), $perPack > 0 ? (int) ceil($gap / $perPack) : 1));
    }

    /** 失败：记次数 + 退避一段时间，同一家企业不再每个请求都去下单（复测 M5） */
    private function failed(int $companyId): void
    {
        Cache::put(self::backoffKey($companyId), 1, (int) config('points.auto_topup.failure_backoff_seconds', 600));
        $k = self::failKey($companyId);
        Cache::add($k, 0, 86400);
        Cache::increment($k);
    }

    /** 自动买一个包。买成了返回 true（调用方再试一次冻结）；没开 / 太频繁 / 余额不够返回 false */
    public function attempt(int $companyId, int $need): bool
    {
        if (! PointsMode::on()) {
            return false;
        }
        $s = self::settings($companyId);
        if (! $s->auto_topup || $this->companies->isPlatform($companyId)) {
            return false;
        }
        $lock = Cache::lock('points-topup:'.$companyId, 30);
        if (! $lock->get()) {
            return false;
        }
        try {
            $s = self::settings($companyId);
            if ($this->blocked($companyId, $s)) {
                return false;
            }
            $code = self::packCode($s);
            $pack = DB::table('packs')->where('code', $code)->first();
            $name = (string) ($pack->name ?? '点数包');
            $qty = $this->qtyFor($companyId, $need, (int) ($pack->amount ?? 0));
            $orders = app(OrderService::class);
            try {
                if ($pack === null || (int) $pack->status !== 1 || $pack->meter_key !== PointsMode::METER) {
                    throw new BillingException('UNKNOWN_PACK', '设置的点数包已经下架，请在费用中心重新选择', 422);
                }
                // 余额明显不够就不下单（不留一堆「待支付」订单）
                if (app(EntitlementService::class)->spendableCents($companyId) < (int) $pack->price_cents * $qty) {
                    throw new BillingException('INSUFFICIENT_BALANCE', '企业余额不够', 402);
                }
                // 上次自动续点没付成的同款订单（24 小时内、系统建的）接着付，不再新建
                $pending = DB::table('orders')->where('company_id', $companyId)->where('type', 'PACK')->where('pack_code', $code)->where('qty', $qty)
                    ->where('status', 'PENDING')->where('created_by', 0)->where('created_at', '>=', now()->subDay())->orderByDesc('id')->value('order_no');
                if ($pending === null) {
                    $q = $orders->quote($companyId, ['type' => 'PACK', 'sku_code' => $code, 'qty' => $qty], 0);
                    $pending = (string) $orders->createOrder($companyId, (string) $q['quote_id'], 0)['order_no'];
                }
                $paid = $orders->pay($companyId, (string) $pending, true, 0);
            } catch (BillingException $e) {
                $this->failed($companyId);
                app(AlertService::class)->raise($companyId, 'WARN', 'POINTS_TOPUP_FAILED', '自动续点没成功',
                    '点数不够了，想自动买「'.$name.'」但没买成：'.$e->getMessage().'。请充值或手动购买点数包。', ['code' => $e->errorCode],
                    'points-topup-failed:'.$companyId.':'.now()->format('YmdH'));

                return false;
            }
            DB::table('point_settings')->updateOrInsert(['company_id' => $companyId], ['last_topup_at' => now(), 'updated_at' => now()]);
            $amount = (int) DB::table('pack_instances')->where('order_no', $paid['order_no'])->sum('total');
            PointEvents::record([
                'company_id' => $companyId, 'kind' => 'TOPUP', 'points' => $amount, 'order_no' => $paid['order_no'],
                'description' => '点数不够，自动续点：买了 '.$amount.' 点（'.number_format(((int) $paid['payable_cents']) / 100, 2).' 元，从余额扣）',
                'idempotency_key' => 'topup:'.$paid['order_no'], 'service' => 'billing',
            ]);

            return true;
        } catch (Throwable $e) {
            Log::error('billing.points.topup_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return false;
        } finally {
            $lock->release();
        }
    }
}
