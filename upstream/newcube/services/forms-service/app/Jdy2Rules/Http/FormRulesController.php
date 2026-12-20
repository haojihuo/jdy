<?php

namespace App\Jdy2Rules\Http;

use App\Jdy2\ColumnAccess;
use App\Jdy2Rules\FormRuleEngine;
use App\Jdy2Rules\RuleConfigValidator;
use App\Jdy2Rules\RuleRepository;
use App\Jdy2Rules\RuleSchema;
use App\Jdy2Rules\RuleViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * jdy2 overlay（第四波 Z2）：规则配置接口（forms-service 内部，只由网关 Jdy2FormRulesController 转发；
 * 设计权限、跨企业由网关判，企业由 X-Company-Id 决定租户库，别家企业的数据根本不在这个库里）。
 *
 *   GET    /api/v1/forms/rules?system_id&column_id                 规则列表 + 可选字段（最新定义的主表字段）
 *   GET    /api/v1/forms/rules/source-fields?system_id&column_id&field=   选择数据字段指向的表单的字段（关联前置用）
 *   POST   /api/v1/forms/rules                                     新增 {system_id, column_id, type, name, config, message, enabled, apply_on}
 *   PATCH  /api/v1/forms/rules/{id}                                修改（同上，没给的键沿用）
 *   DELETE /api/v1/forms/rules/{id}?system_id&column_id
 *   PUT    /api/v1/forms/rules/order                               {system_id, column_id, ids: [...]}
 *   POST   /api/v1/forms/rules/dry-run                             试算 {system_id, column_id, values, mode?, rule?}
 *
 * 写接口返回 {rule, before}，网关据此记 forms.rule_change 审计（改前改后）。
 */
class FormRulesController extends Controller
{
    public function __construct(
        private readonly FormRuleEngine $engine,
        private readonly RuleRepository $repo,
    ) {}

