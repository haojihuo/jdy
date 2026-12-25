<?php

namespace App\Http\Controllers;

use App\Domain\CubeBuild\BoundSession;
use App\Domain\Generation\ImportRunStatus;
use App\Http\Concerns\ResolvesRequestContext;
use App\Jobs\ImportBlueprintJob;
use App\Jobs\SeedDemoDataJob;
use App\Models\AiGenImportRun;
use App\Publish\AiRunClient;
use App\Publish\BlueprintImporter;
use App\Publish\DemoData\DemoDataSeeder;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 发布 / 同步 / 导入状态 —— 原网关 AiImportEngineController + AiStudioEngineController，整体迁入 ai-service。
 *
 * 落库由 {@see TenantWriter} 直连各原子服务（X-Company-Id / X-User-Id），网关只剩透传。
 * 运行记录仍走本服务的 import-runs 接口（{@see AiRunClient} 回环调用），契约与原来一致。
 *
 *  POST   /sessions/{s}/publish          首次发布（队列）
 *  POST   /sessions/{s}/sync             发布后的差异同步（队列）
 *  GET    /sessions/{s}/import           最近一次运行的进度（?kind=import|sync|demo）
 *  POST   /sessions/{s}/import           老向导：同步导入（保留）
 *  POST   /sessions/{s}/import/abandon   放弃：按 id_map 逆序删除已建对象
 *  POST   /sessions/{s}/demo-data        生成演示数据（需 AI_DEMO_DATA_ENABLED；?append=1 允许追加）
 *  DELETE /sessions/{s}/demo-data        清除演示数据（只按账本逐条删）
 *  GET    /sessions/{s}/demo-data        账本统计（已有多少条）
 */
