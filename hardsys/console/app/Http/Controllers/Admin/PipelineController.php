<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HsAudit;
use App\Models\HsPipelineRun;
use App\Models\HsPipelineStep;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsSystem;
use App\Models\HsVersion;
use App\Pipeline\Assembler;
use App\Pipeline\PipelineOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * 第 4 批 a：代码生成流水线 /systems/{id}/pipeline/**、/systems/{id}/versions/**。企业管理员。
 */
class PipelineController extends Controller
{
    public function __construct(private readonly PipelineOrchestrator $pipeline, private readonly Assembler $assembler) {}

    /** 一键开发：用当前已批准的原型 + 计划书 */
    public function start(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        [$s, $plan, $proto] = $this->inputs($system);
        try {
            $run = $this->pipeline->start($system, $s, $plan, $proto, $this->userId($request));
        } catch (RuntimeException $e) {
            return response()->json(['code' => 'HS_PIPELINE_BUSY', 'message' => $e->getMessage()], 409);
        }
        HsAudit::record('admin', 'admin.pipeline.start', $this->ctx($request, $system), 'ok', $system->slug, ['run_id' => $run->id, 'version' => $run->version]);

        return response()->json(['run' => $this->runView($run->fresh())], 201);
    }

    /** 当前（最近一次）运行 + 历史 */
    public function show(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $runs = HsPipelineRun::query()->where('system_id', $system->id)->orderByDesc('id')->limit(20)->get();
        foreach ($runs as $r) {
            $this->pipeline->markStuckIfNeeded($r);
        }
        $current = $runs->first();

        return response()->json([
            'current' => $current ? $this->runView($current->fresh()) : null,
            'items' => $runs->map(fn (HsPipelineRun $r): array => $this->runView($r, false))->values(),
            'steps' => array_map(fn (string $n): array => ['name' => $n, 'label' => HsPipelineRun::STEP_LABELS[$n]], HsPipelineRun::STEPS),
            'system_status' => $system->status,
            'current_version_id' => $system->current_version_id,
            'can_start' => $system->current_prototype_id !== null && HsPrototype::query()->whereKey($system->current_prototype_id)->where('status', 'approved')->exists()
                && ! HsPipelineRun::query()->where('system_id', $system->id)->whereIn('status', HsPipelineRun::ACTIVE)->exists(),
            'publish_confirm' => (bool) config('hardsys.pipeline.publish_confirm', true),
        ]);
    }

    public function run(Request $request, int $id, int $runId): JsonResponse
    {
        $system = $this->find($request, $id);
        $run = HsPipelineRun::query()->where('system_id', $system->id)->findOrFail($runId);
        $this->pipeline->markStuckIfNeeded($run);

        return response()->json(['run' => $this->runView($run->fresh())]);
    }

    /** 从这一步重跑 */
    public function rerun(Request $request, int $id, int $runId): JsonResponse
    {
        $system = $this->find($request, $id);
        $run = HsPipelineRun::query()->where('system_id', $system->id)->findOrFail($runId);
        $data = $request->validate(['from_step' => ['required', 'string', 'in:'.implode(',', HsPipelineRun::STEPS)]]);
        $this->pipeline->markStuckIfNeeded($run);
        try {
            $run = $this->pipeline->rerun($run->fresh(), $data['from_step'], $this->userId($request));
        } catch (RuntimeException $e) {
            return response()->json(['code' => 'HS_PIPELINE_STATE', 'message' => $e->getMessage()], 409);
        }
        HsAudit::record('admin', 'admin.pipeline.rerun', $this->ctx($request, $system), 'ok', $system->slug, ['run_id' => $run->id, 'from_step' => $data['from_step']]);

        return response()->json(['run' => $this->runView($run->fresh())]);
    }

    /** 管理员确认发布：自检通过后停在「待确认发布」的运行，从部署步继续（审计 Z-094） */
    public function publish(Request $request, int $id, int $runId): JsonResponse
    {
        $system = $this->find($request, $id);
        $run = HsPipelineRun::query()->where('system_id', $system->id)->findOrFail($runId);
        try {
            $run = $this->pipeline->confirmPublish($run, $this->userId($request));
        } catch (RuntimeException $e) {
            return response()->json(['code' => 'HS_PIPELINE_STATE', 'message' => $e->getMessage()], 409);
        }
        HsAudit::record('admin', 'admin.pipeline.publish', $this->ctx($request, $system), 'ok', $system->slug, ['run_id' => $run->id, 'version' => $run->version]);

        return response()->json(['run' => $this->runView($run->fresh())]);
    }

