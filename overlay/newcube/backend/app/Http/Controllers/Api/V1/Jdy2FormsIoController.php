<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use App\Support\Jdy2\GatewayIdentity;
use App\Services\SystemApps\DesignableSystemAuthorizer;
use App\Support\Jdy2\Jdy2LogSpool;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay 新增文件（低代码第四波 Z1：Excel 导入导出）：网关入口，只做「算权限头 + 转发 + 审计」。
 *
 *   GET  /api/v1/forms/instances/io-settings   PUT 同路径（改「允许导出的人」）
 *   GET  /api/v1/forms/instances/io-jobs
 *   POST /api/v1/forms/instances/import/{start|preview|commit|finish}
 *   POST /api/v1/forms/instances/export
 *
 * 权限：
 *   - 路径在 forms/instances/ 下，C 包 Jdy2FormsInstanceScope 先把 system_id / column_id 换成 definition 真实所属的栏目；
 *   - 数据权限头用上游 FormsEngineController::resolvePublishAccessHeaders（反射调同一个私有方法，和 Z3 同一做法，不另写一套），
 *     算不出来一律拒绝（不像上游实例接口那样「不带栏目就不设限」）；
 *   - 「表单管理员」（导出权限 admins 档用）= 企业超管（effective-access 的 is_super_admin）或该系统在「我可搭建的系统」里
 *     （上游 DesignableSystemAuthorizer；company-service 的 designable 列表已含超管与搭建范围）。
 *     结果用 X-Jdy2-Io-Admin 头带给 forms-service；客户端自带的同名头不会被转发（转发头全部由这里组装）。
 *   - 合作伙伴委托身份（Jdy2DelegationGuard 写的 jdy2_delegate）一律不给用：批量写不进委托的变更账本、导出绕过敏感字段打码。
 * 审计（发 log-service，经网关 spool）：forms.export（level 2，行数 + 筛选摘要，不带数据）、forms.import（start / finish，带计数）、
 * forms.export_scope_change（改导出权限，diff 带前后值）。被拒的导出也记一条 denied。
 */
class Jdy2FormsIoController extends Controller
{
    private const SCOPE_RULES = [
        'definition_id' => 'required|integer|min:1',
        'system_id' => 'sometimes|integer|min:1',
        'column_id' => 'sometimes|integer|min:1',
    ];

    public function settings(Request $request): JsonResponse
    {
        return $this->handle($request, 'GET', '/io-settings', 20);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $request->validate(['export_scope' => 'required|string|in:admins,readers']);
        // 「谁能导出」是表单设置，和保存表单设计同一个权限：只有查看设计的管理员不能改（S05-11）
        if (! GatewayIdentity::isSuperAdmin((int) $request->attributes->get('company_id', 0), (int) $request->attributes->get('user_id', 0))
            && ! Jdy2FormsGuardSupport::hasDesignerMaintain($request)) {
            return response()->json(['code' => 'FORM_IO_ADMIN_REQUIRED', 'message' => '没有表单设计器维护权限，不能修改导出权限'], 403);
        }
        $res = $this->handle($request, 'PUT', '/io-settings', 20);
        if ($res->getStatusCode() === 200) {
            $d = (array) ($res->getData(true)['data'] ?? []);
            $this->audit($request, 'forms.export_scope_change', 'success', 1, $d, ['before' => $d['before'] ?? null, 'after' => $d['export_scope'] ?? null]);
        }

        return $res;
    }

    public function jobs(Request $request): JsonResponse
    {
        return $this->handle($request, 'GET', '/io-jobs', 20);
    }

    public function importStart(Request $request): JsonResponse
    {
        $res = $this->handle($request, 'POST', '/import/start', 30);
        if ($res->getStatusCode() === 200) {
            $d = (array) ($res->getData(true)['data'] ?? []);
            $this->audit($request, 'forms.import', 'success', 2, [], [
                'stage' => 'start', 'job_id' => $d['job_id'] ?? null, 'total_rows' => (int) $request->input('total_rows', 0),
                'dedupe_mode' => (string) $request->input('dedupe_mode', ''),
            ]);
        }

        return $res;
    }

    public function importPreview(Request $request): JsonResponse
    {
        return $this->handle($request, 'POST', '/import/preview', 120);
    }

    public function importCommit(Request $request): JsonResponse
    {
        return $this->handle($request, 'POST', '/import/commit', 300);
    }

    public function importFinish(Request $request): JsonResponse
    {
        $res = $this->handle($request, 'POST', '/import/finish', 30);
        if ($res->getStatusCode() === 200) {
            $d = (array) ($res->getData(true)['data'] ?? []);
            $job = (array) ($d['job'] ?? []);
            $this->audit($request, 'forms.import', 'success', 2, $d, [
                'stage' => 'finish', 'job_id' => $job['id'] ?? null, 'status' => $job['status'] ?? null,
                'total_rows' => $job['total_rows'] ?? null, 'created' => $job['created_count'] ?? null,
                'updated' => $job['updated_count'] ?? null, 'skipped' => $job['skipped_count'] ?? null, 'failed' => $job['failed_count'] ?? null,
            ]);
        }

        return $res;
    }

