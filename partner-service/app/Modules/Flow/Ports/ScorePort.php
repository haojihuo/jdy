<?php

namespace App\Modules\Flow\Ports;

/**
 * E 包评分的可选依赖。E 的 App\Modules\Score\Services\ScoreQuery 不存在或缺方法时一律返回 null（指标显示「暂不可用」）。
 */
interface ScorePort
{
    public function score(int $subjectId, ?string $roleTypeCode = null): ?float;

    /** @return list<string>|null */
    public function tags(int $subjectId): ?array;

    public function violationCount(int $subjectId, int $days): ?int;

    public function upheldComplaintCount(int $subjectId, int $days): ?int;

    public function servedCompanies(int $subjectId, ?int $days = null): ?int;

    public function deliveredProjects(int $subjectId, ?int $days = null): ?int;
}