    /** 取消：正在跑的（编排器在下一步 / 下一次心跳处停下）或停在「待确认发布」的都可以取消 */
    public function cancel(Request $request, int $id, int $runId): JsonResponse
    {
        $system = $this->find($request, $id);
        $run = HsPipelineRun::query()->where('system_id', $system->id)->findOrFail($runId);
        if (! $run->isActive()) {
            return response()->json(['code' => 'HS_PIPELINE_STATE', 'message' => "当前状态 {$run->status} 不能取消"], 409);
        }
        // 条件更新：只在仍是活动状态时改成 cancelled，避免把刚刚跑完（succeeded）的运行改回去（审计 Z-119）
        $changed = HsPipelineRun::query()->whereKey($run->id)->whereIn('status', HsPipelineRun::ACTIVE)
            ->update(['status' => 'cancelled', 'error' => '管理员取消', 'finished_at' => now()]);
        if ($changed === 0) {
            return response()->json(['code' => 'HS_PIPELINE_STATE', 'message' => '这次运行已经结束，不能取消'], 409);
        }
        HsPipelineStep::query()->where('run_id', $run->id)->where('status', 'running')->update(['status' => 'failed', 'error' => '管理员取消']);
        HsAudit::record('admin', 'admin.pipeline.cancel', $this->ctx($request, $system), 'ok', $system->slug, ['run_id' => $run->id]);

        return response()->json(['run' => $this->runView($run->fresh())]);
    }

    public function versions(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $items = HsVersion::query()->where('system_id', $system->id)->orderByDesc('version')->get()
            ->map(fn (HsVersion $v): array => $this->versionView($system, $v, false));

        return response()->json(['items' => $items, 'current_version_id' => $system->current_version_id]);
    }

    public function version(Request $request, int $id, int $vid): JsonResponse
    {
        $system = $this->find($request, $id);
        $v = HsVersion::query()->where('system_id', $system->id)->findOrFail($vid);

        return response()->json(['version' => $this->versionView($system, $v)]);
    }

    /** 导出代码 zip（不含 vendor / node_modules / .git / 前端产物） */
    public function export(Request $request, int $id, int $vid): StreamedResponse|JsonResponse
    {
        $system = $this->find($request, $id);
        $v = HsVersion::query()->where('system_id', $system->id)->findOrFail($vid);
        $root = $this->assembler->root($system->slug, $v->version);
        if (! is_dir($root)) {
            return response()->json(['code' => 'HS_VERSION_GONE', 'message' => '这个版本的工作区已不存在'], 404);
        }
        if (! class_exists(ZipArchive::class)) {
            return response()->json(['code' => 'HS_ZIP_UNAVAILABLE', 'message' => '服务器没有 zip 扩展'], 503);
        }
        $files = $this->assembler->files($root);
        $tmp = tempnam(sys_get_temp_dir(), 'hs-export-');
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            return response()->json(['code' => 'HS_ZIP_FAILED', 'message' => '打包失败'], 500);
        }
        $prefix = "{$system->slug}-v{$v->version}/";
        foreach ($files as $rel) {
            $zip->addFile("{$root}/{$rel}", $prefix.$rel);
        }
        $zip->close();
        HsAudit::record('admin', 'admin.version.export', $this->ctx($request, $system), 'ok', $system->slug, ['version_id' => $v->id, 'files' => count($files)]);

