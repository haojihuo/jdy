<?php

namespace App\Market;

use App\Models\AiTool;

/**
 * 市场来源信息存在哪：ai_tools 表建表时就给市场预留了 source（market）与 listing（JSON）两列，
 * 所以不新建表，市场相关的东西都放 listing.market 里：
 *
 *   listing.market = {
 *     product_id, license_id,                 // 来自哪个商品、哪份授权
 *     imported_at, imported_version,          // 最近一次导入
 *     reads: [入参键], writes: [出参键],        // 运行时只喂 reads、只写 writes（M3 §8.4）
 *     suspended: {prev_state, at, off_by_company?} | null, // 被市场停用时记下原状态，启用时只按它还原
 *     module: {key, name, rev} | {none: true, rev},  // 归哪个功能管（拆开卖），见 ModuleWire
 *     import_keys: {<幂等键>: {hash, result}} // 导入幂等（只留最近 50 个）
 *   }
 *
 * listing 里别的键（将来上架用）原样保留。
 */
final class MarketToolMeta
{
    public const IMPORT_KEYS_KEEP = 50;

    public static function isMarket(AiTool $tool): bool
    {
        return $tool->source === AiTool::SOURCE_MARKET;
    }

    /** @return array<string, mixed> */
    public static function get(AiTool $tool): array
    {
        $listing = is_array($tool->listing) ? $tool->listing : [];

        return is_array($listing['market'] ?? null) ? $listing['market'] : [];
    }

    /** @param  array<string, mixed>  $market */
    public static function put(AiTool $tool, array $market): void
    {
        $listing = is_array($tool->listing) ? $tool->listing : [];
        $listing['market'] = $market;
        $tool->listing = $listing;
    }

    /**
     * 声明里的 reads / writes 规整成参数键列表。
     * 允许几种写法：'text' / {key:'text'} / {input:'text'} / {output:'x'}；
     * 只有 {"$field": ...} 而没有参数键的条目在这一层无从对应（字段绑定由 kit / 表单挂载侧处理），忽略。
     *
     * @return list<string>
     */
    public static function keys(mixed $decl): array
    {
        $out = [];
        foreach (is_array($decl) ? $decl : [] as $item) {
            $k = null;
            if (is_string($item)) {
                $k = $item;
            } elseif (is_array($item)) {
                foreach (['key', 'input', 'output', 'param'] as $f) {
                    if (is_string($item[$f] ?? null)) {
                        $k = $item[$f];
                        break;
                    }
                }
            }
            if ($k !== null && ($k = trim($k)) !== '' && ! in_array($k, $out, true)) {
                $out[] = $k;
            }
        }

        return $out;
    }
}
