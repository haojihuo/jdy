<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2LogSpool;
use App\Support\Jdy2\LogCenterExport;
use App\Support\Jdy2\LogCenterGateway;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 日志中心网关桥（overlay 新增文件，平台后台 X2；契约 product/23 X2 / E3 / E5，设计 admin-plan/A3 §2.5 / §2.6）。
 *
 * 平台端（守卫 log_center 规则 + 这里再判 BillingContext::isPlatformAdmin：平台企业超管 / 管理员）：
 *   GET  /api/v1/platform/logs/{path}                 → log-service GET /api/v1/log/admin/{path}（login / audit / events / security / access，
 *                                                       以及 X1 以后加的 sys 类接口），query 原样，状态码与 body 原样
 *   POST /api/v1/platform/logs/exports                 建异步导出（L2：reason 必填 + confirm=true），先用同条件查 1 行校验
 *   GET  /api/v1/platform/logs/exports[/{id}[/download]]  自己的任务 / 状态 / 下载（下载记审计）
 * 企业端（登录即可，范围由网关强制）：
 *   GET  /api/v1/tenant/logs/context                   当前人的能力（角色、免费 / 完整版、可回看天数、各页能不能看）
 *   GET  /api/v1/tenant/logs/{login|my-login|audit|platform-ops}
 *   POST /api/v1/tenant/logs/exports、GET exports[/{id}[/download]]
 * 转给 log-service 的头全部由网关重拼（口令、X-Platform-Admin、X-User-Id、X-Company-Id、X-Real-Ip、X-Request-Id），
 * 浏览器带来的同名头一个都不带过去；用户的 Authorization 不转。委托会话一律 403。
 * LOG_CENTER_UI_ENABLED=false → 404；口令 / 地址没配、log-service 连不上 → 503 LOG_UNAVAILABLE。
 */
class LogCenterBridgeController extends Controller
{
    /** 平台端导出可带的筛选（= log-service AdminQueryController::FILTERS 的并集 + from/to） */
    private const PLATFORM_EXPORT_FILTERS = [
        'from', 'to', 'company_id', 'user_id', 'actor_company_id', 'ip', 'result', 'method', 'event', 'request_id', 'source', 'account',
        'fail_reason', 'side', 'module', 'action', 'target_type', 'target_id', 'level', 'type', 'severity', 'ref_service', 'endpoint',
    ];

    private const PLATFORM_EXPORT_KINDS = ['login', 'audit', 'events', 'security', 'access'];

    private const TENANT_EXPORT_KINDS = ['login', 'audit', 'platform-ops'];

    // ================================================================== 平台端

    public function platformQuery(Request $request, ?string $path = null): Response
    {
        if (($deny = $this->platformGate($request)) !== null) {
            return $deny;
        }
        $path = trim((string) $path, '/');
        if ($path === '' || preg_match(LogCenterGateway::PLATFORM_PATH, $path) !== 1 || str_contains($path, '..')) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if (! in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            return $this->error(405, 'HTTP_405', '不支持的请求方式');
        }
        $qs = $request->getQueryString();
        $res = LogCenterGateway::fetch($path, [], $this->actor($request, 'platform'), is_string($qs) ? $qs : null);

        return $this->relay($res);
    }

