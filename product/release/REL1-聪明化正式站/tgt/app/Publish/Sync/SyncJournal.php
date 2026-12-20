<?php

namespace App\Publish\Sync;

use App\Models\AiGenImportRun;
use App\Models\AiGenSyncStep;
use App\Publish\ImportFailure;
use Illuminate\Support\Collection;
use Throwable;

/**
 * 同步日志（契约 43 · 7.3）：每一步写平台之前先记一行 started，做完补上「怎么撤回」和地址簿变化再标 done。
 *
 * 退回、重试都只看这里：哪些步骤做过（done，或写到一半有平台 id 的 failed），倒着做反操作；
 * 重试时按日志跳过做过的，同一步不会做两次。
 *
 * 地址簿变化（map_set / map_unset）跟着每一行存：同步前的地址簿 + 依次套上已做步骤的变化 = 此刻平台的真实样子，
 * 任务中途崩了也能从日志里算回来。
 *
 * 这一趟的步骤清单、同步前的地址簿存在 ai_gen_import_runs.progress_json 的 sync_plan / id_map_before 里
 * （前端读 progress.steps / progress.step，不读这两个键）。
 */
class SyncJournal
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $sessionId,
        public readonly int $runId,
    ) {}

    public function run(): ?AiGenImportRun
    {
        return AiGenImportRun::query()
            ->where('company_id', $this->companyId)
            ->where('session_id', $this->sessionId)
            ->whereKey($this->runId)
            ->first();
    }

    /** @return Collection<int, AiGenSyncStep> */
    public function rows(): Collection
    {
        return AiGenSyncStep::query()
            ->where('company_id', $this->companyId)
            ->where('run_id', $this->runId)
            ->orderBy('seq')
            ->get();
    }

    public function hasRows(): bool
    {
        return AiGenSyncStep::query()->where('company_id', $this->companyId)->where('run_id', $this->runId)->exists();
    }

    /**
     * 记下这一趟的步骤清单和同步前的地址簿。只在第一次执行时写，重试沿用。
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @param  array<string, mixed>  $idMapBefore
     */
    public function savePlan(array $steps, array $idMapBefore): void
    {
        $run = $this->run();

        if ($run === null) {
            return;
        }

        $progress = is_array($run->progress_json) ? $run->progress_json : [];
        $progress['sync_plan'] = array_values($steps);
        $progress['id_map_before'] = $idMapBefore === [] ? (object) [] : $idMapBefore;
        $run->forceFill(['progress_json' => $progress])->save();
    }

    /** @param array<int, string> $notices 要人工处理的提醒（如审批流删不掉要手工停用），成功时并进变更清单 */
    public function savePlanNotices(array $notices): void
    {
        $run = $this->run();

        if ($run === null || $notices === []) {
            return;
        }

        $progress = is_array($run->progress_json) ? $run->progress_json : [];
        $progress['sync_notices'] = array_values($notices);
        $run->forceFill(['progress_json' => $progress])->save();
    }

    /** @return array<int, string> */
    public function planNotices(): array
    {
        $notices = $this->run()?->progress_json['sync_notices'] ?? [];

        return is_array($notices) ? array_values(array_filter($notices, 'is_string')) : [];
    }

    /** @return array<int, array<string, mixed>>|null 没记过返回 null */
    public function plan(): ?array
    {
        $plan = $this->run()?->progress_json['sync_plan'] ?? null;

        return is_array($plan) ? array_values($plan) : null;
    }

    /** @return array<string, mixed>|null */
    public function idMapBefore(): ?array
    {
        $progress = $this->run()?->progress_json;

        if (! is_array($progress) || ! array_key_exists('id_map_before', $progress)) {
            return null;
        }

        return is_array($progress['id_map_before']) ? $progress['id_map_before'] : [];
    }

    /** 走到哪一段了：任务崩了、重试时据此判断续退回还是续删除 */
    public function reach(string $phase): void
    {
        $this->run()?->forceFill(['phase_reached' => $phase])->save();
    }

    public function phaseReached(): ?string
    {
        $phase = $this->run()?->phase_reached;

        return is_string($phase) && $phase !== '' ? $phase : null;
    }

    /**
     * 开始一步。
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $inverse  事先就知道的撤回信息（旧名、旧 id……）
     */
    public function start(array $step, array $inverse = [], ?int $planIndex = null): AiGenSyncStep
    {
        $seq = (int) AiGenSyncStep::query()->where('company_id', $this->companyId)->where('run_id', $this->runId)->max('seq') + 1;

        if ($planIndex !== null) {
            $inverse['plan_index'] = $planIndex;
        }

        return AiGenSyncStep::query()->create([
            'company_id' => $this->companyId,
            'session_id' => $this->sessionId,
            'run_id' => $this->runId,
            'seq' => $seq,
            'phase' => (string) $step['phase'],
            'kind' => (string) $step['kind'],
            'object_key' => mb_substr((string) $step['object_key'], 0, 128),
            'action' => (string) $step['action'],
            'inverse_json' => $inverse,
            'status' => AiGenSyncStep::STARTED,
            'started_at' => now(),
        ]);
    }

    /** 写到一半拿到的平台 id 先记上：后面那一下失败了，退回时也知道要撤哪个 */
    public function touch(AiGenSyncStep $row, int|string $platformId): void
    {
        $row->forceFill(['platform_id' => (string) $platformId])->save();
    }

    /**
     * @param  array<string, mixed>  $inverse  做完才知道的撤回信息，与开始时的合并
     * @param  array{set?: array<int, array{0: string, 1: string, 2: mixed}>, unset?: array<int, array{0: string, 1: string}>}  $mapPatch
     */
    public function done(AiGenSyncStep $row, int|string|null $platformId, array $inverse = [], array $mapPatch = []): void
    {
        $merged = array_replace(is_array($row->inverse_json) ? $row->inverse_json : [], $inverse);

        if ($mapPatch !== []) {
            $merged['map'] = $mapPatch;
        }

        $row->forceFill([
            'platform_id' => $platformId !== null && $platformId !== '' && $platformId !== 0 ? (string) $platformId : $row->platform_id,
            'inverse_json' => $merged,
            'status' => AiGenSyncStep::DONE,
            'finished_at' => now(),
        ])->save();
    }

    public function fail(AiGenSyncStep $row, Throwable $e): void
    {
        $row->forceFill([
            'status' => AiGenSyncStep::FAILED,
            'error_json' => self::errorOf($e, (string) $row->kind, (string) $row->object_key),
            'finished_at' => now(),
        ])->save();
    }

    /**
     * 开始退回某一步：另起一行 phase=rollback，指回被退回的那一行。
     */
    public function startCompensation(AiGenSyncStep $of, string $action): AiGenSyncStep
    {
        return $this->start([
            'phase' => SyncSteps::ROLLBACK,
            'kind' => $of->kind,
            'object_key' => $of->object_key,
            'action' => $action,
        ], ['of_seq' => (int) $of->seq]);
    }

    /** @param array{set?: array, unset?: array} $mapPatch */
    public function compensated(AiGenSyncStep $of, AiGenSyncStep $row, array $mapPatch = [], int|string|null $platformId = null): void
    {
        $this->done($row, $platformId, [], $mapPatch);
        $of->forceFill(['status' => AiGenSyncStep::COMPENSATED])->save();
    }

    public function compensateFailed(AiGenSyncStep $of, AiGenSyncStep $row, Throwable $e): void
    {
        $this->fail($row, $e);
        $of->forceFill(['status' => AiGenSyncStep::COMPENSATE_FAILED])->save();
    }

    /**
     * 同步前的地址簿 + 依次套上已做完步骤（含已做完的退回）的变化。
     *
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    public function replay(array $before, ?Collection $rows = null): array
    {
        $map = $before;

        foreach ($rows ?? $this->rows() as $row) {
            if ($row->status !== AiGenSyncStep::DONE && ! ($row->phase !== SyncSteps::ROLLBACK && in_array($row->status, [AiGenSyncStep::COMPENSATED, AiGenSyncStep::COMPENSATE_FAILED], true))) {
                continue;
            }

            $map = self::applyPatch($map, is_array($row->inverse_json['map'] ?? null) ? $row->inverse_json['map'] : []);
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  array{set?: array, unset?: array}  $patch
     * @return array<string, mixed>
     */
    public static function applyPatch(array $map, array $patch): array
    {
        foreach (is_array($patch['unset'] ?? null) ? $patch['unset'] : [] as $item) {
            [$kind, $key] = [(string) ($item[0] ?? ''), (string) ($item[1] ?? '')];

            if (is_array($map[$kind] ?? null)) {
                unset($map[$kind][$key]);
            }
        }

        foreach (is_array($patch['set'] ?? null) ? $patch['set'] : [] as $item) {
            [$kind, $key] = [(string) ($item[0] ?? ''), (string) ($item[1] ?? '')];

            if ($kind === '') {
                continue;
            }

            if ($key === '') {
                $map[$kind] = $item[2] ?? null;

                continue;
            }

            $sub = is_array($map[$kind] ?? null) ? $map[$kind] : [];
            $sub[$key] = $item[2] ?? null;
            $map[$kind] = $sub;
        }

        return $map;
    }

    /** @return array{done: int, failed: int, compensated: int} */
    public function summary(): array
    {
        $rows = $this->rows();

        return [
            'done' => $rows->where('phase', '!=', SyncSteps::ROLLBACK)->whereIn('status', [AiGenSyncStep::DONE, AiGenSyncStep::COMPENSATED, AiGenSyncStep::COMPENSATE_FAILED])->count(),
            'failed' => $rows->whereIn('status', [AiGenSyncStep::FAILED, AiGenSyncStep::COMPENSATE_FAILED])->where('phase', '!=', SyncSteps::ROLLBACK)->count(),
            'compensated' => $rows->where('status', AiGenSyncStep::COMPENSATED)->count(),
        ];
    }

    /** @return array<string, mixed> */
    public static function errorOf(Throwable $e, string $kind, string $key): array
    {
        if ($e instanceof ImportFailure) {
            return $e->toArray() + ['kind' => $kind];
        }

        return ['step' => $kind, 'object_key' => $key, 'message' => $e->getMessage(), 'http_status' => 0, 'remote_code' => null, 'kind' => $kind];
    }
}
