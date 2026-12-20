<?php

namespace App\Publish;

/**
 * 导入进度。
 *
 * 每个阶段一个计数器 + 一份 id 映射。前端轮询 ai-service 读到的就是这个结构，
 * 所以字段名要稳定：steps[].key 是前端画进度条的依据。
 *
 * 已跳过的对象（续传时）也算进 done —— 用户关心的是「还差多少」，
 * 不是「这一次实际调了多少接口」。
 */
class ImportProgress
{
    public const STEPS = [
        'app' => '创建应用',
        'columns' => '创建目录栏目',
        'definitions' => '导入表单字段',
        'prints' => '导入打印模板',
        'flows' => '导入审批流',
        'data_flows' => '搭建数据工厂报表',
        'pages' => '生成仪表盘与报表页',
    ];

    /** @var array<string, array{total: int, done: int, skipped: int, status: string}> */
    private array $steps = [];

    /** @var array<int, array<string, mixed>> */
    private array $errors = [];

    /** @param array<string, int> $totals */
    public function __construct(array $totals)
    {
        foreach (array_keys(self::STEPS) as $key) {
            $this->steps[$key] = [
                'total' => max(0, (int) ($totals[$key] ?? 0)),
                'done' => 0,
                'skipped' => 0,
                'status' => 'pending',
            ];
        }
    }

    public function begin(string $step): void
    {
        $this->steps[$step]['status'] = 'running';
    }

    public function advance(string $step, bool $skipped = false): void
    {
        $this->steps[$step]['done']++;

        if ($skipped) {
            $this->steps[$step]['skipped']++;
        }
    }

    public function finish(string $step): void
    {
        $current = $this->steps[$step];

        $this->steps[$step]['status'] = match (true) {
            $this->hasErrorsIn($step) => 'failed',
            $current['total'] === 0 => 'skipped',
            default => 'done',
        };
    }

    public function fail(ImportFailure $failure): void
    {
        $this->errors[] = $failure->toArray();
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function hasErrorsIn(string $step): bool
    {
        foreach ($this->errors as $error) {
            if (($error['step'] ?? null) === $step) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array<string, mixed>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $steps = [];
        $total = 0;
        $done = 0;
        $current = null;

        foreach ($this->steps as $key => $step) {
            $total += $step['total'];
            $done += min($step['done'], $step['total']);

            if ($current === null && $step['status'] === 'running') {
                $current = $key;
            }

            $steps[] = array_replace($step, [
                'key' => $key,
                'label' => self::STEPS[$key],
            ]);
        }

        return [
            'total' => $total,
            'done' => $done,
            'step' => $current,
            'steps' => $steps,
        ];
    }
}
