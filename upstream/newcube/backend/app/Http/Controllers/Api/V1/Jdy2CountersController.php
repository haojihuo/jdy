<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2LogSpool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay 新增文件：「自动加减」设置接口的网关转发（/api/v1/forms/counters/*）。
 *
 * 能用的人：企业管理员或超级管理员，有表单设计器维护权限；他能搭建的系统放进 X-Jdy2-Designable，
 * 来源表和被改的表在不在里面由表单服务逐条核对（规则编号对应哪张表，只有那边知道）。
 * active 只回「这张表单有没有启用规则」，能搭建这个系统的人都能问。
 * 企业号、用户号、可搭建的系统都取自登录状态，请求里自己带的一律不认。写操作记审计 forms.counter_change。
 */
class Jdy2CountersController extends Controller
{
    /** 每个接口：方法、路径、收哪些参数、审计里叫什么（空 = 不记） */
    private const CALLS = [
        'active' => ['GET', '/active', ['system_id', 'column_id'], ''],
        'meta' => ['GET', '/meta', ['system_id', 'column_id'], ''],
        'index' => ['GET', '/rules', ['system_id', 'column_id'], ''],
        'store' => ['POST', '/rules', ['system_id', 'column_id', 'name', 'config', 'limits'], 'create'],
        'update' => ['PUT', '/rules/{id}', ['system_id', 'column_id', 'name', 'config', 'limits', 'version'], 'update'],
        'destroy' => ['DELETE', '/rules/{id}', [], 'delete'],
        'trial' => ['POST', '/rules/{id}/trial', ['record_id'], ''],
        'enable' => ['POST', '/rules/{id}/enable', ['opening', 'values', 'preview'], 'enable'],
        'disable' => ['POST', '/rules/{id}/disable', [], 'disable'],
        'ledger' => ['GET', '/ledger', ['rule_id', 'before_id', 'limit'], ''],
        'reviews' => ['GET', '/reviews', ['rule_id'], ''],
        'balance' => ['GET', '/balances/{id}', [], ''],
        'correct' => ['POST', '/balances/{id}/correct', ['actual', 'reason', 'seq'], 'correct'],
        'reconcile' => ['POST', '/reconcile', ['rule_id', 'apply'], 'reconcile'],
    ];

    public function __invoke(Request $request, ?string $id = null): JsonResponse
    {
        $do = (string) ($request->route()->defaults['do'] ?? '');
        [$method, $path, $keys, $audit] = self::CALLS[$do];
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['message' => '表单接口仅在远程模式下可用'], 501);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        // 只看不改的两种不记：启用前看起点、只核对不刷新
        if (($do === 'enable' && $request->boolean('preview')) || ($do === 'reconcile' && ! $request->boolean('apply'))) {
            $audit = '';
        }

        $headers = $this->allowed($request, $do);
        if ($headers instanceof JsonResponse) {
            $audit === '' || $this->audit($request, $audit, $id, 'denied', $headers->getStatusCode(), null);

            return $headers;
        }

        $body = array_filter($request->only($keys), static fn (mixed $v): bool => $v !== null);
        $url = rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/counters'.str_replace('{id}', (string) (int) $id, $path);
        try {
            $r = Http::timeout($method === 'GET' ? 20 : 60)->acceptJson()->withHeaders($headers)->send($method, $url, $method === 'GET' ? ['query' => $body] : ['json' => (object) $body]);
        } catch (\Throwable) {
            // 可能已经做完了只是没等到，所以不说「失败」
            $audit === '' || $this->audit($request, $audit, $id, 'fail', 504, null);

            return response()->json(['code' => 'COUNTER_NO_ANSWER', 'message' => $method === 'GET' ? '自动加减暂时不可用，请稍后再试' : '没有等到结果，请先刷新看一下，再决定要不要重做'], 504);
        }
        $out = $r->json();
        if ($audit !== '' && ($r->successful() || ! in_array($r->status(), [404, 422], true))) {
            $this->audit($request, $audit, $id, $r->successful() ? 'success' : ($r->status() === 403 ? 'denied' : 'fail'), $r->status(), is_array($out) ? ($out['rule'] ?? null) : null);
        }

        return is_array($out) ? response()->json($out, $r->status()) : response()->json(['message' => '表单服务返回异常'], 502);
    }

    /** @return array<string, string>|JsonResponse 转发用的头，或者不让用的原因 */
    private function allowed(Request $request, string $do): array|JsonResponse
    {
        $headers = Jdy2FormsGuardSupport::formsHeaders($request);
        if ($do === 'active') {
            $may = Jdy2FormsGuardSupport::canDesignApp($request, (int) $request->query('system_id'));

            return $may === true ? $headers : ($may instanceof JsonResponse ? $may : self::no('这张表单所在的系统不在你的搭建范围里'));
        }
        if (! GatewayIdentity::isCompanyAdmin($request)) {
            return self::no('只有企业管理员可以设置自动加减');
        }
        if (! Jdy2FormsGuardSupport::hasDesignerMaintain($request)) {
            return self::no('没有表单设计器维护权限，不能设置自动加减');
        }
        $ids = Jdy2FormsGuardSupport::designableAppIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }

        return $ids === [] ? self::no('没有你能搭建的系统') : $headers + ['X-Jdy2-Designable' => implode(',', $ids)];
    }

    private static function no(string $message): JsonResponse
    {
        return response()->json(['code' => 'FORBIDDEN', 'message' => $message], 403);
    }

    private function audit(Request $request, string $op, ?string $id, string $result, int $status, mixed $rule): void
    {
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $rule = is_array($rule) ? $rule : [];
        $name = $rule['name'] ?? $request->input('name');
        Jdy2LogSpool::record('audit', [
            'module' => 'forms', 'action' => 'forms.counter_change', 'result' => $result, 'side' => 'tenant', 'level' => 1,
            'company_id' => $companyId, 'actor_user_id' => $userId, 'actor_company_id' => $companyId,
            'target_type' => $op === 'correct' ? 'counter_balance' : 'counter_rule',
            'target_id' => (string) ($rule['id'] ?? $id ?? $request->input('rule_id', '')),
            'target_name' => is_string($name) ? mb_substr($name, 0, 100) : null,
            'method' => $request->getMethod(), 'route' => '/'.ltrim($request->path(), '/'), 'status' => $status,
            'diff' => ['op' => $op] + match ($op) {
                'correct' => ['actual' => self::text($request->input('actual')), 'reason' => self::text($request->input('reason'))],
                'enable' => ['opening' => self::text($request->input('opening'))],
                default => [],
            } + ($rule === [] ? [] : ['after' => array_intersect_key($rule, array_flip(['id', 'system_id', 'column_id', 'name', 'config', 'limits', 'status', 'version']))]),
        ]);
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? mb_substr((string) $v, 0, 200) : '';
    }
}
