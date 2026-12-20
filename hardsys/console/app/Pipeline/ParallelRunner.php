<?php

namespace App\Pipeline;

use Illuminate\Foundation\Application;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Laravel\SerializableClosure\SerializableClosure;
use Throwable;

/**
 * 「每个单元一次模型调用」的并行执行器（与 ProtoGenerator::runParallel 同一套路）：
 * 子进程跑 artisan invoke-serialized-closure，按键返回，超时取 hardsys.pipeline.unit_timeout；
 * 并行驱动本身挂了（找不到 php、序列化失败）就退回串行。concurrency ≤ 1 或只有一个任务时直接串行。
 */
final class ParallelRunner
{
    /**
     * @param  array<string, \Closure(): array>  $tasks  key → 子进程里跑的闭包（只能捕获标量 / 数组）
     * @param  callable(string): array  $serial  串行兜底：key → 结果
     * @param  (callable(string, array): void)|null  $onDone
     * @return array<string, array{files: list<string>, error: ?string}>
     */
    public function run(array $tasks, callable $serial, ?callable $onDone = null): array
    {
        $concurrency = max(1, (int) config('hardsys.pipeline.concurrency', 1));
        $results = [];
        if ($concurrency <= 1 || count($tasks) <= 1) {
            foreach (array_keys($tasks) as $key) {
                $results[$key] = $serial($key);
                $onDone && $onDone($key, $results[$key]);
            }

            return $results;
        }
        foreach (array_chunk($tasks, $concurrency, true) as $batch) {
            try {
                $out = $this->pool($batch);
            } catch (Throwable) {
                $out = [];
                foreach (array_keys($batch) as $key) {
                    $out[$key] = $serial($key);
                }
            }
            foreach (array_keys($batch) as $key) {
                $results[$key] = $out[$key] ?? ['files' => [], 'error' => '并行任务没有返回'];
                $onDone && $onDone($key, $results[$key]);
            }
        }

        return $results;
    }

    /** @param array<string, \Closure> $tasks  @return array<string, array{files: list<string>, error: ?string}> */
    private function pool(array $tasks): array
    {
        $command = Application::formatCommandString('invoke-serialized-closure');
        $timeout = max(120, (int) config('hardsys.pipeline.unit_timeout', 900));
        $results = Process::pool(function (Pool $pool) use ($tasks, $command, $timeout): void {
            foreach ($tasks as $key => $task) {
                $pool->as((string) $key)->path(base_path())->timeout($timeout)->env([
                    'LARAVEL_INVOKABLE_CLOSURE' => serialize(new SerializableClosure($task)),
                ])->command($command);
            }
        })->start()->wait();

        $out = [];
        foreach ($results->collect() as $key => $result) {
            if ($result->failed()) {
                $out[$key] = ['files' => [], 'error' => '子进程退出码 '.$result->exitCode().'：'.mb_substr(trim($result->errorOutput()), 0, 300)];

                continue;
            }
            $decoded = json_decode($result->output(), true);
            if (! is_array($decoded) || ! ($decoded['successful'] ?? false)) {
                $out[$key] = ['files' => [], 'error' => '子进程异常：'.mb_substr((string) ($decoded['message'] ?? $result->output()), 0, 300)];

                continue;
            }
            $r = unserialize((string) $decoded['result']);
            $out[$key] = is_array($r) ? $r : ['files' => [], 'error' => '子进程返回不可用'];
        }

        return $out;
    }
}
