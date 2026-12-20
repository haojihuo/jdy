<?php

namespace App\Billing\Market;

use App\Billing\Catalog;
use App\Billing\Support\BillingException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 套餐赠送市场应用（K8，product/15 MH8；M1 §2.10）。
 *
 *   - 平台在套餐版本上配 market_gift_items（[{product_code|product_id, sku_id?, qty}]，一期只赠自营，伙伴商品由 market 的开关把关）；
 *   - 企业付款开通 / 续费 / 升级到这个版本（OrderService 履约）时，把赠品清单快照进订单 breakdown.market_gifts，
 *     并投 market POST /internal/market/edition-gifts（外发箱，失败重试；market 按 source_ref = 订单号幂等发 GIFT 授权）；
 *   - 套餐订单退款（FinanceService::requestRefund 带订单号）：订单上有赠品快照就问 market
 *     GET /internal/market/edition-gifts/deductions?company_id&order_no → 已安装赠品的目录价合计，从可退额里扣。
 *     问不到 fail-closed（503 UPSTREAM_UNAVAILABLE），免得多退钱。
 * 版本没配赠品时什么都不做，原有套餐流程不受影响。
 */
class EditionGiftService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly MarketOutbox $outbox,
    ) {}

    /**
     * 校验并规整平台填的赠品清单（admin 编辑版本时用）。
     *
     * @return list<array<string, mixed>>
     */
    public static function normalizeItems(mixed $items): array
    {
        if ($items === null || $items === '') {
            return [];
        }
        if (! is_array($items) || count($items) > 20) {
            throw BillingException::invalid('INVALID_GIFT_ITEMS', '赠品清单最多 20 项');
        }
        $out = [];
        foreach (array_values($items) as $i => $it) {
            if (! is_array($it)) {
                throw BillingException::invalid('INVALID_GIFT_ITEMS', '第 '.($i + 1).' 项格式不对');
            }
            $code = trim((string) ($it['product_code'] ?? ''));
            $pid = (int) ($it['product_id'] ?? 0);
            if ($code === '' && $pid <= 0) {
                throw BillingException::invalid('INVALID_GIFT_ITEMS', '第 '.($i + 1).' 项要给 product_code 或 product_id');
            }
            $qty = (int) ($it['qty'] ?? 1);
            if ($qty < 1 || $qty > 100) {
                throw BillingException::invalid('INVALID_GIFT_ITEMS', '第 '.($i + 1).' 项数量要在 1–100');
            }
            $out[] = array_filter([
                'product_code' => $code !== '' ? mb_substr($code, 0, 64) : null,
                'product_id' => $pid > 0 ? $pid : null,
                'sku_id' => isset($it['sku_id']) && (int) $it['sku_id'] > 0 ? (int) $it['sku_id'] : null,
                'qty' => $qty,
            ], static fn ($v) => $v !== null);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function itemsOf(string $editionCode): array
    {
        $e = $this->catalog->edition($editionCode);
        if ($e === null || empty($e->market_gift_items)) {
            return [];
        }
        $items = json_decode((string) $e->market_gift_items, true);

        return is_array($items) ? $items : [];
    }

    /**
     * 套餐订单付款履约后（调用方在事务里）：版本配了赠品就快照进订单并排一条投递。
     *
     * @param  object  $order  已付的 NEW / RENEW / UPGRADE 订单
     */
    public function onEditionPaid(object $order, ?string $expiresAt): void
    {
        if (! in_array($order->type, ['NEW', 'RENEW', 'UPGRADE'], true) || empty($order->edition_code)) {
            return;
        }
        $items = $this->itemsOf((string) $order->edition_code);
        if ($items === []) {
            return;
        }
        $b = json_decode((string) $order->breakdown, true) ?: [];
        $b['market_gifts'] = $items;
        DB::table('orders')->where('order_no', $order->order_no)->update(['breakdown' => json_encode($b, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        $this->outbox->enqueue(MarketOutbox::EDITION_GIFT, $order->order_no, [
            'event_key' => 'edition-gift:'.$order->order_no,
            'company_id' => (int) $order->company_id,
            'edition_code' => (string) $order->edition_code,
            'order_no' => $order->order_no,
            'order_type' => $order->type,
            // market 发 GIFT 授权的幂等键（契约 §4.2 Licenses::grant 的 source_ref）
            'source_ref' => 'edition:'.$order->order_no,
            'items' => $items,
            // 赠送订阅类与套餐同到期；赠送买断类是永久副本（M1 §2.10），由 market 按商品类型决定
            'expires_at' => $expiresAt !== null ? Carbon::parse($expiresAt)->toIso8601String() : null,
            'occurred_at' => now()->toIso8601String(),
        ]);
    }

    /** 套餐订单退款时要扣掉的已安装赠品目录价（分）。订单没有赠品快照返回 0，不调 market。 */
    public function refundDeduction(object $order): int
    {
        $b = json_decode((string) ($order->breakdown ?? ''), true) ?: [];
        if (empty($b['market_gifts'])) {
            return 0;
        }
        $base = MarketOutbox::marketBase();
        $token = (string) config('billing.market.callback_token'); // MD 安全复核：edition-gifts 口只认 billing 专用口令
        $fail = new BillingException('UPSTREAM_UNAVAILABLE', '应用市场暂时不可用，无法计算赠品扣减，请稍后再试', 503, ['service' => 'market-service']);
        if ($base === '' || $token === '') {
            throw $fail;
        }
        try {
            $resp = Http::timeout((int) config('billing.market.timeout', 5))
                ->withHeaders(['X-Market-Internal-Token' => $token, 'X-Service-Name' => 'billing-service'])
                ->acceptJson()
                ->get($base.'/api/v1/internal/market/edition-gifts/deductions', ['company_id' => (int) $order->company_id, 'order_no' => $order->order_no]);
        } catch (Throwable) {
            throw $fail;
        }
        if (! $resp->successful()) {
            throw $fail;
        }
        $data = $resp->json('data') ?? $resp->json();
        $cents = $data['deduct_cents'] ?? $data['deduction_cents'] ?? $data['total_cents'] ?? null;
        if (! is_numeric($cents)) {
            throw $fail;
        }

        return max(0, (int) $cents);
    }
}
