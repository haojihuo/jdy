<?php

namespace App\Modules\Discovery\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 发现配置（mks_settings）：排序权重（M3 §7 公式，平台可调）与几个阈值。
 * 权重之和不强制为 1（运营可能想整体放大某项），但每项限制在 0~1，惩罚系数 0~2，防止误配把排序打穿。
 */
final class DiscoverySettings
{
    public const WEIGHTS = ['text' => 0.30, 'heat' => 0.20, 'quality' => 0.15, 'rating' => 0.10, 'partner' => 0.10, 'match' => 0.10, 'fresh' => 0.05, 'penalty' => 1.0];

    /** 评价至少几条才显示星级（M1 §5.7 对齐 P4） */
    public const MIN_RATINGS_SHOWN = 3;

    /** 同类安装 < 5 家时隐藏「已有 N 家在用」（M1 §6.4 冷启动） */
    public const MIN_INSTALLS_SHOWN = 5;

    /** 新品加权天数 */
    public const NEW_DAYS = 14;

    /** 付费推广：加权上限与每页个数（契约 PromotedListings 注释） */
    public const PROMOTED_MAX_BOOST = 0.15;

    public const PROMOTED_PER_PAGE = 3;

    /** @var array<string, float>|null */
    private static ?array $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** @return array<string, float> */
    public function weights(): array
    {
        if (self::$cache === null) {
            $raw = Clock::decode(DB::table('mks_settings')->where('key', 'rank_weights')->value('value'));
            $w = self::WEIGHTS;
            foreach ($raw as $k => $v) {
                if (array_key_exists($k, $w) && is_numeric($v)) {
                    $w[$k] = (float) $v;
                }
            }
            self::$cache = $w;
        }

        return self::$cache;
    }

    /** @return array<string, float> */
    public function saveWeights(array $in, int $operatorId): array
    {
        $w = $this->weights();
        $errors = [];
        foreach ($in as $k => $v) {
            if (! array_key_exists($k, self::WEIGHTS)) {
                $errors[$k] = ['未知的权重项'];

                continue;
            }
            $max = $k === 'penalty' ? 2.0 : 1.0;
            if (! is_numeric($v) || (float) $v < 0 || (float) $v > $max) {
                $errors[$k] = ['取值 0~'.$max];

                continue;
            }
            $w[$k] = round((float) $v, 4);
        }
        if ($errors !== []) {
            throw MarketException::validation($errors);
        }
        DB::table('mks_settings')->updateOrInsert(['key' => 'rank_weights'], ['value' => Clock::json($w), 'updated_by' => $operatorId, 'updated_at' => now(), 'created_at' => now()]);
        self::flush();

        return $w;
    }
}
