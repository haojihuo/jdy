<?php

namespace App\Billing;

use Throwable;

/**
 * G2：统一点数模式下 AI 小工具「运行前估算」按真实价目表算，和实际扣点同一套规则（只在 PointsGate::enabled() 时用）。
 *
 * 一次小工具运行实际会扣（见 PointsGate、OcrStep、PromptStep、HazardStep）：
 *  - 问答 ai_ask：开工冻结、结束结算。
 *      同步跑的（单步处理 / 证照识别）：真调成了模型才扣，按这次读写字数超长加点；一次模型都没调（只识别证照）全退；
 *      后台跑的（工作流、隐患识别）、列表批量：成了就按 1 次扣（不按字数加点），失败退。
 *  - 看图 ai_vision：走看图模型且带了图，按张扣（每个看图的步骤各算一次）。
 *  - 证照识别 ocr：每识别一次扣一次。
 *  - 隐患识别 hazard：每次运行扣一次。
 * 价目表问 billing（PointsClient::prices，缓存 60 秒）；问不到按开发服现价兜底。
 */
final class ToolPointsEstimate
{
    /** 问不到价目表时的兜底（= 2026-12-16 起的价目） */
    private const FALLBACK = [
        'ai_ask' => ['name' => '问 AI 一个问题（问数、对话、小工具）', 'points' => 1, 'min_points' => 0, 'extra_per_chars' => 10000, 'extra_points' => 1, 'extra_max' => 20, 'billable' => true],
        'ai_vision' => ['name' => 'AI 看一张图', 'points' => 1, 'min_points' => 0, 'extra_per_chars' => 0, 'extra_points' => 0, 'extra_max' => 0, 'billable' => true],
        'ocr' => ['name' => '识别一张证照 / 发票', 'points' => 5, 'min_points' => 0, 'extra_per_chars' => 0, 'extra_points' => 0, 'extra_max' => 0, 'billable' => true],
        'hazard' => ['name' => '识别一张隐患照片', 'points' => 5, 'min_points' => 0, 'extra_per_chars' => 0, 'extra_points' => 0, 'extra_max' => 0, 'billable' => true],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $prices = null;

    /** 点数模式开着、且真的接上了 billing（PointsGate 只有这时才冻结扣点；接不上时照旧用老口径估） */
    public static function enabled(): bool
    {
        return PointsGate::enabled() && app(PointsClient::class)->enabled();
    }

    /** @return array<string, mixed> */
    public function price(string $action): array
    {
        if ($this->prices === null) {
            try {
                $this->prices = app(PointsClient::class)->prices();
            } catch (Throwable) {
                $this->prices = [];
            }
        }
        $p = $this->prices[$action] ?? null;

        return is_array($p) ? $p : (self::FALLBACK[$action] ?? ['name' => $action, 'points' => 0, 'billable' => false]);
    }

    /** 和 billing PointPrices::cost 一样的算法 */
    public function cost(string $action, float $units, int $chars = 0): int
    {
        $p = $this->price($action);
        if (array_key_exists('billable', $p) && ! $p['billable']) {
            return 0;
        }
        $base = (int) ceil(max(0.0, $units) * (int) ($p['points'] ?? 0) - 1e-9);
        $base = max($base, (int) ($p['min_points'] ?? 0));
        $extra = 0;
        $per = (int) ($p['extra_per_chars'] ?? 0);
        if ($per > 0 && $chars > $per) {
            $extra = min((int) ceil(($chars - $per) / $per) * (int) ($p['extra_points'] ?? 0), (int) ($p['extra_max'] ?? 0));
        }

        return $base + $extra;
    }

    /** 老口径（按 token 估的算力点）折成「读写字数」：和 PointsGate::finish 结算时同一个换算 */
    public static function charsFromLegacy(float $legacyPoints): int
    {
        $tpp = max(1, (int) config('deepseek.quota.tokens_per_point', 1000));

        return (int) round(max(0.0, $legacyPoints) * $tpp * (float) config('points.chars_per_token', 1));
    }

    /**
     * 一次运行的扣点明细。
     *
     * @param  bool  $ask  这次会不会扣「问答」
     * @param  int  $askChars  问答按多少字结算（后台跑 / 批量为 0）
     * @param  int  $images  看图的张数（各看图步骤加总）
     * @param  int  $ocr  证照识别次数
     * @param  int  $hazard  隐患识别次数
     * @return array{points: int, breakdown: list<array{action: string, name: string, units: float, points: int}>}
     */
    public function compose(bool $ask, int $askChars, int $images, int $ocr, int $hazard): array
    {
        $lines = [];
        $add = function (string $action, float $units, int $chars = 0) use (&$lines): void {
            if ($units <= 0) {
                return;
            }
            $lines[] = ['action' => $action, 'name' => (string) ($this->price($action)['name'] ?? $action), 'units' => $units, 'points' => $this->cost($action, $units, $chars)];
        };
        if ($ask) {
            $add('ai_ask', 1, $askChars);
        }
        $add('ai_vision', $images);
        $add('ocr', $ocr);
        $add('hazard', $hazard);

        return ['points' => array_sum(array_column($lines, 'points')), 'breakdown' => $lines];
    }
}
