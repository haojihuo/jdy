<?php

namespace App\Jdy2Rules\Http;

use App\Domain\Forms\FormNumberValueNormalizer;
use App\Domain\Forms\FormReadonlyValueGuard;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2\DefinitionScopeResolver;
use App\Jdy2Rules\ApproverEditRules;
use App\Jdy2Rules\FormRuleEngine;
use App\Jdy2Rules\RuleLockBusy;
use App\Jdy2Rules\RuleViewer;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay（第四波 Z2）：在表单实例写接口上执行校验规则。由 Jdy2FormRulesServiceProvider 按路径追加：
 *
 *   POST   /api/v1/forms/instances                submit_mode=submit：全部规则（mode=create），唯一规则在命名锁内校验 + 写入
 *                                                 submit_mode=draft ：不校验（草稿只校验锁定，而锁定只管已有记录）
 *   PATCH  /api/v1/forms/instances                结果为已提交：全部规则（mode=update，值 = 旧值合并本次提交）；结果为草稿：只校验锁定
 *   DELETE /api/v1/forms/instances                只校验「锁定且锁删除」的规则（mode=delete）
 *   POST/PATCH/DELETE /api/v1/forms/instances/subform-lines   改子表行也算修改记录：只校验「整条锁定」的锁定规则
 *
 * 失败：422 {code: FORM_RULE_VIOLATION, message, data: {errors: [{field, rule_id, message}]}}；
 * 唯一规则的锁等不到：409 FORM_RULE_BUSY。
 *
 * 没有权限的请求（权限头说不能建 / 不能改、记录不在数据范围内）一律不在这里判，原样交给控制器去拒绝，
 * 免得规则错误先于 403 返回、泄露别的记录的信息。缺参数也一样交给控制器报 422。
 *
 * S05-06：审批人通常就属于「不在数据范围内」，他凭审批节点授权改字段。授权只有 FormInstanceService 问得到，
 * 所以规则在那里校验（App\Jdy2Rules\ApproverEditRules），这里只负责先把唯一规则的锁拿住、把校验结果转成统一的 422。
 */
class FormRulesGuard
{
    public function __construct(
        private readonly FormRuleEngine $engine,
        private readonly DefinitionScopeResolver $scopes,
        private readonly TenantMongoWriter $mongo,
        private readonly AppObjectNames $names,
        private readonly TenantConnectionManager $connections,
        private readonly FormReadonlyValueGuard $readonlyGuard,
        private readonly FormNumberValueNormalizer $numberNormalizer,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! FormRuleEngine::enabled()) {
            return $next($request);
        }
        $method = strtoupper($request->getMethod());
        $uri = trim($request->path(), '/');
        $isLines = str_ends_with($uri, '/subform-lines');

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $definitionId = (int) $request->input('definition_id', 0);
        if ($companyId <= 0 || $definitionId <= 0) {
            return $next($request);
        }
        $access = $this->access($request);
        if ($method === 'POST' && ! $isLines) {
            if ((string) $request->input('submit_mode', '') !== 'submit' || ! is_array($request->input('root_values'))) {
                return $next($request);
            }
            if ($access !== null && ! $access['can_create']) {
                return $next($request);
            }
        } elseif ($access !== null && (! $access['can_read'] || ! $access['can_mutate'])
            && ($isLines || $method !== 'PATCH')) {
            return $next($request);
        }

        $headerSystemId = (int) $request->headers->get('X-System-Id', 0);
        $scope = $this->scopes->resolve($companyId, $headerSystemId, $definitionId);
        if ($scope === null) {
            return $next($request);
        }
        [$systemId, $columnId] = [$scope['system_id'], $scope['column_id']];

