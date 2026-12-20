<?php

namespace App\Modules\Coop\Ports;

/**
 * 分数来自 E 的 App\Modules\Score\Services\ScoreQuery::scoreOf()。
 * E 还没交付（类不存在）或主体还没有分数时，按「新入驻保护」处理：总分取平台基准 70，不看门槛（Z13）。
 */
final class DefaultScorePort implements ScorePort
{
    private const CLS = 'App\\Modules\\Score\\Services\\ScoreQuery';

    private array $memo = [];

    public function scoreOf(int $subjectId): array
    {
        if (isset($this->memo[$subjectId])) {
            return $this->memo[$subjectId];
        }
        $raw = null;
        if (class_exists(self::CLS)) {
            try {
                $raw = app(self::CLS)->scoreOf($subjectId);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->memo[$subjectId] = self::normalize($raw);
    }

    public static function normalize(?array $raw): array
    {
        if ($raw === null) {
            return ['total' => 70.0, 'tier' => null, 'tags' => [], 'stars' => null, 'review_count' => 0, 'in_protection' => true];
        }

        return [
            'total' => (float) ($raw['total'] ?? 70),
            'tier' => isset($raw['tier']) ? (string) $raw['tier'] : null,
            'tags' => array_values(array_map('strval', (array) ($raw['tags'] ?? []))),
            // Z13：星级只在 ≥3 条评价时对企业展示
            'stars' => ((int) ($raw['review_count'] ?? 0)) >= 3 && isset($raw['stars']) ? (float) $raw['stars'] : null,
            'review_count' => (int) ($raw['review_count'] ?? 0),
            'in_protection' => (bool) ($raw['in_protection'] ?? false),
        ];
    }
}
