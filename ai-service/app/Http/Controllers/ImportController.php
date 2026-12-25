<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;

/**
 * 阶段 8：导入运行记录。
 *
 * 这些接口的调用方是**网关**，不是浏览器：网关领取一次导入、拿到蓝图全文、
 * 逐步回报进度。前端只读 GET，通过网关透传。
 *
 * POST  /sessions/{id}/import-runs           领取导入（返回 run + 蓝图全文）
 * GET   /sessions/{id}/import-runs/latest    最近一次导入的进度
 * PATCH /sessions/{id}/import-runs/{run}     回报进度
 * POST  /sessions/{id}/import-runs/{run}/finish  收尾（成功/失败/已回滚）
 */
class ImportController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ImportRunService $runs,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function claim(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        \App\Domain\CubeBuild\BoundSession::assertFree((int) $model->company_id, (int) $model->id);
        $alreadyRunning = $this->runs->importInFlight($model);
        $run = $this->runs->claim($model, $this->userId($request));

        return response()->json([
            'data' => [
                'run' => $this->presenter->importRun($run),
                'session' => $this->presenter->session($model->refresh()),
                // 网关需要蓝图全文才能落库，这是唯一会下发完整蓝图的地方。
                // 续传写的必须正好是这一趟绑定的那一版（见 ImportRunService::resumeFrom），不是此刻的最新
                'blueprint' => ((int) $run->attempt > 1 ? $this->runBlueprint($model, $run) : null)
                    ?? $this->blueprints->latest($model)->toArray(),
                // 上一次点的还在跑：别再派一个任务
                'already_running' => $alreadyRunning,
            ],
        ]);
    }

    /**
     * POST /sessions/{id}/sync-runs
     *
     * 领取一次发布后的差异同步。除了最新蓝图，还要把「上一次落库的那一版」一起
     * 下发 —— 网关不存蓝图，差异只能由 ai-service 把两版都给过去让它自己比。
     */
    public function claimSync(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        \App\Domain\CubeBuild\BoundSession::assertFree((int) $model->company_id, (int) $model->id);
        $before = $this->runs->latest($model, AiGenImportRun::KIND_SYNC);
        $run = $this->runs->claimSync($model, $this->userId($request));

        $data = [
            'run' => $this->presenter->importRun($run),
            'session' => $this->presenter->session($model->refresh()),
            'blueprint' => $this->blueprints->latest($model)->toArray(),
            'published_blueprint' => $this->publishedBlueprint($model),
        ];

        // 原子同步（契约 43 · 7.2）：告诉执行方走新流程、是不是续跑、是不是已经有一趟在跑（在跑就别再派一个任务）
        if (ImportRunService::isAtomic($run)) {
            $data['blueprint'] = $this->runBlueprint($model, $run) ?? $data['blueprint'];
            $data['sync'] = [
                'mode' => ImportRunService::SYNC_ATOMIC,
                'resume' => (int) $run->attempt > 1,
                'already_running' => $before !== null && (int) $before->id === (int) $run->id
                    && $before->status === ImportRunStatus::Running,
                'phase_reached' => $run->getAttribute('phase_reached'),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /** POST /sessions/{id}/sync-runs/{run}/finish */
    public function finishSync(Request $request, int $session, int $run): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = $this->runs->find($model, $run);

        if ($record === null) {
            return ApiError::json('IMPORT_RUN_NOT_FOUND', 'ai.import_run_not_found', 404);
        }

        $data = $request->validate([
            // rolled_back / incomplete 只有原子同步会报（契约 43 · 7.3）
            'status' => ['required', 'string', 'in:succeeded,partially_succeeded,failed,rolled_back,incomplete'],
            'changes' => ['sometimes', 'array'],
            'id_map' => ['sometimes', 'array'],
            'errors' => ['sometimes', 'array'],
            'phase_reached' => ['sometimes', 'nullable', 'string', 'in:create,update,delete,rollback'],
        ]);

        if (in_array($data['status'], ['rolled_back', 'incomplete'], true) && ! ImportRunService::isAtomic($record)) {
            return response()->json([
                'code' => 'SYNC_STATUS_INVALID',
                'message' => '这一趟不是原子同步，不能报「已退回」或「没完成」。',
            ], 422);
        }

        $updated = $this->runs->finishSync(
            $record,
            ImportRunStatus::from($data['status']),
            $data['changes'] ?? [],
            $data['id_map'] ?? [],
            $data['errors'] ?? [],
            $data['phase_reached'] ?? null,
        );

        return response()->json([
            'data' => [
                'run' => $this->presenter->importRun($updated),
                'session' => $this->presenter->session($model->refresh()),
            ],
        ]);
    }

    public function latest(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $kind = $request->query('kind');
        $kind = in_array($kind, [AiGenImportRun::KIND_IMPORT, AiGenImportRun::KIND_SYNC, AiGenImportRun::KIND_DEMO], true)
            ? $kind
            : null;
        $run = $this->runs->latest($model, $kind);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                // 同步趟多带三项（契约 43 · 7.5）：sync_state / incomplete_phase / steps_summary，前端据此显示顶栏
                'run' => $run === null ? null : $this->presenter->importRun($run) + $this->runs->syncState($run),
            ],
        ]);
    }

    public function progress(Request $request, int $session, int $run): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = $this->runs->find($model, $run);

        if ($record === null) {
            return ApiError::json('IMPORT_RUN_NOT_FOUND', 'ai.import_run_not_found', 404);
        }

        $data = $request->validate([
            'progress' => ['sometimes', 'array'],
            'id_map' => ['sometimes', 'array'],
            'system_app_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $updated = $this->runs->progress(
            $record,
            $data['progress'] ?? [],
            $data['id_map'] ?? [],
            $data['system_app_id'] ?? null,
        );

        return response()->json(['data' => $this->presenter->importRun($updated)]);
    }

    public function finish(Request $request, int $session, int $run): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = $this->runs->find($model, $run);

        if ($record === null) {
            return ApiError::json('IMPORT_RUN_NOT_FOUND', 'ai.import_run_not_found', 404);
        }

        $data = $request->validate([
            'status' => ['required', 'string', 'in:succeeded,partially_succeeded,failed,rolled_back'],
            'progress' => ['sometimes', 'array'],
            'id_map' => ['sometimes', 'array'],
            'errors' => ['sometimes', 'array'],
            'system_app_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $updated = $this->runs->finish(
            $record,
            ImportRunStatus::from($data['status']),
            $data['progress'] ?? [],
            $data['id_map'] ?? [],
            $data['errors'] ?? [],
            $data['system_app_id'] ?? null,
        );

        return response()->json([
            'data' => [
                'run' => $this->presenter->importRun($updated),
                'session' => $this->presenter->session($model->refresh()),
            ],
        ]);
    }

    /**
     * 这一趟同步绑定的那一版蓝图（领取时记下的 blueprint_id）。
     *
     * 原子同步成功后 published_blueprint_id 推到的就是它，所以落库的必须正好是它，
     * 而不是此刻的「最新」（流水线的工作蓝图可能比它新）。
     *
     * @return array<string, mixed>|null
     */
    private function runBlueprint(AiGenSession $session, AiGenImportRun $run): ?array
    {
        $record = AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->whereKey($run->blueprint_id)
            ->first();

        return is_array($record?->blueprint_json) ? $record->blueprint_json : null;
    }

    /**
     * 上一次成功落库的那一版蓝图。
     *
     * 理论上一定存在（claimSync 已经校验过 published_blueprint_id），
     * 兜底给空蓝图：那样同步会把所有对象当成新增，比抛异常安全。
     *
     * @return array<string, mixed>
     */
    private function publishedBlueprint(AiGenSession $session): array
    {
        $record = AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->whereKey($session->published_blueprint_id)
            ->first();

        return is_array($record?->blueprint_json) ? $record->blueprint_json : [];
    }
}