        try {
            $this->engine->forCompany($companyId);
            $rules = $this->engine->rules($systemId, $columnId);
            if ($rules === []) {
                return $next($request);
            }
            $fieldSchema = $this->engine->latestFieldSchema($systemId, $columnId) ?? [];
        } catch (\Throwable $e) {
            Log::error('jdy2.form_rules.load_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return $this->unavailable();
        }

        $userId = (int) $request->headers->get('X-User-Id', 0);
        $isSuperAdmin = $access !== null && $access['is_super_admin'];
        $viewer = RuleViewer::fromAccess($companyId, $userId, $access);
        // 唯一规则比过看不到的范围、最后却没存成：也算一次试探（不然配上一个一定会被拒的值就能无限次地试）
        $send = static function () use ($request, $next, $viewer, $systemId, $columnId): Response {
            $response = $next($request);
            $status = $response->getStatusCode();
            if ($viewer !== null && $viewer->probed && $status >= 400 && $status < 500) {
                $viewer->hit($systemId, $columnId);
            }

            return $response;
        };

        if ($method === 'POST' && ! $isLines) {
            $values = $this->prepare($fieldSchema, (array) $request->input('root_values'), true);
            if ($values === null) {
                return $next($request);
            }
            $subforms = (array) $request->input('subform_values', []);
            if (\App\Jdy2Formula\FormulaGate::mode($companyId) === 'enforce' && $subforms !== []) {
                try {
                    // 合计按真正会存下的明细算，不按客户端改过的只读单价算
                    [, $subforms] = \App\Jdy2\SubformRows::create($companyId, $userId, $fieldSchema, $values, $subforms);
                } catch (\InvalidArgumentException) {
                    return $next($request); // 写入时同样会拒绝，由控制器回 422
                }
            }
            $values = \App\Jdy2Formula\FormulaGate::rulesRoot($companyId, $fieldSchema, $values, $subforms); // 公式字段按服务端算的值过规则

            return $this->locked($systemId, $columnId, $values, function () use ($send, $systemId, $columnId, $fieldSchema, $values, $userId, $isSuperAdmin, $viewer) {
                $errors = $this->engine->validate($systemId, $columnId, $fieldSchema, $values, null, 'create', null, $userId, $isSuperAdmin, $viewer);

                return $errors !== [] ? self::violation($errors) : $send();
            });
        }

        // 编辑 / 删除 / 子表行：先读旧记录
        $instanceId = (string) $request->input('mongo_instance_id', '');
        $nameSystemId = $headerSystemId > 0 ? $headerSystemId : $systemId;
        $doc = $access !== null && ! ($access['can_read'] && $access['can_mutate'])
            ? null
            : $this->loadInstance($companyId, $nameSystemId, $instanceId, $systemId, $columnId, $access);
        if ($doc === null) {
            return $method === 'PATCH' && ! $isLines
                ? $this->approverUpdate($request, $next, $companyId, $nameSystemId, $instanceId, $systemId, $columnId, $fieldSchema)
                : $next($request);
        }
        $before = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
        \App\Jdy2\GuardedInstanceWrite::see($request, $instanceId, (string) ($doc['status'] ?? ''), $before); // jdy2-auto: guarded write —— 真正写的时候要还是这个样子

        if ($isLines) {
            $wholeLocks = array_values(array_filter($rules, static fn ($r) => $r['type'] === 'lock' && ((array) ($r['config']['fields'] ?? [])) === []));
            if ($wholeLocks === []) {
                return $next($request);
            }
            $errors = $this->engine->evaluate($wholeLocks, $systemId, $columnId, new \App\Jdy2Rules\RuleSchema($fieldSchema), $before, $before, 'update', $instanceId, $isSuperAdmin);

            return $errors !== [] ? self::violation($errors) : $next($request);
        }

        if ($method === 'DELETE') {
            $errors = $this->engine->validate($systemId, $columnId, $fieldSchema, $before, $before, 'delete', $instanceId, $userId, $isSuperAdmin);

            return $errors !== [] ? self::violation($errors) : $next($request);
        }

        // PATCH
        $incoming = $request->input('root_values');
        $changes = [];
        if (is_array($incoming)) {
            $changes = $this->prepare($fieldSchema, $incoming, false);
            if ($changes === null) {
                return $next($request);
            }
        }
        $values = array_merge($before, $changes);
        $submitMode = (string) $request->input('submit_mode', '');
        // jdy2-auto: draft keep —— 普通表单已提交的单子带 draft 来改，FormInstanceService 会让它保持已提交：规则也要按已提交的查
        if ($submitMode === 'draft' && (string) ($doc['status'] ?? '') === 'submitted' && ! $this->isFlowForm($companyId, $nameSystemId, $columnId)) {
            $submitMode = '';
        }
        $finalStatus = $submitMode === 'draft' ? 'draft' : ($submitMode === 'submit' ? 'submitted' : (string) ($doc['status'] ?? ''));

        if ($finalStatus === 'draft') {
            $locks = array_values(array_filter($rules, static fn ($r) => $r['type'] === 'lock'));
            $errors = $locks === [] ? [] : $this->engine->evaluate($locks, $systemId, $columnId, new \App\Jdy2Rules\RuleSchema($fieldSchema), $values, $before, 'update', $instanceId, $isSuperAdmin);

            return $errors !== [] ? self::violation($errors) : $next($request);
        }

        // 草稿转提交时视作新提交：唯一规则不要因为「和自己的草稿值相同」被跳过
        $beforeForRules = (string) ($doc['status'] ?? '') === 'draft' ? null : $before;
        $lockBefore = $before;

        return $this->locked($systemId, $columnId, $values, function () use ($request, $send, $systemId, $columnId, $fieldSchema, $values, $beforeForRules, $lockBefore, $instanceId, $userId, $isSuperAdmin, $viewer) {
            $errors = $this->engine->validate($systemId, $columnId, $fieldSchema, $values, $beforeForRules ?? $lockBefore, 'update', $instanceId, $userId, $isSuperAdmin, $viewer);
            if ($beforeForRules === null) {
                // 草稿转提交：唯一规则按新提交再查一遍（上面因为 before = 草稿值而跳过了）
                $uniques = array_values(array_filter($this->engine->rules($systemId, $columnId), static fn ($r) => $r['type'] === 'unique' && in_array('update', (array) $r['apply_on'], true)));
                if ($uniques !== []) {
                    $errors = array_values(array_filter($errors, static fn ($e) => ! in_array($e['rule_id'], array_column($uniques, 'id'), true)));
                    $errors = array_merge($errors, $this->engine->evaluate($uniques, $systemId, $columnId, new \App\Jdy2Rules\RuleSchema($fieldSchema), $values, null, 'update', $instanceId, $isSuperAdmin, $viewer, $errors !== []));
                }
            }

            return $errors !== [] ? self::violation($errors) : self::approverVerdict($request, $send());
        });
    }

