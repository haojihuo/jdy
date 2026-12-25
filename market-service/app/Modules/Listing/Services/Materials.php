<?php

namespace App\Modules\Listing\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 提审资料齐不齐（M2 §2.3）的唯一标准：提审校验、商品管理的「资料不全」筛选和标记都用它。
 * check 只看传进来的数据，不查库；一批商品用 missing() 一次查完规格和子商品。
 */
final class Materials
{
    public const NEED_SHOTS = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL'];

    /** @param array<string, mixed>|object $p mkt_products 一行；media、description 用原始值或解码后的都行 @return array<string, list<string>> 空 = 齐了 */
    public static function check(array|object $p, int $activeSkus, int $bundleItems): array
    {
        $p = (array) $p;
        $e = [];
        if (mb_strlen(trim((string) $p['title'])) < 2) {
            $e['title'][] = '标题必填';
        }
        if (trim(strip_tags((string) $p['description'])) === '') {
            $e['description'][] = '详细说明必填';
        }
        if (empty($p['back_category_id'])) {
            $e['back_category_id'][] = '请选择类目';
        }
        if (preg_match('/<script|javascript:|\son\w+\s*=|<iframe/i', (string) $p['description'])) {
            $e['description'][] = '说明里不能有脚本、事件属性或 iframe';
        }
        if (preg_match('/(第一|最好|最强|最佳|顶级|国家级|全网最)/u', (string) $p['title'].(string) $p['subtitle'])) {
            $e['title'][] = '标题不能用极限词（「第一」「最」等）';
        }
        $n = count(self::shots($p['media'] ?? null));
        if (in_array($p['product_type'], self::NEED_SHOTS, true) && ($n < 3 || $n > 10)) {
            $e['media'][] = '截图要 3~10 张';
        }
        if ($activeSkus < 1) {
            $e['skus'][] = '至少一个规格';
        }
        if ($p['product_type'] === 'BUNDLE' && $bundleItems < 2) {
            $e['bundle_items'][] = '组合至少两个子商品';
        }

        return $e;
    }

    /**
     * 截图。两种存法都认：一维列表 [地址 | {type,url}]；伙伴编辑页存的 {screenshots: [...]}（别的键不算截图）。
     *
     * @return list<mixed>
     */
    public static function shots(mixed $media): array
    {
        $m = is_array($media) ? $media : Clock::decode($media);
        if (array_key_exists('screenshots', $m)) {
            $m = is_array($m['screenshots']) ? $m['screenshots'] : [];
        }

        return array_values(array_filter($m, static fn ($x) => is_array($x) ? ($x['type'] ?? 'image') === 'image' : is_string($x) && $x !== ''));
    }

    /** @param iterable<object> $rows mkt_products 行 @return array<int, array<string, list<string>>> 只含不齐的 */
    public static function missing(iterable $rows): array
    {
        $by = [];
        foreach ($rows as $p) {
            $by[(int) $p->id] = $p;
        }
        $out = [];
        foreach (array_chunk($by, 500, true) as $chunk) {
            $ids = array_keys($chunk);
            // 与 Catalog::skus($id, null, true) 同一条件
            $skus = DB::table('mkt_skus')->whereIn('product_id', $ids)->where('status', 'ACTIVE')->whereNull('private_company_id')
                ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', Clock::ts()))->groupBy('product_id')->selectRaw('product_id, count(*) as c')->pluck('c', 'product_id');
            $items = DB::table('mkt_bundle_items')->whereIn('bundle_product_id', $ids)->groupBy('bundle_product_id')->selectRaw('bundle_product_id, count(*) as c')->pluck('c', 'bundle_product_id');
            foreach ($chunk as $id => $p) {
                $e = self::check($p, (int) ($skus[$id] ?? 0), (int) ($items[$id] ?? 0));
                $e === [] || $out[$id] = $e;
            }
        }

        return $out;
    }
}
