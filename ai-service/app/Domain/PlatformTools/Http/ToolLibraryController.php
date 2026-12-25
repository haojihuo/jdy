<?php

namespace App\Domain\PlatformTools\Http;

use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\Http\PlatformAdminGate;
use App\Domain\PlatformTools\BindRuleAdminService;
use App\Domain\PlatformTools\ToolTemplateAdminService;
use App\Http\Controllers\Controller;
use App\Models\AiToolBindRule;
use App\Models\AiToolTemplate;
use App\Tools\Templates\TemplateRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台后台 Y4（契约 24；A4 C8）：sys-ai-tools（小工具模板库 + 自动绑定规则 + 命中预览）。
 * 前缀 /api/v1/ai/platform-content/{tool-templates, bind-rules}（网关 ai-generator/platform-content*）。
 *
 * 写操作都影响全体企业（A4 §2.4 D 类发布按 L2）：必须带 reason（≤500）+ confirm=true，记审计（jdy-log-client，level 2）。
 */
class ToolLibraryController extends Controller
{
    use PlatformAdminGate;

    public function __construct(
        private readonly ToolTemplateAdminService $templates,
        private readonly BindRuleAdminService $rules,
    ) {}

    // ---------- 模板 ----------

    public function templates(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => $this->templates->listing());
    }

    public function showTemplate(Request $request, string $key): JsonResponse
    {
        return $this->guard($request, fn () => $this->templates->show($key));
    }

    public function validateTemplate(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $errors = $this->templates->definitionErrors($request->input('definition'));

            return ['ok' => $errors === [], 'errors' => $errors];
        });
    }

    public function createTemplate(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $reason = $this->l2($request, \App\Extensions\Wording::of('小工具模板对所有企业可见'));
            [$tpl] = $this->templates->create($this->templateBody($request), $this->actorId($request), $this->actorName($request), $reason);
            $this->auditTemplate($request, 'ai.tool_template.create', $tpl, $reason, null);

            return $this->templates->show($tpl->key);
        }, 201);
    }

    public function reviseTemplate(Request $request, string $key): JsonResponse
    {
        return $this->guard($request, function () use ($request, $key) {
            $reason = $this->l2($request, \App\Extensions\Wording::of('小工具模板对所有企业可见'));
            [$tpl, $before] = $this->templates->revise($key, $this->templateBody($request), $this->actorId($request), $this->actorName($request), $reason);
            $this->auditTemplate($request, 'ai.tool_template.revise', $tpl, $reason, $before);

            return $this->templates->show($tpl->key);
        });
    }

    public function retireTemplate(Request $request, string $key): JsonResponse
    {
        return $this->guard($request, function () use ($request, $key) {
            $reason = $this->l2($request, \App\Extensions\Wording::of('下架后所有企业都不能再从这个模板创建工具'));
            [$tpl, $before] = $this->templates->setStatus($key, TemplateRegistry::STATUS_RETIRED, $this->actorId($request), $this->actorName($request), $reason);
            $this->auditTemplate($request, 'ai.tool_template.retire', $tpl, $reason, $before);

            return $this->templates->show($tpl->key);
        });
    }

    public function restoreTemplate(Request $request, string $key): JsonResponse
    {
        return $this->guard($request, function () use ($request, $key) {
            $reason = $this->l2($request, \App\Extensions\Wording::of('重新上架后所有企业都能从这个模板创建工具'));
            [$tpl, $before] = $this->templates->setStatus($key, TemplateRegistry::STATUS_ACTIVE, $this->actorId($request), $this->actorName($request), $reason);
            $this->auditTemplate($request, 'ai.tool_template.restore', $tpl, $reason, $before);

            return $this->templates->show($tpl->key);
        });
    }

    public function resetTemplate(Request $request, string $key): JsonResponse
    {
        return $this->guard($request, function () use ($request, $key) {
            $reason = $this->l2($request, '恢复内置版会覆盖平台改版的内容');
            [$tpl, $before] = $this->templates->resetBuiltin($key, $this->actorId($request), $this->actorName($request), $reason);
            $this->auditTemplate($request, 'ai.tool_template.reset_builtin', $tpl, $reason, $before);

            return $this->templates->show($tpl->key);
        });
    }

    // ---------- 自动绑定规则 ----------

    public function rules(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => $this->rules->listing());
    }

    public function createRule(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $reason = $this->l2($request, '自动绑定规则对所有企业的 AI 生成生效');
            $rule = $this->rules->create($this->ruleBody($request), $this->actorId($request));
            $this->auditRule($request, 'ai.tool_bind_rule.create', $rule, $reason, null, $this->rules->digest($rule));

            return $this->rules->present($rule);
        }, 201);
    }

    public function updateRule(Request $request, int $rule): JsonResponse
    {
        return $this->guard($request, function () use ($request, $rule) {
            $reason = $this->l2($request, '自动绑定规则对所有企业的 AI 生成生效');
            [$r, $before] = $this->rules->update($this->rules->find($rule), $this->ruleBody($request), $this->actorId($request));
            $this->auditRule($request, 'ai.tool_bind_rule.update', $r, $reason, $before, $this->rules->digest($r));

            return $this->rules->present($r);
        });
    }

    public function deleteRule(Request $request, int $rule): JsonResponse
    {
        return $this->guard($request, function () use ($request, $rule) {
            $reason = $this->l2($request, '自动绑定规则对所有企业的 AI 生成生效');
            $r = $this->rules->find($rule);
            $before = $this->rules->digest($r);
            $this->rules->delete($r);
            $this->auditRule($request, 'ai.tool_bind_rule.delete', $r, $reason, $before, null);

            return ['deleted' => true, 'remaining' => AiToolBindRule::query()->count()];
        });
    }

    public function previewRule(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => $this->rules->preview((string) $request->input('form_name', '')));
    }

    // ---------- 公共 ----------

    /** L2：原因 + 二次确认 */
    private function l2(Request $request, string $why): string
    {
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ContentException(422, 'REASON_REQUIRED', $why.'，修改必须写明原因（不超过 500 字）。');
        }
        if ($request->input('confirm') !== true) {
            throw new ContentException(422, 'CONFIRM_REQUIRED', '这是影响全平台的修改（L2），请在确认弹窗里确认后再提交。');
        }

        return $reason;
    }

    /** @return array<string, mixed> */
    private function templateBody(Request $request): array
    {
        return $request->only(['key', 'name', 'description', 'icon', 'category', 'level', 'scenes', 'sort_order', 'definition', 'note']);
    }

    /** @return array<string, mixed> */
    private function ruleBody(Request $request): array
    {
        return $request->only(['keywords', 'template_key', 'field_types', 'priority', 'is_active', 'note']);
    }

    /** @param array<string, mixed>|null $before */
    private function auditTemplate(Request $request, string $action, AiToolTemplate $tpl, string $reason, ?array $before): void
    {
        TemplateRegistry::bump();
        ContentAudit::record($request, $action, [
            'target_type' => 'ai_tool_template',
            'target_id' => $tpl->key,
            'target_name' => mb_substr((string) $tpl->name, 0, 100),
            'reason' => mb_substr($reason, 0, 200),
            'level' => 2,
            'diff' => array_filter(['before' => $before, 'after' => $this->templates->digest($tpl)]),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function auditRule(Request $request, string $action, AiToolBindRule $rule, string $reason, ?array $before, ?array $after): void
    {
        ContentAudit::record($request, $action, [
            'target_type' => 'ai_tool_bind_rule',
            'target_id' => (string) $rule->id,
            'target_name' => mb_substr(implode('、', (array) $rule->keywords).' → '.$rule->template_key, 0, 100),
            'reason' => mb_substr($reason, 0, 200),
            'level' => 2,
            'diff' => array_filter(['before' => $before, 'after' => $after]),
        ]);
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
