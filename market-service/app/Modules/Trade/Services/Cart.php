<?php

namespace App\Modules\Trade\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 采购清单（M1 §3.2，开关 cart；每人一张，最多 cart_max_lines 条）；结算时把选中项交给 Checkout::quote（cart_id 带上，支付后清掉已买项）。
 * 逐件判断能不能买、现在多少钱；结算时买不了的跳过并说明原因，不影响其他件。
 */
final class Cart
{
    public function __construct(private readonly Checkout $checkout) {}

    public function cartId(int $companyId, int $userId): int
    {
        DB::table('mkt_carts')->insertOrIgnore(['company_id' => $companyId, 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('mkt_carts')->where('company_id', $companyId)->where('user_id', $userId)->value('id');
    }

    public function items(int $companyId, int $userId): array
    {
        $id = $this->cartId($companyId, $userId);

        return ['cart_id' => $id, 'items' => DB::table('mkt_cart_items as i')->join('mkt_products as p', 'p.id', '=', 'i.product_id')->where('i.cart_id', $id)
            ->leftJoin('mkt_skus as s', 's.id', '=', 'i.sku_id')->orderBy('i.id')
            ->get(['i.id', 'i.product_id', 'i.sku_id', 'i.qty', 'i.bundle_options', 'i.selected', 'p.title', 'p.code', 's.name as sku_name', 's.min_qty', 's.max_qty'])
            ->map(function ($r) use ($companyId, $userId) {
                $options = Clock::decode($r->bundle_options);
                $x = $this->checkout->inspect($companyId, $userId, ['sku_id' => (int) $r->sku_id, 'qty' => (int) $r->qty, 'bundle_options' => $options ?: null]);

                return ['id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'product_code' => $r->code, 'title' => $r->title, 'sku_id' => (int) $r->sku_id, 'sku_name' => $r->sku_name,
                    'qty' => (int) $r->qty, 'min_qty' => max(1, (int) $r->min_qty), 'max_qty' => max(1, (int) $r->min_qty, (int) $r->max_qty), 'bundle_options' => $options, 'selected' => (bool) $r->selected,
                    'buyable' => $x['ok'], 'reason' => $x['reason'], 'reason_code' => $x['code'], 'product_ids' => $x['product_ids'], 'pay_cents' => $x['pay_cents'], 'list_cents' => $x['list_cents']];
            })->all()];
    }

    public function add(int $companyId, int $userId, int $skuId, int $qty, ?array $bundleOptions): array
    {
        // 停用 / 别人的专属规格、没在售、没开放、要先询价的，都不让加（同下单校验）；已拥有、数量不对这类加进来后在清单里提示
        $sku = $this->checkout->assertListed($companyId, $skuId);
        $id = $this->cartId($companyId, $userId);
        $exists = DB::table('mkt_cart_items')->where('cart_id', $id)->where('sku_id', $skuId)->exists();
        if (! $exists && DB::table('mkt_cart_items')->where('cart_id', $id)->count() >= (int) config('market.trade.cart_max_lines', 20)) {
            throw MarketException::validation(['sku_id' => ['采购清单最多 '.config('market.trade.cart_max_lines', 20).' 项']]);
        }
        DB::table('mkt_cart_items')->updateOrInsert(['cart_id' => $id, 'sku_id' => $skuId],
            ['product_id' => (int) $sku['product_id'], 'qty' => max(1, $qty), 'bundle_options' => Clock::json($bundleOptions), 'selected' => true, 'updated_at' => now(), 'created_at' => now()]);

        return $this->items($companyId, $userId);
    }

    public function update(int $companyId, int $userId, int $itemId, array $in): array
    {
        $id = $this->cartId($companyId, $userId);
        $upd = array_filter(['qty' => isset($in['qty']) ? max(1, (int) $in['qty']) : null, 'selected' => isset($in['selected']) ? (bool) $in['selected'] : null], fn ($v) => $v !== null);
        if (DB::table('mkt_cart_items')->where('cart_id', $id)->where('id', $itemId)->update($upd + ['updated_at' => now()]) !== 1) {
            throw MarketException::notFound('清单项不存在');
        }

        return $this->items($companyId, $userId);
    }

    public function remove(int $companyId, int $userId, int $itemId): array
    {
        DB::table('mkt_cart_items')->where('cart_id', $this->cartId($companyId, $userId))->where('id', $itemId)->delete();

        return $this->items($companyId, $userId);
    }

    /** 选中项 → Checkout 输入 */
    public function checkoutInput(int $companyId, int $userId): array
    {
        $c = $this->items($companyId, $userId);
        $items = [];
        $skipped = [];
        $seen = [];
        foreach ($c['items'] as $i) {
            if (! $i['selected']) {
                continue;
            }
            $reason = $i['buyable'] ? (array_intersect($i['product_ids'], $seen) !== [] ? '同一商品在一单里只能买一个（含组合里带的），这件先留在清单里' : null) : (string) $i['reason'];
            if ($reason !== null) {
                $skipped[] = ['id' => $i['id'], 'title' => $i['title'], 'reason' => $reason];

                continue;
            }
            $seen = array_merge($seen, $i['product_ids']);
            $items[] = ['sku_id' => $i['sku_id'], 'qty' => $i['qty'], 'bundle_options' => $i['bundle_options'] ?: null];
        }
        if ($items === []) {
            throw MarketException::validation(['items' => [$skipped === [] ? '采购清单里没有选中的商品' : '选中的商品现在都买不了：'.$skipped[0]['title'].'（'.$skipped[0]['reason'].'）']]);
        }

        return ['items' => $items, 'cart_id' => $c['cart_id'], 'skipped' => $skipped];
    }
}