    public function platformExportCreate(Request $request): Response
    {
        if (($deny = $this->platformGate($request)) !== null) {
            return $deny;
        }
        $kind = (string) $request->input('kind', '');
        if (! in_array($kind, self::PLATFORM_EXPORT_KINDS, true)) {
            return $this->error(422, 'LOG_EXPORT_KIND_INVALID', '这类日志不支持导出');
        }
        if (($bad = $this->checkL2($request)) !== null) {
            return $bad;
        }
        $filters = [];
        foreach ((array) $request->input('filters', []) as $k => $v) {
            if (in_array($k, self::PLATFORM_EXPORT_FILTERS, true) && is_scalar($v) && trim((string) $v) !== '') {
                $filters[$k] = mb_substr(trim((string) $v), 0, 128);
            }
        }
        // 时间窗在建任务时定死（默认最近 7 天），翻页期间新进来的日志不会把页错开
        $tz = 'Asia/Shanghai';
        try {
            $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $tz) : CarbonImmutable::now($tz);
            $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $tz) : $to->subDays(7);
        } catch (Throwable) {
            return $this->error(422, 'LOG_TIME_INVALID', '时间格式不对');
        }
        $filters['from'] = $from->setTimezone($tz)->format('Y-m-d\TH:i:sP');
        $filters['to'] = $to->setTimezone($tz)->format('Y-m-d\TH:i:sP');

        return $this->createExport($request, 'platform', $kind, $kind, $filters, 0);
    }

    public function platformExportList(Request $request): Response
    {
        if (($deny = $this->platformGate($request)) !== null) {
            return $deny;
        }

        return $this->listExports($request, 'platform', 0);
    }

    public function platformExportShow(Request $request, string $id): Response
    {
        if (($deny = $this->platformGate($request)) !== null) {
            return $deny;
        }

        return $this->showExport($request, 'platform', 0, $id);
    }

    public function platformExportDownload(Request $request, string $id): Response
    {
        if (($deny = $this->platformGate($request)) !== null) {
            return $deny;
        }

        return $this->downloadExport($request, 'platform', 0, $id);
    }

    // ================================================================== 企业端

    public function tenantContext(Request $request): Response
    {
        if (($deny = $this->tenantGate($request)) !== null) {
            return $deny;
        }
        $plan = LogCenterGateway::tenantPlan($request);
        unset($plan['company_id'], $plan['user_id']);

        return $this->ok($plan + ['basic_days' => (int) config('jdy2_log_center.tenant.basic_days', 7), 'full_days' => (int) config('jdy2_log_center.tenant.full_days', 90)]);
    }

    public function tenantQuery(Request $request, string $kind): Response
    {
        if (($deny = $this->tenantGate($request)) !== null) {
            return $deny;
        }
        $plan = LogCenterGateway::tenantPlan($request);
        $built = LogCenterGateway::tenantQuery($kind, $plan, $request->query());
        if (isset($built['error'])) {
            [$s, $c, $m, $d] = $built['error'];

            return $this->error($s, $c, $m, $d);
        }
        [$endpoint, $q] = $built;
        $res = LogCenterGateway::fetch($endpoint, $q, $this->actor($request, 'tenant'));
        if (! $res['ok'] || ! is_array($res['body']) || ! is_array($res['body']['data']['items'] ?? null)) {
            return $this->relayError($res);
        }
        $data = $res['body']['data'];
        $data['items'] = LogCenterGateway::tenantItems($kind, $data['items']);
        $data['tier'] = $plan['tier'];
        $data['days'] = $plan['days'];

        return $this->ok($data);
    }

    public function tenantExportCreate(Request $request): Response
    {
        if (($deny = $this->tenantGate($request)) !== null) {
            return $deny;
        }
        $plan = LogCenterGateway::tenantPlan($request);
        $kind = (string) $request->input('kind', '');
        if (! in_array($kind, self::TENANT_EXPORT_KINDS, true)) {
            return $this->error(422, 'LOG_EXPORT_KIND_INVALID', '这类日志不支持导出');
        }
        if ($plan['tier'] !== 'full') {
            return $this->error(403, \App\Http\Middleware\EnforceBillingFeatures::CODE, '当前套餐未开通「操作日志」，升级套餐后可导出日志。',
                ['feature' => 'operationLog', 'name' => '操作日志', 'upgrade_to' => 'BASIC']);
        }
        if (! $plan['is_admin']) {
            return $this->error(403, 'TENANT_LOG_FORBIDDEN', '只有企业超级管理员 / 管理员可以导出日志。');
        }
        if (($bad = $this->checkL2($request)) !== null) {
            return $bad;
        }
        $input = array_filter((array) $request->input('filters', []), static fn ($v) => is_scalar($v));
        unset($input['page'], $input['per_page']);
        $built = LogCenterGateway::tenantQuery($kind, $plan, $input);
        if (isset($built['error'])) {
            [$s, $c, $m, $d] = $built['error'];

            return $this->error($s, $c, $m, $d);
        }
        [$endpoint, $q] = $built;
        unset($q['page'], $q['per_page']);

        return $this->createExport($request, 'tenant', $kind, $endpoint, $q, $plan['company_id']);
    }

    public function tenantExportList(Request $request): Response
    {
        if (($deny = $this->tenantGate($request)) !== null) {
            return $deny;
        }

        return $this->listExports($request, 'tenant', GatewayIdentity::companyId($request));
    }

    public function tenantExportShow(Request $request, string $id): Response
    {
        if (($deny = $this->tenantGate($request)) !== null) {
            return $deny;
        }

        return $this->showExport($request, 'tenant', GatewayIdentity::companyId($request), $id);
    }

    public function tenantExportDownload(Request $request, string $id): Response
    {
        if (($deny = $this->tenantGate($request)) !== null) {
            return $deny;
        }

        return $this->downloadExport($request, 'tenant', GatewayIdentity::companyId($request), $id);
    }

    // ================================================================== 导出公共

    /** @param  array<string, mixed>  $query  发给 log-service 的完整条件（不含 page / per_page） */
    private function createExport(Request $request, string $scope, string $kind, string $endpoint, array $query, int $companyId): Response
    {
        $uid = GatewayIdentity::userId($request);
        if (LogCenterExport::activeCount($scope, $uid, $companyId) >= (int) config('jdy2_log_center.export.max_active_per_user', 2)) {
            return $this->error(429, 'LOG_EXPORT_BUSY', '你还有导出任务在进行中，完成后再试。');
        }
        $actor = $this->actor($request, $scope);
        // 先用同样的条件查 1 行：条件不合法（时间跨度、IP 格式……）立刻报错，不建任务；同时拿到总数
        $probe = LogCenterGateway::fetch($endpoint, $query + ['page' => 1, 'per_page' => 1], $actor);
        if (! $probe['ok'] || ! is_array($probe['body'])) {
            return $this->relayError($probe);
        }
        $total = (int) ($probe['body']['data']['total'] ?? 0);
        $display = $query;
        if (isset($display['account'])) {
            $display['account'] = self::maskAccount((string) $display['account']);
        }
        $reason = trim((string) $request->input('reason'));
        $job = LogCenterExport::create([
            'scope' => $scope,
            'kind' => $kind,
            'endpoint' => $endpoint,
            'query' => $query,
            'filters' => $display,
            'owner_user_id' => $uid,
            'company_id' => $companyId,
            'actor' => $actor,
            'reason' => $reason,
        ]);
        $job['total'] = $total;

        Jdy2LogSpool::record('audit', [
            'side' => $scope === 'platform' ? 'platform' : 'tenant',
            'company_id' => $scope === 'tenant' ? $companyId : null,
            'module' => 'log',
            'action' => 'log.export_request',
            'result' => 'success',
            'level' => 2,
            'reason' => mb_substr($reason, 0, 200),
            'actor_user_id' => $uid,
            'actor_company_id' => GatewayIdentity::companyId($request),
            'target_type' => 'log_export',
            'target_id' => $job['id'],
            'target_name' => $kind,
            'method' => 'POST',
            'route' => $request->path(),
            'status' => 202,
            'diff' => ['kind' => $kind, 'filters' => $display, 'total' => $total, 'max_rows' => $job['max_rows']],
        ]);

        $this->runAfterResponse($job['id']);

        return $this->ok(LogCenterExport::present($job), 202);
    }

    private function listExports(Request $request, string $scope, int $companyId): Response
    {
        $items = LogCenterExport::listFor($scope, GatewayIdentity::userId($request), $companyId);
        foreach ($items as $job) {
            if (LogCenterExport::isStale($job)) {
                $this->runAfterResponse($job['id']);
            }
        }

        return $this->ok(['items' => array_map([LogCenterExport::class, 'present'], $items), 'total' => count($items)]);
    }

    private function showExport(Request $request, string $scope, int $companyId, string $id): Response
    {
        $job = LogCenterExport::find($id);
        if ($job === null || ! LogCenterExport::owns($job, $scope, GatewayIdentity::userId($request), $companyId)) {
            return $this->error(404, 'LOG_EXPORT_NOT_FOUND', '导出任务不存在或已过期');
        }
        if (LogCenterExport::isStale($job)) {
            $this->runAfterResponse($id);
        }

        return $this->ok(LogCenterExport::present($job));
    }

    private function downloadExport(Request $request, string $scope, int $companyId, string $id): Response
    {
        $job = LogCenterExport::find($id);
        if ($job === null || ! LogCenterExport::owns($job, $scope, GatewayIdentity::userId($request), $companyId)) {
            return $this->error(404, 'LOG_EXPORT_NOT_FOUND', '导出任务不存在或已过期');
        }
        $file = LogCenterExport::csvPath($id);
        if (($job['status'] ?? '') !== 'done' || ! is_file($file)) {
            return $this->error(409, 'LOG_EXPORT_NOT_READY', ($job['status'] ?? '') === 'expired' ? '文件已过期，请重新导出' : '文件还没生成好');
        }
        Jdy2LogSpool::record('audit', [
            'side' => $scope === 'platform' ? 'platform' : 'tenant',
            'company_id' => $scope === 'tenant' ? $companyId : null,
            'module' => 'log',
            'action' => 'log.export_download',
            'result' => 'success',
            'level' => 2,
            'actor_user_id' => GatewayIdentity::userId($request),
            'actor_company_id' => GatewayIdentity::companyId($request),
            'target_type' => 'log_export',
            'target_id' => $id,
            'target_name' => (string) ($job['kind'] ?? ''),
            'method' => 'GET',
            'route' => $request->path(),
            'status' => 200,
            'diff' => ['rows' => (int) ($job['rows'] ?? 0)],
        ]);
        $name = 'logs-'.preg_replace('/[^a-z-]/', '', (string) ($job['kind'] ?? 'x')).'-'.date('Ymd-His', (int) ($job['created_at'] ?? time())).'.csv';
        $resp = new BinaryFileResponse($file, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
        $resp->setContentDisposition('attachment', $name);

        return $resp;
    }

    /** L2 确认：reason 2–200 字、confirm=true */
    private function checkL2(Request $request): ?Response
    {
        $reason = trim((string) $request->input('reason', ''));
        $len = mb_strlen($reason);
        if ($len < 2 || $len > 200) {
            return $this->error(422, 'LOG_EXPORT_REASON_REQUIRED', '导出日志属于敏感操作，请填写导出原因（2–200 字）。');
        }
        if ($request->input('confirm') !== true && $request->input('confirm') !== 1 && $request->input('confirm') !== '1' && $request->input('confirm') !== 'true') {
            return $this->error(422, 'LOG_EXPORT_CONFIRM_REQUIRED', '请先确认导出。');
        }

        return null;
    }

    private function runAfterResponse(string $id): void
    {
        app()->terminating(static function () use ($id): void {
            LogCenterExport::run($id);
        });
    }

    private static function maskAccount(string $v): string
    {
        $v = trim($v);
        if (mb_strlen($v) <= 3) {
            return mb_substr($v, 0, 1).'**';
        }

        return mb_substr($v, 0, 3).'****'.(preg_match('/^\+?\d{7,}$/', $v) === 1 ? substr($v, -4) : '');
    }

    // ================================================================== 门禁 / 公共

    private function platformGate(Request $request): ?Response
    {
        if (! LogCenterGateway::enabled()) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if (($r = $this->identityGate($request)) !== null) {
            return $r;
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            Log::warning('jdy2_log_center.denied', ['company_id' => GatewayIdentity::companyId($request), 'user_id' => GatewayIdentity::userId($request), 'path' => $request->path()]);

            return $this->error(403, 'PLATFORM_ONLY', '只有平台企业的管理员可以查看日志中心。');
        }
        if (! LogCenterGateway::configured()) {
            return $this->unavailable('log center not configured');
        }

        return null;
    }

    private function tenantGate(Request $request): ?Response
    {
        if (! LogCenterGateway::enabled() || ! (bool) config('jdy2_log_center.tenant.enabled', true)) {
            return $this->error(404, 'HTTP_404', '资源不存在');
        }
        if (($r = $this->identityGate($request)) !== null) {
            return $r;
        }
        if (! LogCenterGateway::configured()) {
            return $this->unavailable('log center not configured');
        }

        return null;
    }

    private function identityGate(Request $request): ?Response
    {
        if (GatewayIdentity::companyId($request) <= 0 || GatewayIdentity::userId($request) <= 0) {
            return $this->error(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业。');
        }
        if ($request->attributes->get('jdy2_delegate') !== null) {
            return $this->error(403, 'DELEGATE_FORBIDDEN', '委托身份不能查看日志。');
        }

        return null;
    }

    /** @return array{user_id: int, company_id: int, ip: string, request_id: string, scope: string} */
    private function actor(Request $request, string $scope): array
    {
        $rid = $request->attributes->get(\App\Http\Middleware\Jdy2AuditTap::ATTR_REQUEST_ID);
        if (! is_string($rid) || $rid === '') {
            $rid = (string) $request->headers->get('X-Request-Id', '');
        }

        return [
            'user_id' => GatewayIdentity::userId($request),
            'company_id' => GatewayIdentity::companyId($request),
            'ip' => (string) $request->ip(),
            'request_id' => $rid,
            'scope' => $scope,
        ];
    }

    /** @param  array{ok: bool, status: int, body: mixed, raw: string, headers: array<string, string>}  $res */
    private function relay(array $res): Response
    {
        $status = $res['status'];
        if (in_array($status, [502, 503, 504], true) && ! is_array(json_decode($res['raw'], true))) {
            return $this->unavailable('upstream '.$status);
        }
        if (in_array($status, [401, 403], true)) {
            // 口令 / 头不对是网关配置问题（用户是否平台管理员网关已判过），不让前端当成「没权限」
            Log::error('jdy2_log_center.upstream_rejected', ['status' => $status]);

            return $this->unavailable('upstream rejected');
        }
        $out = response($res['raw'], $status);
        foreach ($res['headers'] as $h => $v) {
            $out->headers->set($h, $v);
        }
        if (! $out->headers->has('Content-Type')) {
            $out->headers->set('Content-Type', 'application/json');
        }
        $out->headers->set('Cache-Control', 'no-store');

        return $out;
    }

    /** log-service 回了错：4xx 的 {code,message} 原样给前端（如 LOG_RANGE_TOO_WIDE），其余按不可用 */
    private function relayError(array $res): Response
    {
        $body = $res['body'];
        if ($res['status'] >= 400 && $res['status'] < 500 && is_array($body) && isset($body['code'])) {
            $status = in_array($res['status'], [401, 403], true) ? 502 : $res['status']; // 口令 / 头不对是网关配置问题，不让前端当成「没权限」
            if ($status === 502) {
                Log::error('jdy2_log_center.upstream_rejected', ['status' => $res['status'], 'code' => (string) $body['code']]);

                return $this->unavailable('upstream rejected');
            }

            return $this->error($status, (string) $body['code'], (string) ($body['message'] ?? '查询失败'), $body['data'] ?? null);
        }

        return $this->unavailable('upstream '.$res['status']);
    }

    private function unavailable(string $reason): Response
    {
        Log::warning('jdy2_log_center.unavailable', ['reason' => mb_substr($reason, 0, 300)]);

        return $this->error(503, 'LOG_UNAVAILABLE', '日志服务暂时不可用，请稍后再试。');
    }

    private function ok(mixed $data, int $status = 200): Response
    {
        return response()->json(['code' => 'OK', 'message' => '', 'data' => $data], $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
    }

    private function error(int $status, string $code, string $message, mixed $data = null): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
