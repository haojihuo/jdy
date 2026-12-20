<?php

namespace App\Domain\PlatformContent\Http;

use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\PromptContentService;
use App\Domain\PlatformContent\PromptSlots;
use App\Domain\PlatformContent\PromptTrialRunner;
use App\Http\Controllers\Controller;
use App\Models\AiPromptChange;
use App\Models\AiPromptTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 平台后台 X4：sys-ai-prompts（提示词库）。路由 routes/platform_content.php，前缀 /api/v1/ai/platform-content/prompts。
 *
 * 双审接口按通用双审组件的同形约定（product/admin-handoff/X4-双审组件.md）：
 *   GET changes、POST changes/{id}/approve|reject|withdraw；提交 = POST {slot}/versions/{id}/publish。
 * 每个写操作记审计（jdy-log-client，module=ai_content）。
 */
class PromptsController extends Controller
{
    use PlatformAdminGate;

    public const TRIAL_PER_MINUTE = 6;

    public function __construct(
        private readonly PromptContentService $prompts,
        private readonly PromptTrialRunner $trial,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => ['slots' => $this->prompts->overview($this->actorId($request))]);
    }

    public function show(Request $request, string $slot): JsonResponse
    {
        return $this->guard($request, fn () => $this->prompts->detail($slot, $this->actorId($request)));
    }

    /** 灰度命中预览：这家企业现在拿到的是哪个版本 */
    public function effective(Request $request, string $slot): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot) {
            $data = $request->validate(['company_id' => ['required', 'integer', 'min:1']]);

            return $this->prompts->effectiveFor($slot, (int) $data['company_id']);
        });
    }

    public function store(Request $request, string $slot): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot) {
            $input = $this->templateInput($request, false);
            if (isset($input['from_version'])) {
                $from = $this->prompts->findVersion($slot, (int) $input['from_version']);
                $input += [
                    'system_prompt' => $from->system_prompt, 'user_prompt_tpl' => $from->user_prompt_tpl,
                    'json_schema' => $from->json_schema, 'model' => $from->model, 'use_reasoner' => $from->use_reasoner,
                ];
            }
            unset($input['from_version']);
            $t = $this->prompts->createDraft($slot, $input, $this->actorId($request));
            ContentAudit::record($request, 'ai.prompt.draft_create', $this->target($t) + ['diff' => ['after' => $this->digest($t)]]);

            return ['version' => $this->versionOf($slot, $t)];
        }, 201);
    }

    public function update(Request $request, string $slot, int $version): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot, $version) {
            $t = $this->prompts->findVersion($slot, $version);
            $before = $this->digest($t);
            $t = $this->prompts->updateDraft($slot, $t, $this->templateInput($request, true), $this->actorId($request));
            ContentAudit::record($request, 'ai.prompt.draft_update', $this->target($t) + ['diff' => ['before' => $before, 'after' => $this->digest($t)]]);

            return ['version' => $this->versionOf($slot, $t)];
        });
    }

    public function destroy(Request $request, string $slot, int $version): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot, $version) {
            $t = $this->prompts->findVersion($slot, $version);
            $digest = $this->digest($t);
            $this->prompts->deleteDraft($t);
            ContentAudit::record($request, 'ai.prompt.draft_delete', $this->target($t) + ['diff' => ['before' => $digest]]);

            return ['deleted' => true];
        });
    }

    /** 试跑：version_id 为空 = 内置版 */
    public function tryRun(Request $request, string $slot): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot) {
            $data = $request->validate([
                'version_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'vars' => ['sometimes', 'array'],
                'vars.*' => ['nullable', 'string', 'max:20000'],
                'user' => ['sometimes', 'nullable', 'string', 'max:40000'],
                'max_tokens' => ['sometimes', 'integer', 'min:256', 'max:'.PromptTrialRunner::MAX_OUTPUT_TOKENS],
            ]);
            $key = 'ai_prompt_trial:'.$this->actorId($request);
            if (RateLimiter::tooManyAttempts($key, self::TRIAL_PER_MINUTE)) {
                throw new ContentException(429, 'AI_RATE_LIMITED', '试跑太频繁了，请 '.RateLimiter::availableIn($key).' 秒后再试。');
            }
            RateLimiter::hit($key, 60);
            $version = isset($data['version_id']) ? $this->prompts->findVersion($slot, (int) $data['version_id']) : null;

            $result = $this->trial->run(
                $slot,
                $version,
                (array) ($data['vars'] ?? []),
                $data['user'] ?? null,
                (int) $request->headers->get('X-Company-Id', 0),
                $this->actorId($request),
                (int) ($data['max_tokens'] ?? 2048),
            );
            ContentAudit::record($request, 'ai.prompt.trial_run', [
                'level' => 2, 'target_type' => 'ai_prompt', 'target_id' => $slot.($version ? '#v'.$version->version : '#builtin'),
                'diff' => ['after' => ['model' => $result['model'], 'total_tokens' => $result['usage']['total_tokens'], 'points' => $result['points']]],
            ]);

            return $result;
        });
    }

    /** 提交「设为生效」双审单。company_ids 为空 / 不传 = 全量；给了 = 灰度名单 */
    public function publish(Request $request, string $slot, int $version): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot, $version) {
            $data = $request->validate([
                'company_ids' => ['sometimes', 'nullable', 'array'],
                'note' => ['required', 'string', 'max:500'],
            ]);
            if (trim($data['note']) === '') {
                throw new ContentException(422, 'NOTE_REQUIRED', '请写明这次设为生效的原因（复核人据此判断）。');
            }
            $t = $this->prompts->findVersion($slot, $version);
            $change = $this->prompts->submit($slot, $t, $data['company_ids'] ?? null, $data['note'], $this->actorId($request), $this->actorName($request));
            ContentAudit::record($request, 'ai.prompt.change_submit', $this->target($t) + [
                'approval_id' => (string) $change->id, 'reason' => mb_substr($data['note'], 0, 200),
                'diff' => ['after' => ['version' => $t->version, 'company_ids' => $change->company_ids]],
            ]);

            return $this->prompts->present($change, $this->actorId($request));
        }, 201);
    }

    /** 一键回滚到内置版（scope=all）或只停灰度（scope=gray）：立即生效，必须写原因 */
    public function rollback(Request $request, string $slot): JsonResponse
    {
        return $this->guard($request, function () use ($request, $slot) {
            $data = $request->validate([
                'scope' => ['sometimes', 'string', 'in:all,gray'],
                'reason' => ['required', 'string', 'max:500'],
            ]);
            if (trim($data['reason']) === '') {
                throw new ContentException(422, 'REASON_REQUIRED', '回滚必须写明原因。');
            }
            $scope = $data['scope'] ?? 'all';
            $versions = $this->prompts->rollback($slot, $scope);
            ContentAudit::record($request, $scope === 'all' ? 'ai.prompt.rollback_builtin' : 'ai.prompt.stop_gray', [
                'target_type' => 'ai_prompt', 'target_id' => $slot, 'reason' => mb_substr($data['reason'], 0, 200),
                'diff' => ['before' => ['active_versions' => $versions], 'after' => ['source' => $scope === 'all' ? 'builtin' : 'full_only']],
            ]);

            return ['deactivated_versions' => $versions] + $this->prompts->detail($slot, $this->actorId($request));
        });
    }

    // ---------- 通用双审同形接口 ----------

    public function changes(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $data = $request->validate([
                'status' => ['sometimes', 'string', 'in:pending,history,all'],
                'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
                'subject_id' => ['sometimes', 'nullable', 'string', 'max:48'],
            ]);
            $slot = isset($data['subject_id']) && PromptSlots::exists((string) $data['subject_id']) ? (string) $data['subject_id'] : null;

            return $this->prompts->changes($data['status'] ?? 'all', (int) ($data['limit'] ?? 50), $this->actorId($request), $slot);
        });
    }

    public function approve(Request $request, int $change): JsonResponse
    {
        return $this->guard($request, function () use ($request, $change) {
            $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']]);
            $c = $this->prompts->approve($change, $this->actorId($request), $this->actorName($request), $data['note'] ?? null);
            $this->auditChange($request, $c, 'ai.prompt.change_approve', $data['note'] ?? null);

            return $this->prompts->present($c, $this->actorId($request));
        });
    }

    public function reject(Request $request, int $change): JsonResponse
    {
        return $this->guard($request, function () use ($request, $change) {
            $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
            $c = $this->prompts->reject($change, $this->actorId($request), $this->actorName($request), $data['reason'] ?? null);
            $this->auditChange($request, $c, 'ai.prompt.change_reject', $data['reason'] ?? null);

            return $this->prompts->present($c, $this->actorId($request));
        });
    }

    public function withdraw(Request $request, int $change): JsonResponse
    {
        return $this->guard($request, function () use ($request, $change) {
            $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
            $c = $this->prompts->withdraw($change, $this->actorId($request), $this->actorName($request), $data['reason'] ?? null);
            $this->auditChange($request, $c, 'ai.prompt.change_withdraw', $data['reason'] ?? null);

            return $this->prompts->present($c, $this->actorId($request));
        });
    }

    // ---------- 内部 ----------

    private function auditChange(Request $request, AiPromptChange $c, string $action, ?string $reason): void
    {
        $t = AiPromptTemplate::query()->whereKey($c->template_id)->first();
        ContentAudit::record($request, $action, [
            'target_type' => 'ai_prompt', 'target_id' => $c->slot.($t ? '#v'.$t->version : ''),
            'approval_id' => (string) $c->id, 'reason' => $reason !== null ? mb_substr($reason, 0, 200) : null,
            'diff' => ['after' => ['status' => $c->status, 'version' => $t?->version, 'company_ids' => $c->company_ids, 'requested_by' => $c->requested_by]],
        ]);
    }

    /** @return array<string, mixed> */
    private function templateInput(Request $request, bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:128'],
            'system_prompt' => ['sometimes', 'nullable', 'string', 'max:'.PromptContentService::MAX_TEXT * 4],
            'user_prompt_tpl' => ['sometimes', 'nullable', 'string', 'max:'.PromptContentService::MAX_TEXT * 4],
            'json_schema' => ['sometimes', 'nullable', 'array'],
            'model' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'use_reasoner' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'from_version' => ['sometimes', 'integer', 'min:1'],
        ]);
    }

    /** @return array<string, mixed> */
    private function versionOf(string $slot, AiPromptTemplate $t): array
    {
        $detail = $this->prompts->detail($slot, 0);
        foreach ($detail['versions'] as $v) {
            if ($v['id'] === $t->id) {
                return $v;
            }
        }

        return ['id' => $t->id, 'version' => $t->version];
    }

    /** @return array<string, mixed> */
    private function target(AiPromptTemplate $t): array
    {
        $slot = $t->stage->value.((string) $t->variant !== '' ? '.'.$t->variant : '');

        return ['target_type' => 'ai_prompt', 'target_id' => $slot.'#v'.$t->version, 'target_name' => mb_substr((string) $t->name, 0, 100)];
    }

    /** 审计只记摘要：字数 + 哈希，不记正文 @return array<string, mixed> */
    private function digest(AiPromptTemplate $t): array
    {
        return [
            'version' => $t->version,
            'name' => $t->name,
            'system_chars' => mb_strlen((string) $t->system_prompt),
            'system_sha1' => substr(sha1((string) $t->system_prompt), 0, 12),
            'user_chars' => mb_strlen((string) $t->user_prompt_tpl),
            'user_sha1' => substr(sha1((string) $t->user_prompt_tpl), 0, 12),
            'model' => $t->model,
            'use_reasoner' => (bool) $t->use_reasoner,
            'has_schema' => $t->json_schema !== null,
        ];
    }

    /** @param callable(): mixed $fn */
    private function guard(Request $request, callable $fn, int $status = 200): JsonResponse
    {
        try {
            $this->assertPlatformAdmin($request);

            return response()->json(['data' => $fn()], $status);
        } catch (ContentException $e) {
            return $e->toResponse();
        }
    }
}
