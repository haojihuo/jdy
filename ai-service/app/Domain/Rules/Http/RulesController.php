<?php

namespace App\Domain\Rules\Http;

use App\Acl\AclService;
use App\Domain\Rules\GenerationRule;
use App\Domain\Rules\RuleService;
use App\Domain\Rules\RuleTemplates;
use App\Domain\Rules\RuleTypes;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 生成规则（契约 17 · A7）。
 *
 * 企业端：GET rules（本企业规则 + 平台规则条数，平台规则的内容不返回）、templates、batch；写操作要求 AI 管理员。
 * 平台端：platform-rules，只认平台企业超管（ACL 关着时——仅 phpunit——认 X-Platform-Company: 1）。
 */
class RulesController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(private readonly RuleService $rules) {}

    public function index(Request $request): JsonResponse
    {
        $view = $this->rules->companyView($this->companyId($request));

        return response()->json(['data' => $view + [
            'can_manage' => ! (bool) config('atomic.acl_enabled', true)
                || AclService::allows((string) $request->attributes->get('ai_role', AclService::ROLE_NONE), 'experts'),
            'types' => RuleTypes::all(),
            'stages' => RuleTypes::STAGES,
            'limit' => RuleService::MAX_COMPANY_RULES,
        ]]);
    }

    public function templates(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'groups' => RuleTemplates::groups(),
            'items' => $this->rules->templatesFor($this->companyId($request)),
        ]]);
    }

    /** 从模板一次加多条；已经有的跳过，重复点不会多加 */
    public function batch(Request $request): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以设置生成规则。');
        $data = $request->validate([
            'codes' => ['required', 'array', 'min:1', 'max:100'],
            'codes.*' => ['required', 'string', 'max:64'],
        ], ['codes.required' => '请先选择要添加的规则。', 'codes.min' => '请先选择要添加的规则。', 'codes.max' => '一次最多添加 100 条，请分几次添加。']);

        return $this->guard(fn () => response()->json(['data' => $this->rules->addTemplates($this->companyId($request), array_values($data['codes']), $this->userId($request))]));
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以设置生成规则。');
        $input = $this->input($request);

        return $this->guard(fn () => response()->json(['data' => RuleService::companyRuleView($this->rules->create($this->companyId($request), $input, $this->userId($request)))], 201));
    }

    public function update(Request $request, int $rule): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以设置生成规则。');
        $model = $this->companyRule($request, $rule);
        if ($model === null) {
            return $this->notFound();
        }
        $input = $this->input($request, true);

        return $this->guard(fn () => response()->json(['data' => RuleService::companyRuleView($this->rules->update($model, $input, $this->userId($request)))]));
    }

    public function destroy(Request $request, int $rule): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以设置生成规则。');
        $model = $this->companyRule($request, $rule);
        if ($model === null) {
            return $this->notFound();
        }
        $this->rules->delete($model);

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** 企业开 / 关一条平台规则 */
    public function switch(Request $request, int $rule): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以设置生成规则。');
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $model = GenerationRule::query()->whereNull('company_id')->where('enabled', true)->whereKey($rule)->first();
        if ($model === null) {
            return $this->notFound();
        }
        $companyId = $this->companyId($request);

        return $this->guard(function () use ($companyId, $model, $data, $request): JsonResponse {
            $this->rules->switchPlatformRule($companyId, $model, (bool) $data['enabled'], $this->userId($request));

            return response()->json(['data' => $this->rules->companyView($companyId)]);
        });
    }

    public function platformIndex(Request $request): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->platformForbidden();
        }

        return response()->json(['data' => [
            'rules' => $this->rules->platformList(),
            'types' => RuleTypes::all(),
            'stages' => RuleTypes::STAGES,
            'templates' => RuleTypes::templates(),
            'limit' => RuleService::MAX_PLATFORM_RULES,
        ]]);
    }

    public function platformStore(Request $request): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->platformForbidden();
        }
        $input = $this->input($request, false, true);

        return $this->guard(fn () => response()->json(['data' => $this->rules->create(null, $input, $this->userId($request))->toRule()], 201));
    }

    public function platformUpdate(Request $request, int $rule): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->platformForbidden();
        }
        $model = GenerationRule::query()->whereNull('company_id')->whereKey($rule)->first();
        if ($model === null) {
            return $this->notFound();
        }
        $input = $this->input($request, true, true);

        return $this->guard(fn () => response()->json(['data' => $this->rules->update($model, $input, $this->userId($request))->toRule()]));
    }

    public function platformDestroy(Request $request, int $rule): JsonResponse
    {
        if (! $this->isPlatformAdmin($request)) {
            return $this->platformForbidden();
        }
        $model = GenerationRule::query()->whereNull('company_id')->whereKey($rule)->first();
        if ($model === null) {
            return $this->notFound();
        }
        $this->rules->delete($model);

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request, bool $partial = false, bool $platform = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $rules = [
            'type' => [$req, 'string', 'max:32'],
            'title' => [$req, 'string', 'max:100'],
            'content' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'params' => ['sometimes', 'nullable', 'array'],
            'stages' => ['sometimes', 'nullable', 'array', 'max:10'],
            'stages.*' => ['string', 'max:32'],
            'enabled' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
        if ($platform) {
            $rules['mandatory'] = ['sometimes', 'boolean'];
        }
        $data = $request->validate($rules);
        if (! $platform) {
            unset($data['mandatory']);
        }

        return $data;
    }

    private function companyRule(Request $request, int $id): ?GenerationRule
    {
        return GenerationRule::query()->where('company_id', $this->companyId($request))->whereKey($id)->first();
    }

    private function isPlatformAdmin(Request $request): bool
    {
        if (! (bool) config('atomic.acl_enabled', true)) {
            return $this->isPlatformCompany($request);
        }

        return (bool) $request->attributes->get('ai_is_platform', false)
            && $request->attributes->get('ai_permission_level') === 'super_admin';
    }

    /** @param callable(): JsonResponse $fn */
    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => 'AI_RULE_INVALID', 'message' => $e->getMessage()], 422);
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => '没有这条规则。'], 404);
    }

    private function platformForbidden(): JsonResponse
    {
        return response()->json(['code' => 'AI_FORBIDDEN', 'message' => '只有平台管理员可以设置平台级生成规则。'], 403);
    }
}
