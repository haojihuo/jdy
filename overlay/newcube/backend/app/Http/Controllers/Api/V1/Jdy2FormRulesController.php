<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use App\Services\SystemApps\DesignableSystemAuthorizer;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2LogSpool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay（第四波 Z2，表单校验规则）：网关转发规则配置接口到 forms-service（/api/v1/forms/rules*）。
 *
 * 权限 = 表单设计器保存接口同样的判定（FormsEngineController::storeDesignerDefinition 的 maintain-access 必须是 edit），
 * 再加读设计时的「该应用在我的可搭建范围内」（DesignableSystemAuthorizer，与 showDesignerDefinition 同一个判定）。
 * 企业号、用户号取登录状态，不取请求里的任何东西；别的企业的应用不在可搭建列表里，直接 403。
 *
 * 写操作（新增 / 修改 / 删除 / 排序）成功后发 log-service 审计 forms.rule_change（diff 带改前改后配置），被拒也记一条 denied。
 */
class Jdy2FormRulesController extends Controller
{
    public function __construct(private readonly DesignableSystemAuthorizer $designable) {}

    public function index(Request $request): JsonResponse
    {
        return $this->forward($request, 'GET', '');
    }

    public function sourceFields(Request $request): JsonResponse
    {
        return $this->forward($request, 'GET', '/source-fields');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->forward($request, 'POST', '', 'create');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->forward($request, 'PATCH', '/'.$id, 'update');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->forward($request, 'DELETE', '/'.$id, 'delete');
    }

    public function reorder(Request $request): JsonResponse
    {
        return $this->forward($request, 'PUT', '/order', 'reorder');
    }

    public function dryRun(Request $request): JsonResponse
    {
        return $this->forward($request, 'POST', '/dry-run');
    }

    private function forward(Request $request, string $method, string $suffix, ?string $auditOp = null): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['message' => '表单接口仅在远程模式下可用'], 501);
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        $systemId = (int) $request->input('system_id', 0);
        $columnId = (int) $request->input('column_id', 0);
        if ($systemId <= 0 || $columnId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'system_id、column_id 必填'], 422);
        }

        $denied = $this->denyUnlessDesigner($companyId, $userId, $systemId);
        if ($denied !== null) {
            if ($auditOp !== null) {
                $this->audit($request, $companyId, $userId, $auditOp, $systemId, $columnId, 'denied', $denied->getStatusCode(), null, null);
            }

            return $denied;
        }

        $headers = [
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'Accept' => 'application/json',
        ];
        $headerSystemId = (int) $request->headers->get('X-System-Id', 0);
        if ($headerSystemId > 0) {
            $headers['X-System-Id'] = (string) $headerSystemId;
        }
        if ($suffix === '/dry-run') {
            // 试算锁定规则「企业超管不受限」时要知道当前人是不是超管
            $headers['X-Form-Is-Super-Admin'] = GatewayIdentity::isSuperAdmin($companyId, $userId) ? '1' : '0';
        }

        // 「关联前置」要读另一张表的字段：那张表可能在别的系统里。把我能搭建哪些系统告诉 forms-service，
        // 不在里面的它再按我对那张表的查看权限判（S05-08）
        $designable = $method === 'PUT' || $method === 'DELETE' ? [] : Jdy2FormsGuardSupport::designableIds($request);
        $headers['X-Jdy2-Designable'] = implode(',', $designable);

        $url = rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/rules'.$suffix;
        $client = Http::timeout(20)->withHeaders($headers);
        $payload = $this->payload($request, $systemId, $columnId);
        $r = match ($method) {
            'GET' => $client->get($url, $payload),
            'DELETE' => $client->delete($url.'?'.http_build_query(['system_id' => $systemId, 'column_id' => $columnId])),
            'PATCH' => $client->patch($url, $payload),
            'PUT' => $client->put($url, $payload),
            default => $client->post($url, $payload),
        };
        $body = $r->json();

        if ($auditOp !== null) {
            $data = is_array($body) ? ($body['data'] ?? []) : [];
            if ($r->successful()) {
                $this->audit($request, $companyId, $userId, $auditOp, $systemId, $columnId, 'success', $r->status(),
                    $data['before'] ?? null, $data['rule'] ?? null);
            } elseif ($r->status() !== 422) {
                $this->audit($request, $companyId, $userId, $auditOp, $systemId, $columnId, 'fail', $r->status(), null, null);
            }
        }

        return response()->json(is_array($body) ? $body : ['message' => '表单服务返回异常'], $r->status() ?: 502);
    }

    /** 只转发白名单里的键 */
    private function payload(Request $request, int $systemId, int $columnId): array
    {
        $out = ['system_id' => $systemId, 'column_id' => $columnId];
        foreach (['type', 'name', 'config', 'message', 'enabled', 'apply_on', 'ids', 'values', 'before', 'mode', 'rule', 'field'] as $k) {
            if ($request->has($k)) {
                $out[$k] = $request->input($k);
            }
        }

        return $out;
    }

    private function denyUnlessDesigner(int $companyId, int $userId, int $systemId): ?JsonResponse
    {
        $r = Http::timeout((int) config('atomic.company_timeout', 15))
            ->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/form-designer/maintain-access');
        $access = $r->successful() ? (string) ($r->json('access') ?? '') : '';
        if ($access !== 'edit') {
            return response()->json(['code' => 'FORBIDDEN', 'message' => '没有表单设计器维护权限'], 403);
        }

        return $this->designable->authorize($companyId, $userId, $systemId);
    }

    private function audit(Request $request, int $companyId, int $userId, string $op, int $systemId, int $columnId,
        string $result, int $status, mixed $before, mixed $after): void
    {
        $ruleId = is_array($after) ? ($after['id'] ?? null) : (is_array($before) ? ($before['id'] ?? null) : null);
        $ruleName = is_array($after) ? ($after['name'] ?? null) : (is_array($before) ? ($before['name'] ?? null) : null);
        Jdy2LogSpool::record('audit', [
            'module' => 'forms',
            'action' => 'forms.rule_change',
            'result' => $result,
            'side' => 'tenant',
            'level' => 1,
            'company_id' => $companyId,
            'actor_user_id' => $userId,
            'actor_company_id' => $companyId,
            'target_type' => 'form_rule',
            'target_id' => is_string($ruleId) ? $ruleId : ($systemId.':'.$columnId),
            'target_name' => is_string($ruleName) ? mb_substr($ruleName, 0, 100) : null,
            'method' => $request->getMethod(),
            'route' => '/'.ltrim($request->path(), '/'),
            'status' => $status,
            'diff' => [
                'op' => $op,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'before' => self::slim($before),
                'after' => self::slim($after),
            ],
        ]);
    }

    /** 审计里只留规则本身（去掉时间戳等噪音） */
    private static function slim(mixed $rule): mixed
    {
        if (! is_array($rule)) {
            return $rule;
        }
        if (isset($rule['order'])) {
            return $rule;
        }

        return array_intersect_key($rule, array_flip(['id', 'type', 'name', 'config', 'message', 'enabled', 'apply_on', 'sort']));
    }
}