    /** @return array{0: int, 1: int, 2: int, 3: int}|JsonResponse */
    private function scope(Request $request): array|JsonResponse
    {
        if (! FormRuleEngine::enabled()) {
            return response()->json(['code' => 'FORM_RULES_DISABLED', 'message' => '表单校验规则未开启'], 404);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $systemId = (int) $request->input('system_id', 0);
        $columnId = (int) $request->input('column_id', 0);
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'system_id、column_id 必填'], 422);
        }
        $this->engine->forCompany($companyId);

        return [$companyId, $systemId, $columnId, (int) $request->headers->get('X-User-Id', 0)];
    }

    private function schemaOr404(int $systemId, int $columnId): RuleSchema|JsonResponse
    {
        $schema = $this->engine->latestSchema($systemId, $columnId);

        return $schema ?? response()->json(['code' => 'FORM_NOT_SAVED', 'message' => '请先保存表单设计，再配置数据校验'], 404);
    }

    public function index(Request $request): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [, $systemId, $columnId] = $s;
        $schema = $this->engine->latestSchema($systemId, $columnId);

        return response()->json([
            'code' => 'OK',
            'data' => [
                'enabled' => true,
                'form_saved' => $schema !== null,
                'rules' => $schema === null ? [] : $this->engine->rulesWithStatus($systemId, $columnId),
                'fields' => $schema === null ? [] : self::describeFields($schema),
            ],
        ]);
    }

    public function sourceFields(Request $request): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [, $systemId, $columnId] = $s;
        $schema = $this->schemaOr404($systemId, $columnId);
        if ($schema instanceof JsonResponse) {
            return $schema;
        }
        $code = (string) $request->input('field', '');
        $f = $schema->field($code);
        if ($f === null || ($f['type'] ?? '') !== 'select_data') {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '请选择本表单的选择数据字段'], 422);
        }
        $settings = (array) ($f['specialSettings'] ?? []);
        if (! $this->maySeeSource($request, (int) ($settings['sourceSystemId'] ?? 0), (int) ($settings['sourceColumnId'] ?? 0))) {
            return response()->json(self::SOURCE_DENIED, 403);
        }
        $src = $this->engine->latestSchema((int) ($settings['sourceSystemId'] ?? 0), (int) ($settings['sourceColumnId'] ?? 0));
        if ($src === null) {
            return response()->json(['code' => 'SOURCE_FORM_NOT_FOUND', 'message' => '被关联的表单不存在或还没有保存设计'], 404);
        }

        return response()->json(['code' => 'OK', 'data' => ['fields' => self::describeFields($src)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [$companyId, $systemId, $columnId, $userId] = $s;
        $schema = $this->schemaOr404($systemId, $columnId);
        if ($schema instanceof JsonResponse) {
            return $schema;
        }
        if ($this->repo->count($companyId, $systemId, $columnId) >= (int) config('jdy2_form_rules.max_rules_per_form', 50)) {
            return response()->json(['code' => 'FORM_RULES_TOO_MANY', 'message' => '一张表单的规则数量已达上限'], 422);
        }
        [$rule, $errors] = (new RuleConfigValidator)->validate($request->only(['type', 'name', 'config', 'message', 'enabled', 'apply_on']), $schema, null, $this->sourceLoader($request));
        if ($rule === null) {
            return self::invalid($errors);
        }
        $saved = $this->repo->create($companyId, $systemId, $columnId, $rule, $userId);
        $this->engine->forget($systemId, $columnId);

        return response()->json(['code' => 'OK', 'data' => ['rule' => $saved, 'before' => null]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [$companyId, $systemId, $columnId, $userId] = $s;
        $before = $this->repo->find($companyId, $systemId, $columnId, $id);
        if ($before === null) {
            return response()->json(['code' => 'FORM_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
        }
        $schema = $this->schemaOr404($systemId, $columnId);
        if ($schema instanceof JsonResponse) {
            return $schema;
        }
        $input = $request->only(['type', 'name', 'config', 'message', 'enabled', 'apply_on']);
        if (isset($input['type']) && $input['type'] !== $before['type'] && ! array_key_exists('config', $input)) {
            return self::invalid(['config' => '修改规则类型时需要同时提交新的配置']);
        }
        // 只切换启停时，不因为字段被删而挡住「停用」
        if (array_keys($input) === ['enabled'] && ! filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN)) {
            $saved = $this->repo->update($companyId, $systemId, $columnId, $id, ['enabled' => false], $userId);
        } else {
            [$rule, $errors] = (new RuleConfigValidator)->validate($input, $schema, $before, array_key_exists('config', $input) && $input['config'] != $before['config'] ? $this->sourceLoader($request) : $this->sourceLoader());
            if ($rule === null) {
                return self::invalid($errors);
            }
            $saved = $this->repo->update($companyId, $systemId, $columnId, $id, $rule, $userId);
        }
        $this->engine->forget($systemId, $columnId);

        return response()->json(['code' => 'OK', 'data' => ['rule' => $saved, 'before' => $before]]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [$companyId, $systemId, $columnId] = $s;
        $before = $this->repo->find($companyId, $systemId, $columnId, $id);
        if ($before === null) {
            return response()->json(['code' => 'FORM_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
        }
        $this->repo->delete($companyId, $systemId, $columnId, $id);
        $this->engine->forget($systemId, $columnId);

        return response()->json(['code' => 'OK', 'data' => ['rule' => null, 'before' => $before]]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [$companyId, $systemId, $columnId, $userId] = $s;
        $ids = $request->input('ids');
        if (! is_array($ids) || count($ids) > 200) {
            return self::invalid(['ids' => 'ids 必须是规则 id 数组']);
        }
        $ids = array_values(array_filter($ids, 'is_string'));
        $beforeOrder = array_column($this->repo->list($companyId, $systemId, $columnId), 'id');
        $rules = $this->repo->reorder($companyId, $systemId, $columnId, $ids, $userId);
        $this->engine->forget($systemId, $columnId);

        return response()->json(['code' => 'OK', 'data' => [
            'rules' => $rules,
            'before' => ['order' => $beforeOrder],
            'rule' => ['order' => array_column($rules, 'id')],
        ]]);
    }

    /** 试算：用已保存的规则（或请求里给的一条未保存规则）校验一组值，不写任何数据 */
    public function dryRun(Request $request): JsonResponse
    {
        $s = $this->scope($request);
        if ($s instanceof JsonResponse) {
            return $s;
        }
        [$companyId, $systemId, $columnId, $userId] = $s;
        $schema = $this->schemaOr404($systemId, $columnId);
        if ($schema instanceof JsonResponse) {
            return $schema;
        }
        $values = $request->input('values');
        if (! is_array($values) || count($values) > 500) {
            return self::invalid(['values' => 'values 必须是「字段 code → 值」的对象']);
        }
        $before = $request->input('before');
        $before = is_array($before) ? $before : null;
        $mode = (string) $request->input('mode', 'create');
        if (! in_array($mode, ['create', 'update', 'import', 'delete'], true)) {
            $mode = 'create';
        }
        if (is_array($request->input('rule'))) {
            [$rule, $errors] = (new RuleConfigValidator)->validate((array) $request->input('rule'), $schema, null, $this->sourceLoader($request));
            if ($rule === null) {
                return self::invalid($errors);
            }
            $rule['id'] = 'draft';
            $rules = [$rule];
        } else {
            $rules = $this->engine->rules($systemId, $columnId);
        }
        $isSuperAdmin = (string) $request->headers->get('X-Form-Is-Super-Admin', '0') === '1';
        $viewer = $this->viewer($companyId, $userId, $systemId, $columnId);
        $errors = $this->engine->evaluate($rules, $systemId, $columnId, $schema, $values, $before, $mode, null, $isSuperAdmin, $viewer);

        $data = ['passed' => $errors === [], 'errors' => $errors];
        if ($viewer?->restricted() && in_array('unique', array_column($rules, 'type'), true)) {
            // 固定提示，不随有没有重复变化
            $data['notice'] = '「不能重复」只试算了你能看到的数据';
        }

        return response()->json(['code' => 'OK', 'data' => $data]);
    }

    private const SOURCE_DENIED = ['code' => 'SOURCE_FORM_FORBIDDEN', 'message' => '你没有被关联那张表单的权限，不能用它配置规则'];

    /** @param Request|null $request 给了就先核对能不能看被关联的表单；没改关联的旧规则不核对 */
    private function sourceLoader(?Request $request = null): callable
    {
        return function (int $sys, int $col) use ($request) {
            if ($request !== null && ! $this->maySeeSource($request, $sys, $col)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(self::SOURCE_DENIED, 403));
            }

            return $this->engine->latestSchema($sys, $col);
        };
    }

    /** S05-08：能搭建那个系统，或者对那张表有查看权限。没有这个头 = 内部调用（试装、AI），不限 */
    private function maySeeSource(Request $request, int $systemId, int $columnId): bool
    {
        if (! $request->headers->has('X-Jdy2-Designable')) {
            return true;
        }
        $mine = array_map('intval', explode(',', (string) $request->headers->get('X-Jdy2-Designable')));
        if ($systemId > 0 && in_array($systemId, $mine, true)) {
            return true;
        }

        try {
            return app(ColumnAccess::class)->of((int) $request->headers->get('X-Company-Id', 0), (int) $request->headers->get('X-User-Id', 0), $systemId, $columnId)['can_read'];
        } catch (\Throwable) {
            return false;
        }
    }

    /** 试算按试算的人自己的数据范围来：看不到的数据重复了也不提（试算不留痕，能无限次地试） */
    private function viewer(int $companyId, int $userId, int $systemId, int $columnId): ?RuleViewer
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $a = app(ColumnAccess::class)->of($companyId, $userId, $systemId, $columnId);
        } catch (\Throwable) {
            $a = ['can_read' => false, 'created_by' => []];
        }

        return new RuleViewer($companyId, $userId, $a['can_read'] ? $a['created_by'] : [], true);
    }

    private static function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'code' => 'FORM_RULE_INVALID',
            'message' => (string) (array_values($errors)[0] ?? '规则配置不正确'),
            'data' => ['errors' => $errors],
        ], 422);
    }

    /** 主表字段给配置页用：code、标题、类型、选项（选项类）、是否选择数据 */
    public static function describeFields(RuleSchema $schema): array
    {
        $out = [];
        foreach ($schema->rootFields() as $code => $f) {
            $item = ['code' => $code, 'label' => $schema->label($code), 'type' => (string) ($f['type'] ?? '')];
            $opts = $f['specialSettings']['options'] ?? null;
            if (is_array($opts)) {
                $item['options'] = array_values(array_filter(array_map(static function ($o) {
                    if (! is_array($o)) {
                        return null;
                    }
                    $label = (string) ($o['label'] ?? '');
                    $value = $o['value'] ?? $label;

                    return ['label' => $label, 'value' => is_scalar($value) ? (string) $value : $label];
                }, array_slice($opts, 0, 200))));
            }
            if (($f['type'] ?? '') === 'select_data') {
                $item['source_system_id'] = (int) ($f['specialSettings']['sourceSystemId'] ?? 0);
                $item['source_column_id'] = (int) ($f['specialSettings']['sourceColumnId'] ?? 0);
                $item['source_name'] = (string) ($f['specialSettings']['sourceFormName'] ?? '');
            }
            $out[] = $item;
        }

        return $out;
    }
}