class PublishController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(private readonly BlueprintImporter $importer) {}

    public function publish(Request $request, int $session): JsonResponse
    {
        if (($remote = $this->requireRemote()) !== null) {
            return $remote;
        }
        if (($denied = $this->requireBuildPermission($request)) !== null) {
            return $denied;
        }

        $options = $request->validate(['demo_data' => 'sometimes|boolean']);
        $demo = (bool) ($options['demo_data'] ?? false) && (bool) config('atomic.demo_data_enabled');

        /*
         * 首次发布要新建一个系统：先按套餐的系统数（max_cube_systems，STOCK）预检一次，免得排了队、导入到一半才被
         * company-service 拒。当前系统数用 billing 快照里的 used（company-service 是系统数的执行方，billing 那里有数）；
         * 不够 402 原样透传。billing 问不到时放行——真正的底线仍在 company-service 建系统那一步。
         */
        $runs = $this->runClient($request);

        // H2：「继续发布」接着上一趟、往已经建好的那个系统里补，不再新建系统，不该被系统数额度挡住
        if (! $this->resumingBuiltSystem($runs, $session)) {
            app(\App\Support\Billing\BillingClient::class)->check((int) $request->headers->get('X-Company-Id', 0), 'max_cube_systems', 1, null, $this->userId($request));
        }

        try {
            $claim = $runs->claim($session); // 绑定了手建系统的会话在这里被拒（ImportController），409 原样转给前端
        } catch (ConnectionException $e) {
            return $this->unreachable($e);
        }

        if ($claim->failed()) {
            return response()->json($claim->json() ?? ['message' => $claim->body()], $claim->status());
        }

        $data = $claim->json('data');
        $runId = (int) ($data['run']['id'] ?? 0);

        if ($runId <= 0 || ! is_array($data['blueprint'] ?? null)) {
            return response()->json(['code' => 'AI_IMPORT_CLAIM_INVALID', 'message' => '没有拿到可用的发布记录与蓝图。'], 502);
        }

        // 连点两下，或者对话里点了、顶栏又点：已经有一趟在跑就只回进度，两个任务会各建一份
        if ((bool) ($data['already_running'] ?? false)) {
            return $this->accepted($data, 'publish', '上一次发布还在进行中，等它做完再看结果。');
        }

        $this->dispatchImport($request, $session, 'publish', $data, ['demo_data' => $demo]);

        return $this->accepted($data, 'publish');
    }

    public function sync(Request $request, int $session): JsonResponse
    {
        if (($remote = $this->requireRemote()) !== null) {
            return $remote;
        }
        if (($denied = $this->requireBuildPermission($request)) !== null) {
            return $denied;
        }

        $runs = $this->runClient($request);

        try {
            $claim = $runs->claimSync($session);
        } catch (ConnectionException $e) {
            return $this->unreachable($e);
        }

        if ($claim->failed()) {
            return response()->json($claim->json() ?? ['message' => $claim->body()], $claim->status());
        }

        $data = $claim->json('data');
        $runId = (int) ($data['run']['id'] ?? 0);
        $appId = (int) ($data['run']['system_app_id'] ?? 0);

        if ($runId <= 0 || $appId <= 0 || ! is_array($data['blueprint'] ?? null)) {
            return response()->json(['code' => 'AI_SYNC_CLAIM_INVALID', 'message' => '没有拿到可用的同步记录与蓝图。'], 502);
        }

        // 原子同步（契约 43 · 7.4）：已经有一趟在跑就不再派任务（两个任务同时写同一趟会互相踩），只回进度
        $sync = is_array($data['sync'] ?? null) ? $data['sync'] : [];

        if ((bool) ($sync['already_running'] ?? false)) {
            return $this->accepted($data, 'sync', '上一次同步还在进行中，等它做完再看结果。');
        }

        $this->dispatchImport($request, $session, 'sync', $data);

        if ((bool) ($sync['resume'] ?? false)) {
            $data['run'] = ['resumed' => true] + (is_array($data['run'] ?? null) ? $data['run'] : []);

            return $this->accepted($data, 'sync', ($sync['phase_reached'] ?? null) === 'rollback'
                ? '上次同步没完成，正在接着把在用的系统退回同步前的样子。'
                : '上次同步没完成，正在接着把剩下的删除做完。');
        }

        return $this->accepted($data, 'sync');
    }

    public function status(Request $request, int $session): JsonResponse
    {
        $kind = $request->query('kind');

        try {
            $latest = $this->runClient($request)->latest(
                $session,
                in_array($kind, ['import', 'sync', 'demo'], true) ? $kind : null,
            );
        } catch (ConnectionException $e) {
            return $this->unreachable($e);
        }

        return response()->json($latest->json() ?? ['message' => $latest->body()], $latest->status());
    }

    /** 老向导：在请求内同步导完 */
    public function run(Request $request, int $session): JsonResponse
    {
        if (($remote = $this->requireRemote()) !== null) {
            return $remote;
        }
        if (($denied = $this->requireBuildPermission($request)) !== null) {
            return $denied;
        }

        $options = $request->validate([
            'skip_flows' => 'sometimes|boolean',
            'skip_data_flows' => 'sometimes|boolean',
        ]);

        $runs = $this->runClient($request);

        try {
            $claim = $runs->claim($session);
        } catch (ConnectionException $e) {
            return $this->unreachable($e);
        }

        if ($claim->failed()) {
            return response()->json($claim->json() ?? ['message' => $claim->body()], $claim->status());
        }

        $runId = (int) $claim->json('data.run.id');
        $blueprint = $claim->json('data.blueprint');
        $idMap = $claim->json('data.run.id_map') ?? [];

        if ($runId <= 0 || ! is_array($blueprint)) {
            return response()->json(['code' => 'AI_IMPORT_CLAIM_INVALID', 'message' => '没有拿到可用的导入记录与蓝图。'], 502);
        }

        ignore_user_abort(true);
        @set_time_limit(0);

        $outcome = $this->importer->import(
            $this->tenantWriter($request),
            $blueprint,
            is_array($idMap) ? $idMap : [],
            function (array $progress, array $map) use ($runs, $session, $runId): void {
                $runs->patch($session, $runId, $progress, $map);
            },
            [
                'skip_flows' => (bool) ($options['skip_flows'] ?? false),
                'skip_data_flows' => (bool) ($options['skip_data_flows'] ?? false),
            ],
        );

        return $this->reportFinish($runs, $session, $runId, $outcome->toPayload());
    }

    public function abandon(Request $request, int $session): JsonResponse
    {
        if (($remote = $this->requireRemote()) !== null) {
            return $remote;
        }
        if (($denied = $this->requireBuildPermission($request)) !== null) {
            return $denied;
        }

        $runs = $this->runClient($request);

        try {
            $latest = $runs->latest($session);
        } catch (ConnectionException $e) {
            return $this->unreachable($e);
        }

        if ($latest->failed()) {
            return response()->json($latest->json() ?? ['message' => $latest->body()], $latest->status());
        }

        $runId = (int) $latest->json('data.run.id');
        if ($runId <= 0) {
            return response()->json(['code' => 'AI_IMPORT_RUN_NOT_FOUND', 'message' => '这个会话还没有导入记录，无需回滚。'], 404);
        }

        $idMap = $latest->json('data.run.id_map');

        ignore_user_abort(true);
        @set_time_limit(0);

        $outcome = $this->importer->rollback($this->tenantWriter($request), is_array($idMap) ? $idMap : []);

        // 应用连同表单一起删了，账本里这套系统的演示数据行同步关账（不再有东西可清）。
        // 只在删应用这一步没报错时关：应用还在，账本就还得留着给人清
        $appId = (int) (is_array($idMap) ? ($idMap['app']['id'] ?? 0) : 0);
        $appDeleteFailed = array_filter($outcome->errors, static fn ($e): bool => is_array($e) && ($e['step'] ?? '') === 'app');
        if ($appId > 0 && $appDeleteFailed === []) {
            try {
                DemoDataSeeder::closeLedgerForRolledBackSystem($this->companyId($request), $appId);
            } catch (\Throwable $e) {
                // 记账失败不能把一次已经完成的回滚报成失败；账本里多几行「活着」的记录，下次清除时会按 404 关掉
                Log::warning('demo ledger close after rollback failed', ['system_id' => $appId, 'error' => $e->getMessage()]);
            }
            // 契约 17 · A9（AIK 集成补）：自定义页面的栏目随应用删了，ai_custom_pages 退回待发布，重新发布时重建
            try {
                \App\Domain\CustomPage\CustomPagePublisher::resetAfterRollback($this->companyId($request), $appId);
            } catch (\Throwable $e) {
                Log::warning('custom page reset after rollback failed', ['system_id' => $appId, 'error' => $e->getMessage()]);
            }
        }

        return $this->reportFinish($runs, $session, $runId, $outcome->toPayload());
    }

    /**
     * 生成演示数据（队列）。
     *
     * 账本里已经有这套系统的演示数据时默认拒绝（409 DEMO_EXISTS），避免手一抖灌两遍；
     * 想再来一批要显式传 append=true。正在生成 / 清除时拒绝（409 DEMO_BUSY）。
     */
    public function seedDemo(Request $request, int $session): JsonResponse
    {
        BoundSession::assertFree($this->companyId($request), $session);
        if (($off = $this->demoDisabled()) !== null) {
            return $off;
        }

        $options = $request->validate(['append' => 'sometimes|boolean']);

        $published = $this->publishedRun($request, $session);
        if ($published instanceof JsonResponse) {
            return $published;
        }

        $companyId = $this->companyId($request);
        $appId = (int) $published['system_app_id'];

        if (($busy = $this->demoBusy($request, $session, $companyId, $appId)) !== null) {
            return $busy;
        }

        $summary = DemoDataSeeder::summary($companyId, $session, $appId);

        if ($summary['live'] > 0 && ! (bool) ($options['append'] ?? false)) {
            return response()->json([
                'code' => 'DEMO_EXISTS',
                'message' => '这套系统里已经有 '.$summary['live'].' 条演示数据。可以先清除再生成，或选择追加一批。',
                'data' => $summary,
            ], 409);
        }

        dispatch(new SeedDemoDataJob($session, $companyId, $this->userId($request)));

        return response()->json(['data' => ['queued' => true, 'kind' => 'demo', 'existing' => $summary['live']]], 202);
    }

    /**
     * 清除演示数据：只按账本逐条核对后软删（见 DemoDataSeeder::clear 的五条硬约束）。
     * 账本为空时直接返回零，不向任何原子服务发请求。
     */
    public function clearDemo(Request $request, int $session, DemoDataSeeder $seeder): JsonResponse
    {
        if (($off = $this->demoDisabled()) !== null) {
            return $off;
        }

        $published = $this->publishedRun($request, $session);
        if ($published instanceof JsonResponse) {
            return $published;
        }

        $companyId = $this->companyId($request);
        $appId = (int) $published['system_app_id'];

        if (($busy = $this->demoBusy($request, $session, $companyId, $appId)) !== null) {
            return $busy;
        }

        $lock = Cache::lock($this->demoLockKey($companyId, $appId), 1800);

        if (! $lock->get()) {
            return response()->json(['code' => 'DEMO_BUSY', 'message' => '演示数据正在处理中，请稍后再试。'], 409);
        }

        ignore_user_abort(true);
        @set_time_limit(0);

        try {
            $result = $seeder->clear(
                $this->tenantWriter($request),
                $companyId,
                $session,
                $appId,
                is_array($published['id_map'] ?? null) ? $published['id_map'] : [],
            );
        } catch (ImportFailure $e) {
            return response()->json(['code' => 'DEMO_CLEAR_FAILED', 'message' => '清除演示数据失败：'.$e->getMessage()], 502);
        } finally {
            $lock->release();
        }

        return response()->json(['data' => $result]);
    }

    /** 账本统计：已有多少条、分布在哪些表单、有没有没走完的审批 / 没清掉的行 */
    public function demoSummary(Request $request, int $session): JsonResponse
    {
        $enabled = (bool) config('atomic.demo_data_enabled');
        $companyId = $this->companyId($request);
        $model = $this->findSession($request, $session);
        $appId = (int) $model->target_system_app_id;

        $summary = $enabled && $appId > 0
            ? DemoDataSeeder::summary($companyId, $session, $appId)
            : ['live' => 0, 'by_form' => [], 'last_batch_at' => null, 'stuck_approvals' => 0, 'failed_clears' => 0];

        return response()->json(['data' => $summary + ['enabled' => $enabled]]);
    }

    // ---------------- 内部 ----------------

    /** 落库要写四个原子服务，只在 remote 模式下有意义 */
    /**
     * 上一趟发布停在半路、而且已经建出了系统：这次是续传，不占新的系统名额。
     * 问不到就当首次发布处理（照旧预检），宁可多拦一次也不漏检。
     */
    private function resumingBuiltSystem(AiRunClient $runs, int $session): bool
    {
        try {
            $latest = $runs->latest($session, AiGenImportRun::KIND_IMPORT);
        } catch (\Throwable) {
            return false;
        }

        if (! $latest->successful()) {
            return false;
        }

        $run = $latest->json('data.run');

        return is_array($run)
            && ($run['resumable'] ?? false) === true
            && (int) ($run['system_app_id'] ?? 0) > 0;
    }

    private function requireRemote(): ?JsonResponse
    {
        if (config('atomic.mode') === 'remote') {
            return null;
        }

        return response()->json(['code' => 'ATOMIC_MODE_REQUIRED', 'message' => 'AI 发布需要 atomic.mode=remote。'], 501);
    }

    private function demoDisabled(): ?JsonResponse
    {
        if ((bool) config('atomic.demo_data_enabled')) {
            return null;
        }

        return response()->json([
            'code' => 'DEMO_DATA_DISABLED',
            'message' => '演示数据功能在本环境未启用（AI_DEMO_DATA_ENABLED）。',
        ], 501);
    }

    /**
     * 正在生成（有 running 的 demo run）或正在清除（锁被占着）都算忙。
     * 两件事不能交叉：一边往账本里加行一边按账本删，结果没法向用户解释。
     */
    private function demoBusy(Request $request, int $session, int $companyId, int $appId): ?JsonResponse
    {
        $running = AiGenImportRun::query()
            ->where('company_id', $companyId)
            ->where('session_id', $session)
            ->where('kind', AiGenImportRun::KIND_DEMO)
            ->where('status', ImportRunStatus::Running->value)
            ->exists();

        if ($running) {
            return response()->json(['code' => 'DEMO_BUSY', 'message' => '演示数据正在生成中，等它结束再操作。'], 409);
        }

        $probe = Cache::lock($this->demoLockKey($companyId, $appId), 5);

        if (! $probe->get()) {
            return response()->json(['code' => 'DEMO_BUSY', 'message' => '演示数据正在清除中，请稍后再试。'], 409);
        }

        $probe->release();

        return null;
    }

    private function demoLockKey(int $companyId, int $appId): string
    {
        return 'ai-demo-clear:'.$companyId.':'.$appId;
    }

    /** @return array<string, mixed>|JsonResponse */
    private function publishedRun(Request $request, int $session): array|JsonResponse
    {
        try {
            $latest = $this->runClient($request)->latest($session);
        } catch (ConnectionException $e) {
            return $this->unreachable($e);
        }

        if ($latest->failed()) {
            return response()->json($latest->json() ?? ['message' => $latest->body()], $latest->status());
        }

        $run = $latest->json('data.run');

        if (! is_array($run) || (int) ($run['system_app_id'] ?? 0) <= 0
            || ! in_array($run['status'] ?? '', ['succeeded', 'partially_succeeded'], true)) {
            return response()->json(['code' => 'NOT_PUBLISHED', 'message' => '这套系统还没有发布成功。'], 422);
        }

        return $run;
    }

    /**
     * @param  array<string, mixed>  $claim
     * @param  array<string, mixed>  $options
     */
    private function dispatchImport(Request $request, int $session, string $kind, array $claim, array $options = []): void
    {
        $job = new ImportBlueprintJob(
            $session,
            $this->companyId($request),
            $this->userId($request),
            $kind,
            $claim,
            $options,
        );

        if ($kind === 'publish' && ($options['demo_data'] ?? false)) {
            $job->chain([new SeedDemoDataJob($session, $this->companyId($request), $this->userId($request))]);
        }

        dispatch($job);
    }

    /** @param array<string, mixed> $claim */
    private function accepted(array $claim, string $kind, ?string $message = null): JsonResponse
    {
        $data = [
            'run' => $claim['run'] ?? null,
            'session' => $claim['session'] ?? null,
            'queued' => true,
            'kind' => $kind,
        ];

        // 续跑「同步没完成」或已有一趟在跑时给一句话（契约 43 · 7.4）；平常不带，老回应不变
        if ($message !== null) {
            $data['message'] = $message;
        }

        return response()->json(['data' => $data], 202);
    }

    /** @param array<string, mixed> $payload */
    private function reportFinish(AiRunClient $runs, int $session, int $runId, array $payload): JsonResponse
    {
        try {
            $finish = $runs->finish($session, $runId, $payload);
        } catch (ConnectionException $e) {
            Log::error('ai import finish report failed', ['session_id' => $session, 'run_id' => $runId, 'error' => $e->getMessage()]);

            return response()->json([
                'code' => 'AI_IMPORT_STATE_UNSYNCED',
                'message' => '导入已执行，但状态没能记录，请稍后刷新查看。',
                'data' => $payload,
            ], 502);
        }

        if ($finish->failed()) {
            Log::error('ai import finish rejected', ['session_id' => $session, 'run_id' => $runId, 'status' => $finish->status(), 'body' => $finish->body()]);
        }

        return response()->json($finish->json() ?? ['data' => $payload], $finish->status());
    }

    private function unreachable(ConnectionException $e): JsonResponse
    {
        Log::error('ai-service self loopback unreachable', ['error' => $e->getMessage()]);

        return response()->json(['code' => 'AI_SERVICE_UNREACHABLE', 'message' => 'AI 服务内部回环不可达，本次操作未开始。'], 502);
    }

    private function tenantWriter(Request $request): TenantWriter
    {
        return new TenantWriter($this->companyId($request), $this->userId($request));
    }

    /**
     * 发布器要以操作人身份直写 company / forms / workflow / print / datafactory，这些写入不经过网关的角色检查。
     * 所以动手之前先确认操作人在平台上本来就能搭建系统（审计 Z-048）；AI 工作台的 editor 角色只代表「能用 AI 设计」，
     * 不代表「能往企业里建系统」。
     */
    private function requireBuildPermission(Request $request): ?JsonResponse
    {
        if (! (bool) config('atomic.publish_require_build_perm', true)) {
            return null;
        }
        if (app(\App\Acl\CompanyProbe::class)->canBuildSystems($this->companyId($request), $this->userId($request))) {
            return null;
        }

        return response()->json([
            'code' => 'AI_PUBLISH_FORBIDDEN',
            'message' => '当前账号没有在本企业搭建系统的权限，不能发布或同步 AI 生成的系统。请联系企业超级管理员发布，或在管理员权限里授予「表单设计维护」。',
        ], 403);
    }

    private function runClient(Request $request): AiRunClient
    {
        return new AiRunClient($this->companyId($request), $this->userId($request));
    }
}
