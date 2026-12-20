<?php

namespace App\Http\Controllers\Admin;

use App\Billing\QuotaDenied;
use App\Http\Controllers\Controller;
use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Llm\LlmGateway;
use App\Models\HsAudit;
use App\Models\HsEvent;
use App\Models\HsMessage;
use App\Models\HsPipelineRun;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsQuestion;
use App\Models\HsRequirement;
use App\Models\HsResearchCard;
use App\Models\HsResearchReport;
use App\Models\HsSearchLog;
use App\Models\HsSource;
use App\Models\HsSystem;
use App\Models\HsUpload;
use App\Models\HsVersion;
use App\Pm\Emitter;
use App\Pm\Plan\PlanWriter;
use App\Pm\PmOrchestrator;
use App\Pm\Requirements\RequirementsStore;
use App\Pm\Research\Budget;
use App\Pm\Research\ResearchEngine;
use App\Pm\UsageMeter;
use App\Proto\ProtoOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * 工作台后端（AI 产品经理）：/systems/{id}/pm/**、/systems/{id}/plans/**、/systems/{id}/uploads。
 * 全部按 company_id 隔离，限企业管理员。
 */
class PmController extends Controller
{
    public function __construct(
        private readonly PmOrchestrator $pm,
        private readonly RequirementsStore $requirements,
        private readonly ResearchEngine $research,
        private readonly PlanWriter $plans,
        private readonly UsageMeter $usage,
    ) {}

    // ------------------------------------------------------------ 会话

