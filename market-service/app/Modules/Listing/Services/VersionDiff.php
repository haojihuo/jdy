<?php

namespace App\Modules\Listing\Services;

use App\Modules\Listing\Support\Fingerprint;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 小 / 大版本判定（M2 §2.4）：
 *   MATERIAL 包没变（内容哈希相同）——只改资料：机审 ⑦ + 人审，免试装
 *   MINOR    结构差异 < 15%，且没有新增外联域名、权限声明、AI 小工具、依赖，定价模式没变：机审 + 试装，人审只看差异（4 工作小时）
 *   MAJOR    其他；以及「连续小版本累计差异 ≥ 30%」时强制全审（防切香肠绕审）；首个版本一律 MAJOR
 * 结构差异 diff_score = 1 − Jaccard(上一个过审版本的结构特征, 本版本的结构特征)（特征同 G8 指纹的 shingle）。
 */
final class VersionDiff
{
    public const MINOR_MAX = 0.15;

    public const STREAK_MAX = 0.30;

    /** @return array{level: string, diff_score: ?float, reasons: list<string>} */
    public function judge(int $productId, array $version): array
    {
        $prev = DB::table('mkt_product_versions')->where('product_id', $productId)->where('id', '<>', $version['id'])
            ->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('version_no')->first();
        if ($prev === null) {
            return ['level' => 'MAJOR', 'diff_score' => null, 'reasons' => ['首个版本']];
        }
        // 「包没变」看内容哈希：签名会换 sha（MI §3③），过审版本上存的是签名包 sha，新打的是未签名 sha，直接比 sha 永远不等
        $hash = static fn (int $vid) => DB::table('mkl_builds')->where('version_id', $vid)->whereNotNull('content_hash')->orderByDesc('id')->value('content_hash');
        $newHash = $hash((int) $version['id']);
        $samePackage = ($newHash !== null && $newHash === $hash((int) $prev->id))
            || (! empty($version['package_sha256']) && $version['package_sha256'] === $prev->package_sha256);
        if ($samePackage) {
            return ['level' => 'MATERIAL', 'diff_score' => 0.0, 'reasons' => ['包未变化，只改资料']];
        }
        $a = Fingerprint::shingles(Clock::decode($prev->inventory_json));
        $b = Fingerprint::shingles((array) ($version['inventory'] ?? Clock::decode($version['inventory_json'] ?? null)));
        $diff = round(1 - Fingerprint::jaccard($a, $b), 4);
        $reasons = [];
        $pm = Clock::decode($prev->manifest_json);
        $nm = (array) ($version['manifest'] ?? Clock::decode($version['manifest_json'] ?? null));
        foreach (['external_domains' => '新增外联域名', 'permissions' => '新增权限声明', 'ai_tools' => '新增 AI 小工具', 'depends' => '新增依赖'] as $k => $why) {
            if (array_diff(self::flat($nm[$k] ?? []), self::flat($pm[$k] ?? [])) !== []) {
                $reasons[] = $why;
            }
        }
        $pi = Clock::decode($prev->inventory_json);
        $ni = (array) ($version['inventory'] ?? Clock::decode($version['inventory_json'] ?? null));
        if (count((array) ($ni['ai_tools'] ?? [])) > count((array) ($pi['ai_tools'] ?? []))) {
            $reasons[] = '新增 AI 小工具';
        }
        if ($diff >= self::MINOR_MAX) {
            $reasons[] = '结构差异 '.round($diff * 100, 1).'% ≥ 15%';
        }
        if ($reasons === []) {
            // 连续小版本累计：上一个 MAJOR 之后过审的 MINOR 差异合计
            $streak = (float) DB::table('mkl_reviews')->where('product_id', $productId)->where('status', 'RELEASED')->where('level', 'MINOR')
                ->where('id', '>', (int) DB::table('mkl_reviews')->where('product_id', $productId)->where('status', 'RELEASED')->where('level', 'MAJOR')->max('id'))
                ->sum('diff_score');
            if ($streak + $diff >= self::STREAK_MAX) {
                $reasons[] = '连续小版本累计差异 '.round(($streak + $diff) * 100, 1).'% ≥ 30%，强制全审';
            }
        }

        return ['level' => $reasons === [] ? 'MINOR' : 'MAJOR', 'diff_score' => $diff, 'reasons' => array_values(array_unique($reasons))];
    }

    private static function flat(mixed $v): array
    {
        $out = [];
        foreach ((array) $v as $k => $x) {
            $out[] = is_array($x) ? (string) json_encode($x) : (is_int($k) ? (string) $x : $k.'='.json_encode($x));
        }

        return $out;
    }
}