        return response()->streamDownload(function () use ($tmp): void {
            readfile($tmp);
            @unlink($tmp);
        }, "{$system->slug}-v{$v->version}.zip", ['Content-Type' => 'application/zip']);
    }

    // ------------------------------------------------------------ helpers

    /** @return array{0: HsPmSession, 1: HsPlan, 2: HsPrototype} */
    private function inputs(HsSystem $system): array
    {
        $s = $system->current_pm_session_id ? HsPmSession::query()->find($system->current_pm_session_id) : null;
        if ($s === null) {
            abort(response()->json(['code' => 'HS_PM_NO_SESSION', 'message' => '还没有开始需求挖掘'], 404));
        }
        $plan = $system->current_plan_id ? HsPlan::query()->where('system_id', $system->id)->find($system->current_plan_id) : null;
        if ($plan === null || $plan->status !== 'approved') {
            abort(response()->json(['code' => 'HS_PLAN_NOT_APPROVED', 'message' => '先批准计划书'], 409));
        }
        $proto = $system->current_prototype_id ? HsPrototype::query()->where('system_id', $system->id)->find($system->current_prototype_id) : null;
        if ($proto === null || $proto->status !== 'approved') {
            abort(response()->json(['code' => 'HS_PROTO_NOT_APPROVED', 'message' => '先批准原型，再开始开发'], 409));
        }

        return [$s, $plan, $proto];
    }

    /** @return array<string, mixed> */
    private function runView(HsPipelineRun $run, bool $full = true): array
    {
        $stats = (array) ($run->stats ?? []);
        $out = [
            'id' => $run->id, 'version' => $run->version, 'status' => $run->status, 'step' => $run->step, 'step_label' => HsPipelineRun::STEP_LABELS[$run->step] ?? $run->step,
            'from_step' => $run->from_step, 'error' => $run->error, 'version_id' => $run->version_id, 'prototype_id' => $run->prototype_id,
            'budget' => $run->budget, 'repairs' => (int) ($stats['repairs'] ?? 0), 'smoke_repairs' => (int) ($stats['smoke_repairs'] ?? 0),
            'message' => $stats['message'] ?? null, 'heartbeat_age' => $run->heartbeatAgeSeconds(), 'stuck_after' => max(60, (int) config('hardsys.pipeline.stuck_minutes', 15) * 60),
            'can_rerun' => $run->canRerun(), 'busy' => $run->isBusy(), 'can_publish' => $run->status === HsPipelineRun::AWAITING_PUBLISH,
            'started_at' => $run->started_at?->toIso8601String(), 'finished_at' => $run->finished_at?->toIso8601String(), 'created_at' => $run->created_at?->toIso8601String(),
            'steps' => $run->steps->map(fn (HsPipelineStep $st): array => [
                'name' => $st->name, 'label' => HsPipelineRun::STEP_LABELS[$st->name] ?? $st->name, 'seq' => $st->seq, 'status' => $st->status, 'error' => $st->error,
                'duration_ms' => $st->duration_ms, 'tokens' => $st->tokens, 'retries' => $st->retries,
                'output' => $full ? $st->output : null, 'started_at' => $st->started_at?->toIso8601String(), 'finished_at' => $st->finished_at?->toIso8601String(),
            ])->values(),
        ];
        if ($full) {
            $out['report'] = $run->report;
            $spec = (array) ($run->spec ?? []);
            $out['spec_summary'] = $spec === [] ? null : [
                'entities' => array_map(fn (array $e): array => ['key' => $e['key'], 'name' => $e['name'], 'table' => $e['table'], 'fields' => count($e['fields']), 'endpoints' => count($e['endpoints']), 'state_machine' => $e['state_machine'] !== null], (array) ($spec['entities'] ?? [])),
                'permissions' => count((array) ($spec['permissions'] ?? [])), 'menus' => count((array) ($spec['menus'] ?? [])),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function versionView(HsSystem $system, HsVersion $v, bool $full = true): array
    {
        $out = [
            'id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'commit' => $v->commit, 'short_commit' => $v->commit ? substr($v->commit, 0, 8) : null,
            'files_count' => $v->files_count, 'deployment_id' => $v->deployment_id, 'run_id' => $v->run_id,
            // 不再回显服务器上的工作区路径（审计 Z-156）；键保留为 null，前端类型不用跟着改
            'workspace_path' => null,
            'is_current' => $system->current_version_id === $v->id, 'created_at' => $v->created_at?->toIso8601String(),
            'export_url' => "/api/v1/hardsys/systems/{$system->id}/versions/{$v->id}/export",
        ];
        if ($full) {
            $out['changelog'] = $v->changelog;
            $out['reports'] = $v->reports;
        }

        return $out;
    }

    private function find(Request $request, int $id): HsSystem
    {
        return HsSystem::query()->where('company_id', (int) $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function userId(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    /** @return array<string, mixed> */
    private function ctx(Request $r, HsSystem $s): array
    {
        return ['system_id' => $s->id, 'company_id' => $s->company_id, 'user_id' => $this->userId($r), 'ip' => $r->ip()];
    }
}
