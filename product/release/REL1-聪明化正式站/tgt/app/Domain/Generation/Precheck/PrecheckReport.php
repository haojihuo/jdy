<?php

namespace App\Domain\Generation\Precheck;

/**
 * 导入前校验报告。
 *
 * 只要有一条 error 就不放行 —— 这一步的意义就是把「导进去才发现」的问题
 * 提前到导入按钮之前。warning 不阻塞，但要显眼地列出来让人自己判断。
 */
class PrecheckReport
{
    /** @var array<int, PrecheckIssue> */
    private array $issues = [];

    /** @var array<string, int> 各类产物的数量，报告头部展示 */
    private array $stats = [];

    public function add(PrecheckIssue $issue): self
    {
        $this->issues[] = $issue;

        return $this;
    }

    public function stat(string $key, int $value): self
    {
        $this->stats[$key] = $value;

        return $this;
    }

    public function passed(): bool
    {
        return $this->errors() === [];
    }

    /** @return array<int, PrecheckIssue> */
    public function errors(): array
    {
        return array_values(array_filter($this->issues, static fn (PrecheckIssue $i): bool => $i->isError()));
    }

    /** @return array<int, PrecheckIssue> */
    public function warnings(): array
    {
        return array_values(array_filter($this->issues, static fn (PrecheckIssue $i): bool => ! $i->isError()));
    }

    /** @return array<int, PrecheckIssue> */
    public function all(): array
    {
        return $this->issues;
    }

    public function has(string $code): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * 存进蓝图的形态。
     *
     * 错误排在警告前面，同级按五类规则的固定顺序 —— 目录问题排在字段问题前面，
     * 因为改目录常常会顺带解决掉下游的字段问题，反过来则是白改。
     */
    public function toArray(): array
    {
        $order = [
            PrecheckIssue::CATEGORY_OUTLINE => 0,
            PrecheckIssue::CATEGORY_FIELD => 1,
            PrecheckIssue::CATEGORY_RELATION => 2,
            PrecheckIssue::CATEGORY_APPROVAL => 3,
            PrecheckIssue::CATEGORY_PRINT => 4,
            PrecheckIssue::CATEGORY_DATA_FLOW => 5,
        ];

        $sorted = $this->issues;

        usort($sorted, static function (PrecheckIssue $a, PrecheckIssue $b) use ($order): int {
            return [$a->isError() ? 0 : 1, $order[$a->category] ?? 9]
                <=> [$b->isError() ? 0 : 1, $order[$b->category] ?? 9];
        });

        return [
            'passed' => $this->passed(),
            'checked_at' => now()->toIso8601String(),
            'issues' => array_map(static fn (PrecheckIssue $i): array => $i->toArray(), $sorted),
            'summary' => [
                'errors' => count($this->errors()),
                'warnings' => count($this->warnings()),
                'by_category' => $this->byCategory(),
            ],
            'stats' => $this->stats,
        ];
    }

    /** @return array<string, array{errors: int, warnings: int}> */
    private function byCategory(): array
    {
        $by = [];

        foreach ([
            PrecheckIssue::CATEGORY_OUTLINE,
            PrecheckIssue::CATEGORY_FIELD,
            PrecheckIssue::CATEGORY_RELATION,
            PrecheckIssue::CATEGORY_APPROVAL,
            PrecheckIssue::CATEGORY_PRINT,
            PrecheckIssue::CATEGORY_DATA_FLOW,
        ] as $category) {
            $by[$category] = ['errors' => 0, 'warnings' => 0];
        }

        foreach ($this->issues as $issue) {
            $bucket = $issue->isError() ? 'errors' : 'warnings';
            $by[$issue->category][$bucket] = ($by[$issue->category][$bucket] ?? 0) + 1;
        }

        return $by;
    }
}
