<?php

namespace Tests\Support\CubeSim;

use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Domain\CubeBuild\Contracts\PlanChunk;
use App\Domain\CubeBuild\Contracts\ReplanResult;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Models\AiGenSession;
use Closure;

/** 照契约样例 product/cube-ai-design/sample-run.json 给步骤，一批一批给。不调模型、不看图纸。 */
final class SamplePlanner implements CubePlanner
{
    /** @var array<string, mixed> */
    public array $sample;

    /** @var (Closure(CubeRun, CubeBatch, string, ?array<string, mixed>, array<string, mixed>): ReplanResult)|null */
    public ?Closure $onReplan = null;

    /** true = 样例里写的系统编号原样给出去（测试写错系统的图纸） */
    public bool $keepSystem = false;

    /** 一次最多给几批 */
    public int $chunk = 2;

    public function __construct(?string $file = null)
    {
        $this->sample = json_decode((string) file_get_contents($file ?? __DIR__.'/sample-run.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    public function preview(AiGenSession $session, array $snapshot): array
    {
        return $this->sample['checklist'];
    }

    public function nextBatches(CubeRun $run, array $snapshot, array $existing): PlanChunk
    {
        $left = array_slice($this->sample['batches'], count($existing));
        $refs = array_column(array_map(fn ($b) => [$b['id'], $this->ref($b)], $this->sample['batches']), 1, 0);
        $out = array_map(fn ($b) => [
            'ref' => $this->ref($b), 'depends_on' => array_map(static fn ($id) => $refs[$id], $b['depends_on']),
            'target' => array_diff_key($b['target'], ['column_id' => 1]),
            'steps' => array_map(fn ($s) => ['params' => $this->params($s['params'], $run->system_app_id)] + array_intersect_key($s, array_flip(['action', 'params', 'say', 'why', 'risk', 'rule'])), $b['steps']),
        ] + array_intersect_key($b, array_flip(['kind', 'title', 'pace', 'fields'])), array_slice($left, 0, $this->chunk));

        return new PlanChunk($out, count($left) <= $this->chunk);
    }

    public function replan(CubeRun $run, CubeBatch $batch, string $reason, ?array $current, array $snapshot): ReplanResult
    {
        return $this->onReplan === null ? ReplanResult::keep() : ($this->onReplan)($run, $batch, $reason, $current, $snapshot);
    }

    private function ref(array $b): string
    {
        return $b['target']['kind'].':'.$b['target']['key'];
    }

    private function params(array $p, int $app): array
    {
        return isset($p['system_app_id']) && ! $this->keepSystem ? ['system_app_id' => $app] + $p : $p;
    }
}