    /**
     * 按数据权限够不着这条记录的 PATCH：多半是审批人在改节点授权给他的字段，也可能是越权。
     * 到底是哪种由 FormInstanceService 问审批服务，这里什么也不透露，只把唯一规则的锁先拿住。
     */
    private function approverUpdate(Request $request, Closure $next, int $companyId, int $nameSystemId, string $instanceId,
        int $systemId, int $columnId, array $fieldSchema): Response
    {
        $run = static fn (): Response => self::approverVerdict($request, $next($request));
        $doc = $this->loadInstance($companyId, $nameSystemId, $instanceId, $systemId, $columnId, null);
        $incoming = $request->input('root_values');
        if ($doc === null || ! is_array($incoming)) {
            return $run();
        }
        $before = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
        $changes = $this->prepare($fieldSchema, $incoming, false);

        return $changes === null ? $run() : $this->locked($systemId, $columnId, array_merge($before, $changes), $run);
    }

    /** FormInstanceService 在审批人那条路上查出的规则错误（异常只带得出一句话），换成和别处一样的 422 */
    private static function approverVerdict(Request $request, Response $response): Response
    {
        $errors = $request->attributes->get(ApproverEditRules::ERRORS_ATTRIBUTE);

        return is_array($errors) && $errors !== [] ? self::violation($errors) : $response;
    }