    public function start(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate([
            'brief' => ['required', 'string', 'min:4', 'max:20000'],
            'reference_system_apps' => ['array'], 'reference_system_apps.*' => ['integer', 'min:1'],
            'domain' => ['nullable', Rule::in(['safety', 'erp', 'generic'])],
        ]);
        $current = $system->current_pm_session_id ? HsPmSession::query()->find($system->current_pm_session_id) : null;
        if ($current !== null && $current->isBusy()) {
            return response()->json(['code' => 'HS_PM_BUSY', 'message' => 'AI 产品经理正在工作，请等它停下来再重新开始'], 409);
        }
        $s = $this->pm->start($system, $data['brief'], [
            'reference_system_apps' => $data['reference_system_apps'] ?? [],
            'actor_user_id' => $this->userId($request),
            'domain' => $data['domain'] ?? null,
        ]);
        HsAudit::record('admin', 'admin.pm.start', $this->ctx($request, $system), 'ok', $system->slug, ['session_id' => $s->id]);

        return response()->json($this->sessionView($s), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $s = $this->session($system);
        if ($s === null) {
            return response()->json(['session' => null, 'system' => ['id' => $system->id, 'name' => $system->name, 'slug' => $system->slug, 'status' => $system->status, 'description' => $system->description]]);
        }
        $req = $this->requirements->current($s);
        $c = $this->requirements->completeness($req);
        $plan = $system->current_plan_id ? HsPlan::query()->find($system->current_plan_id) : null;

        return response()->json([
            'system' => ['id' => $system->id, 'name' => $system->name, 'slug' => $system->slug, 'status' => $system->status, 'description' => $system->description],
            'session' => $this->sessionView($s),
            'completeness' => $c,
            'pending_questions' => HsQuestion::query()->where('session_id', $s->id)->where('status', 'pending')->count(),
            'last_event_id' => (int) HsEvent::query()->where('session_id', $s->id)->max('id'),
            'plan' => $plan ? ['id' => $plan->id, 'version' => $plan->version, 'status' => $plan->status] : null,
            'prototype' => ($proto = $system->current_prototype_id ? HsPrototype::query()->find($system->current_prototype_id) : null)
                ? ['id' => $proto->id, 'version' => $proto->version, 'status' => $proto->status, 'avg' => ($proto->scores['judge']['avg'] ?? null), 'error' => $proto->error] : null,
            // 第 4 批：最近一次流水线 + 当前交付版本（工作台据此恢复进度条 / 禁用对话）
            'pipeline' => ($run = HsPipelineRun::query()->where('system_id', $system->id)->orderByDesc('id')->first())
                ? ['id' => $run->id, 'version' => $run->version, 'status' => $run->status, 'step' => $run->step, 'message' => ($run->stats ?? [])['message'] ?? null, 'error' => $run->error] : null,
            'current_version' => ($ver = $system->current_version_id ? HsVersion::query()->find($system->current_version_id) : null)
                ? ['id' => $ver->id, 'version' => $ver->version, 'status' => $ver->status] : null,
            'report' => HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->first(['id', 'version']),
        ]);
    }

    public function messages(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $items = HsMessage::query()->where('session_id', $s->id)->orderBy('id')->limit(500)->get()
            ->map(fn (HsMessage $m): array => ['id' => $m->id, 'role' => $m->role, 'kind' => $m->kind, 'content' => $m->content, 'meta' => $m->meta, 'created_at' => $m->created_at?->toIso8601String()]);
        // 问题的最新状态覆盖到消息 meta（已答 / 默认）
        $qs = HsQuestion::query()->where('session_id', $s->id)->get()->keyBy('id');
        $items = $items->map(function (array $m) use ($qs): array {
            if ($m['kind'] === 'question' && isset($m['meta']['question_id']) && $qs->has($m['meta']['question_id'])) {
                $q = $qs[$m['meta']['question_id']];
                $m['meta']['status'] = $q->status;
                $m['meta']['answer'] = $q->answer;
            }

            return $m;
        });

        return response()->json(['items' => $items->values()]);
    }

    public function events(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $after = (int) $request->query('after', 0);
        $items = HsEvent::query()->where('session_id', $s->id)->where('id', '>', $after)->orderBy('id')->limit(300)->get()
            ->map(fn (HsEvent $e): array => ['id' => $e->id, 'type' => $e->type, 'payload' => $e->payload, 'created_at' => $e->created_at?->toIso8601String()]);
        $s->refresh();

        return response()->json(['items' => $items, 'status' => $s->status, 'stats' => $s->statsArray(), 'last_event_id' => $items->isNotEmpty() ? $items->last()['id'] : $after]);
    }

    public function answer(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $data = $request->validate(['question_id' => ['required', 'integer'], 'answer' => ['required', 'string', 'max:4000']]);
        $q = HsQuestion::query()->where('session_id', $s->id)->findOrFail($data['question_id']);
        if ($q->status !== 'pending') {
            return response()->json(['code' => 'HS_QUESTION_CLOSED', 'message' => '这个问题已经回答过了'], 409);
        }
        $this->pm->answer($s, $q, $data['answer']);

        return response()->json(['ok' => true, 'pending' => HsQuestion::query()->where('session_id', $s->id)->where('status', 'pending')->count(), 'status' => $s->fresh()->status]);
    }

    public function message(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $s = $this->session($system) ?? abort(response()->json(['code' => 'HS_PM_NO_SESSION', 'message' => '还没有开始需求挖掘'], 404));
        $data = $request->validate(['text' => ['required', 'string', 'max:20000']]);
        // 原型阶段的对话 = 改原型：基于当前版本出下一版（第 3 批）
        if ($system->status === 'prototyping' && $system->current_prototype_id) {
            $base = HsPrototype::query()->where('system_id', $system->id)->find($system->current_prototype_id);
            $plan = $system->current_plan_id ? HsPlan::query()->find($system->current_plan_id) : null;
            if ($base !== null && $plan !== null && $plan->status === 'approved') {
                if ($base->isBusy()) {
                    app(Emitter::class)->message($s, 'user', 'text', trim($data['text']), ['queued' => true]);

                    return response()->json(['ok' => true, 'queued' => true, 'status' => $s->status, 'message' => '原型还在生成中，这条意见记下了，等这版出来再一起改']);
                }
                $p = app(ProtoOrchestrator::class)->start($system, $s, $plan, $this->userId($request), $data['text'], $base);
                HsAudit::record('admin', 'admin.proto.revise', $this->ctx($request, $system), 'ok', $system->slug, ['prototype_id' => $p->id, 'based_on' => $base->id, 'via' => 'chat']);

                return response()->json(['ok' => true, 'status' => $s->fresh()->status, 'prototype_id' => $p->id]);
            }
        }
        if ($s->isBusy()) {
            // 不打断：先存下来，PM 下一步会读到
            app(Emitter::class)->message($s, 'user', 'text', trim($data['text']));

            return response()->json(['ok' => true, 'queued' => true, 'status' => $s->status]);
        }
        $this->pm->message($s, $data['text']);

        return response()->json(['ok' => true, 'status' => $s->fresh()->status]);
    }

    public function defaults(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        if ($s->isBusy()) {
            return response()->json(['code' => 'HS_PM_BUSY', 'message' => 'AI 产品经理正在工作，稍后再按'], 409);
        }
        $this->pm->defaults($s);

        return response()->json(['ok' => true, 'status' => $s->fresh()->status]);
    }

    public function stop(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $this->pm->stop($s);

        return response()->json(['ok' => true, 'status' => 'stopped']);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        if ($s->isBusy()) {
            return response()->json(['ok' => true, 'status' => $s->status]);
        }
        if (in_array($s->status, ['stopped', 'failed'], true)) {
            $s->status = 'idle';
            $s->finished_at = null;
            $s->last_error = null;
            $s->save();
        }
        $this->pm->dispatch($s);

        return response()->json(['ok' => true, 'status' => $s->fresh()->status]);
    }

    // ------------------------------------------------------------ 研究 / 需求 / 用量

    public function research(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $cards = HsResearchCard::query()->where('session_id', $s->id)->orderBy('id')->get();
        $sourceIds = [];
        foreach ($cards as $c) {
            foreach ((array) $c->findings as $f) {
                foreach ((array) $f['source_ids'] as $sid) {
                    $sourceIds[(int) $sid] = true;
                }
            }
        }
        $sources = $sourceIds === [] ? collect() : HsSource::query()->whereIn('id', array_keys($sourceIds))->get(['id', 'url', 'host', 'title', 'grade', 'length', 'fetched_at'])->keyBy('id');
        $full = (bool) $request->query('full', false);
        $items = $cards->map(function (HsResearchCard $c) use ($full): array {
            $v = $this->research->cardView($c);
            if ($full) {
                $v['questions'] = $c->questions;
                $v['claims'] = $c->findings;
            }

            return $v;
        });

        return response()->json(['cards' => $items, 'sources' => $sources->values(), 'searches' => HsSearchLog::query()->where('session_id', $s->id)->count()]);
    }

    public function searchLog(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $items = HsSearchLog::query()->where('session_id', $s->id)->orderByDesc('id')->limit(300)->get(['id', 'card_id', 'query', 'results', 'scrubbed', 'per_provider', 'created_at']);

        return response()->json(['items' => $items]);
    }

    public function report(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $r = HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        if ($r === null) {
            return response()->json(['report' => null]);
        }

        return response()->json(['report' => ['id' => $r->id, 'version' => $r->version, 'markdown' => $r->markdown, 'data' => $r->data, 'selections' => $r->selections, 'review' => $r->review, 'created_at' => $r->created_at?->toIso8601String()]]);
    }

    public function reportSelect(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $data = $request->validate(['adopt_ids' => ['array'], 'adopt_ids.*' => ['string', 'max:16'], 'reject_ids' => ['array'], 'reject_ids.*' => ['string', 'max:16']]);
        $r = HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->firstOrFail();
        $r->selections = ['adopt_ids' => array_values($data['adopt_ids'] ?? []), 'reject_ids' => array_values($data['reject_ids'] ?? [])];
        $r->save();
        app(Emitter::class)->message($s, 'user', 'text', '我勾选了研究报告的建议：采纳 '.count($r->selections['adopt_ids']).' 条，不要 '.count($r->selections['reject_ids']).' 条。', ['report_selection' => $r->selections]);

        return response()->json(['ok' => true, 'selections' => $r->selections]);
    }

    public function requirements(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        $req = $this->requirements->current($s);
        $c = $this->requirements->completeness($req);
        $history = HsRequirement::query()->where('session_id', $s->id)->orderBy('version')->get(['version', 'completeness', 'created_at']);

        return response()->json(['version' => $req->version, 'items' => $req->items, 'checklist' => $req->checklist, 'completeness' => $c, 'target' => RequirementsStore::TARGET, 'history' => $history, 'questions' => HsQuestion::query()->where('session_id', $s->id)->orderBy('id')->get()]);
    }

    public function usage(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);

        return response()->json($this->usage->forSession($s));
    }

