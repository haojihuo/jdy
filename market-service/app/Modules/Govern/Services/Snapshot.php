<?php

namespace App\Modules\Govern\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/** 处理单快照和前后对比（契约 61 §4.5）。cas 只在改资料、改状态时加，规格和组合内容另外算一个指纹 */
final class Snapshot
{
    public const PAID_JOIN = 'o.paid_at';

    public static function take(object $p): array
    {
        $pid = (int) $p->id;
        $price = Catalog::publicPrices([$pid])[$pid];
        $holds = ProductHolds::kinds($pid);

        return [
            'status' => (string) $p->status, 'title' => (string) $p->title, 'version_id' => $p->current_version_id !== null ? (int) $p->current_version_id : null,
            'version' => $p->current_version_id !== null ? DB::table('mkt_product_versions')->where('id', $p->current_version_id)->value('version') : null,
            'price_cents' => $price['price_cents'], 'pricing_modes' => $price['modes'], 'installs' => self::installs($pid), 'orders' => self::orders($pid),
            'cas' => (int) $p->cas, 'holds' => $holds, 'deleted' => $p->deleted_at !== null, 'content_sig' => self::contentSig($pid),
        ];
    }

    /** 在用企业数（安装中、已卸载的不算） */
    public static function installs(int $productId): int
    {
        return DB::table('lic_installations')->where('product_id', $productId)->whereIn('state', ['ACTIVE', 'PARTIAL'])->distinct()->count('company_id');
    }

    /** 已付订单数；组合按「买了这个组合」的订单算 */
    public static function orders(int $productId): int
    {
        return DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->whereNotNull(self::PAID_JOIN)
            ->where(fn ($w) => $w->where('l.product_id', $productId)->orWhere('l.bundle_product_id', $productId))->distinct()->count('l.order_id');
    }

    /**
     * 只列会影响判断的变化；安装数、订单数变了不算。
     *
     * @return list<array{field: string, label: string, from: mixed, to: mixed}>
     */
    public static function diff(array $old, array $now): array
    {
        if ($old === []) {
            return [];
        }
        $out = [];
        $add = static function (string $f, string $label, mixed $a, mixed $b) use (&$out): void {
            $out[] = ['field' => $f, 'label' => $label, 'from' => $a, 'to' => $b];
        };
        if ($old['status'] !== $now['status']) {
            $add('status', '状态', Actions::status($old['status']), Actions::status($now['status']));
        }
        if ($old['deleted'] !== $now['deleted']) {
            $add('deleted', '删除', $old['deleted'] ? '已删除' : '未删除', $now['deleted'] ? '已删除' : '未删除');
        }
        if ($old['title'] !== $now['title']) {
            $add('title', '名称', $old['title'], $now['title']);
        }
        if ($old['version_id'] !== $now['version_id']) {
            $add('version', '当前版本', $old['version'], $now['version']);
        }
        if ($old['price_cents'] !== $now['price_cents']) {
            $add('price_cents', '价格', $old['price_cents'], $now['price_cents']);
        } elseif ($old['content_sig'] !== $now['content_sig']) {
            $add('skus', '规格或组合内容', '发起时', '有改动');
        }
        if ($old['holds'] !== $now['holds']) {
            $t = static fn (array $k): string => $k === [] ? '无' : implode('、', array_map(static fn ($x) => ProductHolds::KIND_TEXT[$x] ?? $x, $k));
            $add('holds', '平台限制', $t($old['holds']), $t($now['holds']));
        }
        if ($old['cas'] !== $now['cas'] && $old['status'] === $now['status'] && $old['title'] === $now['title']) {
            $add('content', '商品资料', '发起时', '有改动');
        }

        return $out;
    }

    private static function contentSig(int $pid): string
    {
        $skus = DB::table('mkt_skus')->where('product_id', $pid)->whereNull('private_company_id')->orderBy('id')
            ->get(['id', 'name', 'pricing_mode', 'install_mode', 'list_price_cents', 'period_months', 'seats', 'status', 'edition'])->all();
        $items = DB::table('mkt_bundle_items')->where('bundle_product_id', $pid)->orderBy('child_product_id')->get(['child_product_id', 'child_sku_id', 'qty', 'pinned_version_id'])->all();

        return substr(sha1((string) Clock::json([$skus, $items])), 0, 16);
    }
}