    /** 和上游写入前一样：剔除只读字段、数字归一。值不合法（上游会报 422）时返回 null，交给控制器 */
    private function prepare(array $fieldSchema, array $root, bool $create): ?array
    {
        try {
            if ($create) {
                [$root] = $this->readonlyGuard->stripForCreate($fieldSchema, $root, []);
            } else {
                [$root] = $this->readonlyGuard->strip($fieldSchema, $root, null);
            }
            [$root] = $this->numberNormalizer->normalize($fieldSchema, $root, null);
        } catch (\Throwable) {
            return null;
        }

        return is_array($root) ? $root : [];
    }

    private function locked(int $systemId, int $columnId, array $values, callable $fn): Response
    {
        try {
            return $this->engine->withUniqueLocks($systemId, $columnId, $values, $fn);
        } catch (RuleLockBusy) {
            return response()->json([
                'code' => 'FORM_RULE_BUSY',
                'message' => '相同的数据正在被其他人提交，请稍后重试',
            ], 409);
        }
    }

    /** jdy2-auto: draft keep —— 和 FormInstanceService::isFlowFormColumn 查的是同一处。查不了就抛出去，不猜 */
    private function isFlowForm(int $companyId, int $systemId, int $columnId): bool
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $this->connections->configureMysql($companyId);
            $table = $this->names->columns($systemId);

            return \Illuminate\Support\Facades\Schema::connection($conn)->hasTable($table)
                && (string) \Illuminate\Support\Facades\DB::connection($conn)->table($table)->where('id', $columnId)->value('node_type') === 'flow_form';
        } finally {
            \Illuminate\Support\Facades\DB::purge($conn);
        }
    }

    /** 读旧记录：不在数据范围内、不属于这个栏目、已删除的都返回 null（交给控制器报 403 / 404） */
    private function loadInstance(int $companyId, int $nameSystemId, string $instanceId, int $systemId, int $columnId, ?array $access): ?array
    {
        if (strlen($instanceId) !== 24 || ! ctype_xdigit($instanceId)) {
            return null;
        }
        try {
            $doc = $this->mongo->findOneById($this->connections->tenantMysqlDatabaseName($companyId), $this->names->mongoFormInstances($nameSystemId), $instanceId);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($doc) || (int) ($doc['system_id'] ?? 0) !== $systemId || (int) ($doc['column_id'] ?? 0) !== $columnId
            || (string) ($doc['status'] ?? '') === 'deleted') {
            return null;
        }
        if ($access !== null && is_array($access['created_by_user_ids'])
            && ! in_array((int) ($doc['created_by'] ?? 0), $access['created_by_user_ids'], true)) {
            return null;
        }

        return $doc;
    }

    /** 和 FormInstancesController::parseAccessFromRequest 同样的解析 */
    private function access(Request $request): ?array
    {
        if ((string) $request->headers->get('X-Form-Access-Enforce', '') !== '1') {
            return null;
        }
        $rawIds = trim((string) $request->headers->get('X-Form-Created-By-In', ''));
        if (strtolower($rawIds) === 'null' || $rawIds === '*') {
            $ids = null;
        } elseif ($rawIds === '') {
            $ids = [];
        } else {
            $ids = array_values(array_unique(array_filter(array_map(static fn ($v) => (int) trim($v), explode(',', $rawIds)), static fn ($id) => $id > 0)));
        }

        return [
            'created_by_user_ids' => $ids,
            'can_create' => (string) $request->headers->get('X-Form-Can-Create', '0') === '1',
            'can_read' => (string) $request->headers->get('X-Form-Can-Read', '0') === '1',
            'can_mutate' => (string) $request->headers->get('X-Form-Can-Mutate', '0') === '1',
            'is_super_admin' => (string) $request->headers->get('X-Form-Is-Super-Admin', '0') === '1',
        ];
    }

    public static function violation(array $errors): JsonResponse
    {
        return response()->json([
            'code' => 'FORM_RULE_VIOLATION',
            'message' => (string) ($errors[0]['message'] ?? '数据校验未通过'),
            'data' => ['errors' => array_values($errors)],
        ], 422);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json([
            'code' => 'FORM_RULE_UNAVAILABLE',
            'message' => '数据校验暂时不可用，请稍后重试',
        ], 503);
    }
}
