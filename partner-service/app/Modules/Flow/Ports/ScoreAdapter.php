<?php

namespace App\Modules\Flow\Ports;

/**
 * ScorePort 默认实现：E 包 ScoreQuery 可选。类或方法不存在、调用抛错时返回 null。
 * 需要 E 提供的方法见交接单 product/partner-handoff/B.md「需要别的包配合」。
 */
class ScoreAdapter implements ScorePort
{
    private const CLS = 'App\\Modules\\Score\\Services\\ScoreQuery';

    private function call(string $method, array $args): mixed
    {
        if (! class_exists(self::CLS)) {
            return null;
        }
        $svc = app(self::CLS);
        if (! method_exists($svc, $method)) {
            return null;
        }
        try {
            return $svc->{$method}(...$args);
        } catch (\Throwable) {
            return null;
        }
    }

    public function score(int $subjectId, ?string $roleTypeCode = null): ?float
    {
        $v = $this->call('score', [$subjectId, $roleTypeCode]);

        return is_numeric($v) ? (float) $v : null;
    }

    public function tags(int $subjectId): ?array
    {
        $v = $this->call('tags', [$subjectId]);

        return is_array($v) ? array_values(array_map('strval', $v)) : null;
    }

    public function violationCount(int $subjectId, int $days): ?int
    {
        $v = $this->call('violationCount', [$subjectId, $days]);

        return is_numeric($v) ? (int) $v : null;
    }

    public function upheldComplaintCount(int $subjectId, int $days): ?int
    {
        $v = $this->call('upheldComplaintCount', [$subjectId, $days]);

        return is_numeric($v) ? (int) $v : null;
    }

    public function servedCompanies(int $subjectId, ?int $days = null): ?int
    {
        $v = $this->call('servedCompanies', [$subjectId, $days]);

        return is_numeric($v) ? (int) $v : null;
    }

    public function deliveredProjects(int $subjectId, ?int $days = null): ?int
    {
        $v = $this->call('deliveredProjects', [$subjectId, $days]);

        return is_numeric($v) ? (int) $v : null;
    }
}