    // ------------------------------------------------------------ 计划书

    public function requestPlan(Request $request, int $id): JsonResponse
    {
        $s = $this->requireSession($request, $id);
        if ($s->isBusy()) {
            return response()->json(['code' => 'HS_PM_BUSY', 'message' => 'AI 产品经理正在工作'], 409);
        }
        $this->pm->requestPlan($s);

        return response()->json(['ok' => true, 'status' => $s->fresh()->status]);
    }

    public function plans(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);
        $items = HsPlan::query()->where('system_id', $system->id)->orderByDesc('version')->get()
            ->map(fn (HsPlan $p): array => ['id' => $p->id, 'version' => $p->version, 'status' => $p->status, 'issues' => count((array) (($p->review ?? [])['issues'] ?? [])), 'conflicts' => count((array) ($p->conflicts ?? [])), 'approved_at' => $p->approved_at?->toIso8601String(), 'created_at' => $p->created_at?->toIso8601String()]);

        return response()->json(['items' => $items, 'current_plan_id' => $system->current_plan_id]);
    }

    public function plan(Request $request, int $id, int $planId): JsonResponse
    {
        $system = $this->find($request, $id);
        $p = HsPlan::query()->where('system_id', $system->id)->findOrFail($planId);

        return response()->json(['plan' => ['id' => $p->id, 'version' => $p->version, 'status' => $p->status, 'markdown' => $p->markdown, 'data' => $p->data, 'review' => $p->review, 'conflicts' => $p->conflicts, 'approved_by' => $p->approved_by, 'approved_at' => $p->approved_at?->toIso8601String(), 'created_at' => $p->created_at?->toIso8601String()]]);
    }

    public function editPlan(Request $request, int $id, int $planId): JsonResponse
    {
        $system = $this->find($request, $id);
        $s = $this->session($system) ?? abort(404);
        $p = HsPlan::query()->where('system_id', $system->id)->findOrFail($planId);
        $data = $request->validate(['markdown' => ['required', 'string', 'min:20', 'max:300000']]);
        if ($p->status === 'approved') {
            return response()->json(['code' => 'HS_PLAN_APPROVED', 'message' => '已批准的计划书不能直接改，请新开一轮'], 409);
        }
        try {
            $new = $this->plans->sync($s, $p, $data['markdown'], $this->userId($request));
        } catch (Throwable $e) {
            return response()->json(['code' => 'HS_PLAN_SYNC_FAILED', 'message' => mb_substr($e->getMessage(), 0, 300)], 502);
        }
        HsAudit::record('admin', 'admin.plan.edit', $this->ctx($request, $system), 'ok', $system->slug, ['plan_id' => $new->id, 'conflicts' => count((array) $new->conflicts)]);

        return response()->json(['plan' => ['id' => $new->id, 'version' => $new->version, 'status' => $new->status, 'markdown' => $new->markdown, 'data' => $new->data, 'conflicts' => $new->conflicts]]);
    }

    public function approvePlan(Request $request, int $id, int $planId): JsonResponse
    {
        $system = $this->find($request, $id);
        $p = HsPlan::query()->where('system_id', $system->id)->findOrFail($planId);
        if (! in_array($p->status, ['draft', 'reviewed'], true)) {
            return response()->json(['code' => 'HS_PLAN_STATE', 'message' => "当前状态 {$p->status} 不能批准"], 409);
        }
        if ($p->conflicts && count((array) $p->conflicts) > 0 && ! $request->boolean('force')) {
            return response()->json(['code' => 'HS_PLAN_CONFLICTS', 'message' => '计划书还有未处理的冲突，确认后带 force=1 再批准', 'conflicts' => $p->conflicts], 409);
        }
        $this->pm->approve($p, $this->userId($request));
        HsAudit::record('admin', 'admin.plan.approve', $this->ctx($request, $system), 'ok', $system->slug, ['plan_id' => $p->id, 'version' => $p->version]);

        return response()->json(['ok' => true, 'plan' => ['id' => $p->id, 'version' => $p->version, 'status' => 'approved']]);
    }

    // ------------------------------------------------------------ 上传材料

    public function uploads(Request $request, int $id): JsonResponse
    {
        $system = $this->find($request, $id);

        return response()->json(['items' => HsUpload::query()->where('system_id', $system->id)->orderBy('id')->get(['id', 'filename', 'mime', 'size', 'kind', 'created_at'])]);
    }

    /** 前端已把 docx / pdf 解析成文本；图片以 data URL 送来，这里用多模态模型读成文字。 */
    public function upload(Request $request, int $id, LlmGateway $llm): JsonResponse
    {
        $system = $this->find($request, $id);
        $data = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'mime' => ['nullable', 'string', 'max:100'],
            'size' => ['nullable', 'integer', 'min:0'],
            'text' => ['nullable', 'string', 'max:2000000'],
            'image' => ['nullable', 'string', 'max:12000000', 'regex:#^data:image/(png|jpeg|jpg|webp|gif);base64,#'],
        ]);
        $kind = ! empty($data['image']) ? 'image' : 'doc';
        $text = (string) ($data['text'] ?? '');
        // 数量 / 频率上限（审计 Z-050）：每张图同步调一次多模态模型并占住一个 fpm 进程（池超时 600 秒），不限就能被反复刷
        $max = max(1, (int) config('hardsys.uploads.max_per_system', 200));
        if (HsUpload::query()->where('system_id', $system->id)->count() >= $max) {
            return response()->json(['code' => 'HS_UPLOAD_LIMIT', 'message' => "这套系统的需求材料已达上限（{$max} 个），先删掉不用的再传"], 422);
        }
        if ($kind === 'image') {
            $perMinute = max(1, (int) config('hardsys.uploads.images_per_minute', 6));
            if (RateLimiter::tooManyAttempts('hs:upload-image:'.$system->id, $perMinute)) {
                return response()->json(['code' => 'HS_UPLOAD_TOO_FAST', 'message' => '图片上传太频繁，请稍后再试'], 429);
            }
            RateLimiter::hit('hs:upload-image:'.$system->id, 60);
            try {
                $resp = $llm->chat('read_material', ChatRequest::of([
                    ChatMessage::system('你是需求分析师。把这张图（需求文档 / 流程图 / 表单截图 / 手绘草图）里的信息完整转写成结构化中文文字：标题、字段、流程步骤、角色、备注。不要省略，不要臆测看不清的内容（标注「不清」）。'),
                    ChatMessage::userWithImages('文件名：'.$data['filename'], [$data['image']]),
                    // 带上企业 / 用户：这次调用要记进企业 AI 额度账本，并过模型出口的兜底判额（原来没带，等于不记账也不判额）
                ]), 'primary', ['purpose' => 'research', 'system_id' => $system->id, 'step' => 'read_image', 'company_id' => (int) $system->company_id, 'user_id' => $this->userId($request)]);
                $text = $resp->content;
            } catch (QuotaDenied $e) {
                return response()->json($e->toResponse(), $e->status);
            } catch (Throwable $e) {
                return response()->json(['code' => 'HS_READ_IMAGE_FAILED', 'message' => mb_substr($e->getMessage(), 0, 300)], 502);
            }
        }
        if (trim($text) === '') {
            return response()->json(['code' => 'HS_UPLOAD_EMPTY', 'message' => '没有解析出文字'], 422);
        }
        $u = HsUpload::query()->create(['system_id' => $system->id, 'filename' => $data['filename'], 'mime' => $data['mime'] ?? null, 'size' => (int) ($data['size'] ?? 0), 'kind' => $kind, 'text' => mb_substr($text, 0, 1_500_000)]);

        return response()->json(['id' => $u->id, 'filename' => $u->filename, 'kind' => $u->kind, 'chars' => mb_strlen((string) $u->text)], 201);
    }

    public function deleteUpload(Request $request, int $id, int $uploadId): JsonResponse
    {
        $system = $this->find($request, $id);
        HsUpload::query()->where('system_id', $system->id)->whereKey($uploadId)->delete();

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------ helpers

    private function find(Request $request, int $id): HsSystem
    {
        return HsSystem::query()->where('company_id', (int) $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function session(HsSystem $system): ?HsPmSession
    {
        return $system->current_pm_session_id ? HsPmSession::query()->find($system->current_pm_session_id) : null;
    }

    private function requireSession(Request $request, int $id): HsPmSession
    {
        $s = $this->session($this->find($request, $id));
        if ($s === null) {
            abort(response()->json(['code' => 'HS_PM_NO_SESSION', 'message' => '还没有开始需求挖掘'], 404));
        }

        return $s;
    }

    /** @return array<string, mixed> */
    private function sessionView(HsPmSession $s): array
    {
        return [
            'id' => $s->id, 'status' => $s->status, 'phase' => $s->phase, 'brief' => $s->brief, 'domain' => $s->domain,
            'stats' => $s->statsArray(), 'budget' => Budget::of($s), 'loop_count' => $s->loop_count,
            'started_at' => $s->started_at?->toIso8601String(), 'finished_at' => $s->finished_at?->toIso8601String(), 'last_error' => $s->last_error,
            'context' => ['reference_system_apps' => ($s->context ?? [])['reference_system_apps'] ?? []],
        ];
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