    public function export(Request $request): JsonResponse
    {
        $res = $this->handle($request, 'POST', '/export', 300);
        $status = $res->getStatusCode();
        $body = (array) $res->getData(true);
        if ($status === 200) {
            $d = (array) ($body['data'] ?? []);
            $this->audit($request, 'forms.export', 'success', 2, $d, [
                'job_id' => $d['job_id'] ?? null, 'rows' => $d['total'] ?? null, 'filter' => $d['filter_summary'] ?? null,
            ]);
        } elseif ($status === 403) {
            $this->audit($request, 'forms.export', 'denied', 2, [], ['error' => $body['code'] ?? 'forbidden']);
        }

        return $res;
    }

    private function handle(Request $request, string $method, string $path, int $timeout): JsonResponse
    {
        $engine = app(FormsEngineController::class);
        if (($ctx = $this->call($engine, 'ensureFormsContext', $request)) !== null) {
            return $ctx;
        }
        if ($request->attributes->get('jdy2_delegate') !== null) {
            return response()->json(['code' => 'DELEGATION_IO_UNSUPPORTED', 'message' => '合作伙伴委托身份不能使用表单导入导出'], 403);
        }
        $validated = $request->validate(self::SCOPE_RULES);
        $systemId = (int) ($validated['system_id'] ?? 0);
        $columnId = (int) ($validated['column_id'] ?? 0);
        if ($systemId <= 0 || $columnId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '缺少 system_id / column_id'], 422);
        }
        $headers = $this->call($engine, 'resolvePublishAccessHeaders', $request, $validated);
        if ($headers instanceof JsonResponse) {
            return $headers;
        }
        if (! is_array($headers)) {
            return response()->json(['code' => 'FORM_IO_DENIED', 'message' => '无法确认你对这张表单的权限'], 403);
        }
        $headers['X-Jdy2-Io-Admin'] = $this->isAdmin($request, $headers, $systemId) ? '1' : '0';

        $url = rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/instances'.$path;
        // 转发体：调用方给的参数，栏目换成网关核对过的真实值（Jdy2FormsInstanceScope 已 merge 进 $request）
        $payload = array_merge($request->all(), ['definition_id' => (int) $validated['definition_id'], 'system_id' => $systemId, 'column_id' => $columnId]);
        /** @var \Illuminate\Http\Client\PendingRequest $client */
        $client = $this->call($engine, 'formsClient', $request, $headers);
        $client = $client->timeout($timeout)->acceptJson();
        try {
            /** @var ClientResponse $r */
            $r = $method === 'GET' ? $client->get($url, $payload) : $client->send($method, $url, ['json' => $payload]);
        } catch (\Throwable) {
            return response()->json(['code' => 'FORMS_UNAVAILABLE', 'message' => '表单服务暂时不可用，请稍后重试'], 502);
        }
        $json = $r->json();

        return response()->json(is_array($json) ? $json : ['code' => 'FORMS_BAD_RESPONSE', 'message' => '表单服务返回异常'], is_array($json) ? $r->status() : 502);
    }

    /** @param array<string, string> $headers */
    private function isAdmin(Request $request, array $headers, int $systemId): bool
    {
        if (($headers['X-Form-Is-Super-Admin'] ?? '0') === '1') {
            return true;
        }
        try {
            $denied = app(DesignableSystemAuthorizer::class)->authorize(
                (int) $request->attributes->get('company_id', 0),
                (int) $request->attributes->get('user_id', 0),
                $systemId
            );
        } catch (\Throwable) {
            return false;
        }

        return $denied === null;
    }

    /**
     * @param  array<string, mixed>  $data  forms-service 回包的 data（取表单名、栏目）
     * @param  array<string, mixed>  $diff
     */
    private function audit(Request $request, string $action, string $result, int $level, array $data, array $diff): void
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $systemId = (int) ($data['system_id'] ?? $request->input('system_id', 0));
        $columnId = (int) ($data['column_id'] ?? $request->input('column_id', 0));
        Jdy2LogSpool::record('audit', array_filter([
            'module' => 'forms',
            'action' => $action,
            'result' => $result,
            'side' => 'tenant',
            'level' => $level,
            'company_id' => $companyId,
            'actor_user_id' => (int) $request->attributes->get('user_id', 0),
            'actor_company_id' => $companyId,
            'target_type' => 'form',
            'target_id' => $systemId.':'.$columnId,
            'target_name' => isset($data['form_title']) ? mb_substr((string) $data['form_title'], 0, 120) : null,
            'method' => $request->getMethod(),
            'route' => '/'.ltrim($request->path(), '/'),
            'diff' => array_filter($diff, static fn ($v) => $v !== null),
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    private function call(FormsEngineController $engine, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(FormsEngineController::class, $method);

        return $m->invoke($engine, ...$args);
    }
}
