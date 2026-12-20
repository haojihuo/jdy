<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\AuthMeCache;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2DelegationAuditSpool;
use App\Support\Jdy2\Jdy2DelegationColumns;
use App\Support\Jdy2\Jdy2DelegationFiles;
use App\Support\Jdy2\Jdy2DelegationMasker;
use App\Support\Jdy2\Jdy2DelegationPartnerClient;
use App\Support\Jdy2\Jdy2DelegationRoutes;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：委托 token 的网关闸门（P5 §2、§3.6、§5、§7；契约 §7）。
 * 由 Jdy2DelegationServiceProvider 推进 api 组，并写进 middlewarePriority 排在鉴权（及 A 包守卫）之后。
 *
 * 怎么认出委托请求：users-service 对委托 token 的 /auth/me 返回体多一个 delegate 块，鉴权中间件把整个返回体放在
 * attributes 的 jdy2_me 里。没有这个块 = 普通会话：只把客户端伪造的 X-Delegate-* 头剥掉，其余什么都不做。
 *
 * 委托请求依次过：
 *   1. 身份一致：token 的用户 = 委托块里的真实用户，token 的企业 = 委托目标企业（否则 403，防横向越权）；
 *   2. 委托上下文：向 partner-service 取范围、敏感字段、付款方（缓存 30 秒）。partner 不可用且没缓存 → 503（fail-closed：
 *      宁可让伙伴暂时干不了活，也不能在不知道范围的情况下放行）；委托已无效 → 401；
 *      写 attribute jdy2_delegate（I 包 PartnerBridge、活跃打点、出站头都读它）；
 *   3. 路由白名单（默认拒绝，见 Jdy2DelegationRoutes）；
 *   4. 表单实例接口：按「定义真正所属的栏目」（不信请求参数）核「栏目 × 操作」，敏感字段的筛选只许 eq；
 *      数据维护的写操作：取前镜像 → 同步登记到 partner 变更账本（失败就拒绝这次写）→ 转发 → 补后镜像；
 *   5. 响应：敏感字段打码、组织目录打码、系统列表裁到范围；
 *   6. 每个请求（含被拒的）写一行审计 spool，命令 jdy2:delegation-audit-flush 每分钟投给 partner。
 *
 * 第二批 W2 加固（F §5 编号）：
 *   16  转发前先探审计 spool 能不能写，写不了 → 503 DELEGATION_AUDIT_UNAVAILABLE（委托请求 fail-closed；普通请求不受影响）；
 *    9  生产委托的栏目树 / 栏目列表（tree、visible-tree、columns）在网关按委托范围裁剪，认不出格式的 2xx 响应一律不给；
 *   12  生产委托对流程表单（flow_form）以 submit_mode=submit 保存（新增或草稿转提交 / 退回重提）会在 forms-service 里
 *       直接启动审批，与 approval-runtime/start 同样拒绝；栏目类型查不到时拒绝（fail-closed）；
 *   14  「企业有生效委托」的标记改为落盘（Jdy2DelegationActiveStore），不再只在缓存里。
 */
class Jdy2DelegationGuard
{
    public const ATTR = 'jdy2_delegate';

    /** 发往 forms-service 的 X-Form-* 由出站中间件按这个改写（值 = 本栏目授权的操作列表） */
    public const ATTR_FORM_OPS = 'jdy2_delegate_form_ops';

    /** 本中间件自己取镜像时带的标记：出站中间件见到它就不改写 X-Form-*（取镜像要看全量字段），并把它删掉 */
    public const BYPASS_HEADER = 'X-Jdy2-Delegation-Mirror';

    public const INBOUND_HEADERS = ['X-Delegate-Id', 'X-Real-User-Id', 'X-Delegate-Mode', 'X-Delegate-Payer-Company-Id'];

    public function handle(Request $request, Closure $next): Response
    {
        // 客户端带来的同名头一律丢掉：下游有的代理（org、data-factory）会把入站头原样转发
        foreach (self::INBOUND_HEADERS as $h) {
            $request->headers->remove($h);
        }
        if (config('atomic.mode') !== 'remote') {
            return $next($request);
        }

        $me = $request->attributes->get('jdy2_me');
        $block = is_array($me) && is_array($me['delegate'] ?? null) ? $me['delegate'] : null;
        if ($block === null) {
            GatewayIdentity::orderBroken($request, 'Jdy2DelegationGuard');

            return $next($request);
        }

        $started = microtime(true);
        $requestId = $this->requestId($request);
        $path = GatewayIdentity::apiPath($request) ?? $request->path();
        $userId = GatewayIdentity::userId($request);
        $companyId = GatewayIdentity::companyId($request);
        $delegationId = (int) ($block['delegation_id'] ?? 0);
        $realUserId = (int) ($block['real_user_id'] ?? 0);
        $targetCompanyId = (int) ($block['target_company_id'] ?? 0);
        $mode = (string) ($block['mode'] ?? '');

        $base = [
            'request_id' => $requestId,
            'delegation_id' => $delegationId,
            'real_user_id' => $userId,
            'company_id' => $companyId,
            'mode' => $mode,
        ];

        // W2 / F §5-16：留不下审计就不放行委托请求（这一行写不进 spool，响应里明说原因，运维据日志排查磁盘 / 权限）
        if (! Jdy2DelegationAuditSpool::writable()) {
            Log::critical('jdy2.delegation.audit_unavailable_denied', $base + ['path' => $path]);

            return $this->error(503, 'DELEGATION_AUDIT_UNAVAILABLE', '委托操作日志暂时无法记录，为保证可追溯，本次操作未执行，请稍后重试')
                ->header('Retry-After', '30');
        }

        if ($delegationId <= 0 || $userId <= 0 || $realUserId !== $userId || $targetCompanyId <= 0
            || $companyId !== $targetCompanyId || ! in_array($mode, ['sandbox', 'production'], true)) {
            return $this->finish($request, $base, $path, $started, $this->error(403, 'DELEGATION_CONTEXT_MISMATCH', '委托会话与当前企业不一致'));
        }

        $ctx = Jdy2DelegationPartnerClient::context($delegationId, $userId, $companyId, (int) ($block['scope_version'] ?? 0));
        if ($ctx === Jdy2DelegationPartnerClient::UNAVAILABLE) {
            return $this->finish($request, $base, $path, $started,
                $this->error(503, 'DELEGATION_CONTEXT_UNAVAILABLE', '委托服务暂时不可用，请稍后重试')->header('Retry-After', '5'));
        }
        if (empty($ctx['valid'])) {
            // 委托已结束 / 暂停 / 被改派：把这枚 token 的鉴权缓存也丢掉，下一次请求直接去 users-service 复查
            AuthMeCache::forget((string) $request->header('Authorization', ''));

            return $this->finish($request, $base, $path, $started,
                $this->error(401, 'DELEGATION_INVALID', '委托已结束或已暂停，请回到委托工作台重新进入', ['reason' => $ctx['reason'] ?? null]));
        }
        $ctxCompany = (int) ($ctx['target_company_id'] ?? 0);
        if (($ctxCompany > 0 && $ctxCompany !== $companyId) || (string) ($ctx['mode'] ?? $mode) !== $mode
            || (int) ($ctx['delegation_id'] ?? $delegationId) !== $delegationId) {
            return $this->finish($request, $base, $path, $started, $this->error(403, 'DELEGATION_CONTEXT_MISMATCH', '委托会话与当前企业不一致'));
        }

        $request->attributes->set(self::ATTR, [
            'delegation_id' => $delegationId,
            'delegation_no' => (string) ($ctx['delegation_no'] ?? $block['delegation_no'] ?? ''),
            'real_user_id' => $userId,
            'partner_subject_id' => (int) ($ctx['partner_subject_id'] ?? $block['partner_subject_id'] ?? 0),
            'target_company_id' => $companyId,
            'mode' => $mode,
            'scopes' => is_array($ctx['scopes'] ?? null) ? $ctx['scopes'] : [],
            'payer_company_id' => (int) ($ctx['payer_company_id'] ?? 0),
            'staff_role' => (string) ($ctx['staff_role'] ?? $block['role'] ?? ''),
        ]);
        if ($mode === 'production') {
            // 设计锁据此在 partner-service 不可用时对这家企业 fail-closed
            Jdy2DelegationPartnerClient::markActiveDelegation($companyId);
        }

        $decision = Jdy2DelegationRoutes::decide($request, $path, $ctx);
        if ($decision['decision'] === 'deny') {
            return $this->finish($request, $base, $path, $started, $this->error(403, $decision['code'], $decision['message']));
        }

        if ($decision['decision'] === 'forms') {
            return $this->forms($request, $next, $ctx, $base, $path, $started);
        }

        if ($mode === 'production') {
            $sid = (int) ($decision['system_id'] ?? 0);
            if (! empty($decision['require_system']) && $sid <= 0) {
                return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '请指定委托范围内的系统'));
            }
            if ($sid > 0) {
                $cid = (int) ($decision['column_id'] ?? 0);
                $ok = $cid > 0 ? $this->columnOps($ctx, $sid, $cid) !== [] : in_array($sid, $this->scopeSystemIds($ctx), true);
                if (! $ok) {
                    return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '该系统或栏目不在委托范围内'));
                }
            }
            $check = (string) ($decision['check'] ?? '');
            if ($check === 'display_fields' && ($denied = $this->checkDisplayFields($request, $ctx)) !== null) {
                return $this->finish($request, $base, $path, $started, $denied);
            }
            if ($check === 'oss_file' && ! Jdy2DelegationFiles::allows((int) $base['delegation_id'], (int) ($decision['file_id'] ?? 0))) {
                return $this->finish($request, $base + ['object_type' => 'oss_file', 'object_id' => (string) ($decision['file_id'] ?? '')], $path, $started,
                    $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '该文件不属于委托范围内的数据'));
            }
        }

        $response = $next($request);
        if ($mode === 'production') {
            $check = (string) ($decision['check'] ?? '');
            if ($check === 'columns') {
                // W2 / F §5-9：不再只靠 company-service 按 X-Delegate-Id 裁剪
                $keep = Jdy2DelegationColumns::scopeColumnIds($ctx, (int) ($decision['system_id'] ?? 0));
                $response = $this->rewriteJson($response, static fn ($d) => Jdy2DelegationColumns::trim($d, $keep), true);
            }
            if ($check === 'oss_upload' && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $up = $this->decode($response);
                Jdy2DelegationFiles::remember((int) $base['delegation_id'], [(int) ($up['id'] ?? $up['data']['id'] ?? 0)]);
            }
            if ($check === 'data_sources') {
                $sid = (int) ($decision['system_id'] ?? 0);
                $response = $this->rewriteJson($response, fn ($d) => $this->filterColumns($d, $ctx, $sid));
            }
        }
        $filter = (string) ($decision['filter'] ?? '');
        if ($filter === 'org') {
            $response = $this->rewriteJson($response, static fn ($d) => Jdy2DelegationMasker::maskOrg($d));
        } elseif ($filter === 'systems' && $mode === 'production') {
            $allowed = $this->scopeSystemIds($ctx);
            $response = $this->rewriteJson($response, fn ($d) => $this->filterSystems($d, $allowed));
        }

        return $this->finish($request, $base, $path, $started, $response);
    }

    /**
     * 表单实例接口。
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $base
     */
    private function forms(Request $request, Closure $next, array $ctx, array $base, string $path, float $started): Response
    {
        $mode = (string) $base['mode'];
        $definitionId = (int) $request->input('definition_id', 0);
        if ($definitionId <= 0) {
            return $this->finish($request, $base, $path, $started, $this->error(422, 'VALIDATION_FAILED', 'definition_id 必填'));
        }
        $scope = Jdy2FormsGuardSupport::definitionScope($request, $definitionId);
        if ($scope instanceof JsonResponse) {
            return $this->finish($request, $base, $path, $started, $scope);
        }
        $systemId = $scope['system_id'];
        $columnId = $scope['column_id'];
        $base += ['system_id' => $systemId, 'column_id' => $columnId, 'definition_id' => $definitionId];

        $method = strtoupper($request->getRealMethod());
        $isLines = str_starts_with($path, 'forms/instances/subform-lines');
        $op = match (true) {
            in_array($method, ['GET', 'HEAD'], true), $path === 'forms/instances/query' => 'view',
            $isLines => 'update',
            $method === 'POST' => 'create',
            $method === 'PATCH' => 'update',
            $method === 'DELETE' => 'delete',
            default => '',
        };
        if ($op === '') {
            return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::ROUTE_FORBIDDEN, '不支持的操作'));
        }

        if ($mode === 'sandbox') {
            if (Jdy2DelegationRoutes::isReferenceOnly($ctx, $systemId) && $op !== 'view') {
                return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '该系统是只读引用，委托里不能修改'));
            }
            $ops = ['view', 'create', 'update', 'delete'];
        } else {
            $ops = $this->columnOps($ctx, $systemId, $columnId);
            if (! in_array($op, $ops, true)) {
                return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '该栏目的此项操作不在委托范围内', ['op' => $op]));
            }
        }
        $request->attributes->set(self::ATTR_FORM_OPS, $ops);
        // 和 Jdy2FormsInstanceScope 一样：后面的权限计算和转发都用真实栏目
        $request->merge(['system_id' => $systemId, 'column_id' => $columnId]);

        $rules = $this->sensitiveRules($ctx, $systemId, $columnId);
        if ($op === 'view' && ($why = Jdy2DelegationMasker::queryViolation($request->all(), $rules)) !== null) {
            return $this->finish($request, $base, $path, $started, $this->error(422, 'DELEGATION_SENSITIVE_FILTER', $why));
        }

        // W2 / F §5-12：流程表单「提交」会在 forms-service 里直接启动审批（新增 submit、草稿转提交、退回 / 撤回后重提），
        // 委托人不能当发起人，和 approval-runtime/start 一样拒绝；只能存草稿，由企业成员提交。沙箱试填不限。
        if ($mode === 'production' && in_array($op, ['create', 'update'], true) && ! $isLines
            && strtolower(trim((string) $request->input('submit_mode', ''))) === 'submit') {
            $type = Jdy2DelegationColumns::nodeType($request, (int) $base['company_id'], (int) $base['real_user_id'], (int) $base['delegation_id'], $systemId, $columnId);
            if ($type === null) {
                return $this->finish($request, $base, $path, $started, $this->error(503, 'DELEGATION_COLUMN_TYPE_UNAVAILABLE', '暂时无法确认该栏目是否为流程表单，本次提交未执行，请稍后重试'));
            }
            if ($type !== 'form') {
                return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::ROUTE_FORBIDDEN,
                    '流程表单提交会发起审批，委托身份不能发起；请保存为草稿，由企业成员提交', ['node_type' => $type]));
            }
        }

        $mirror = $mode === 'production' && $op !== 'view';
        $changeId = 0;
        $instanceId = (string) $request->input('mongo_instance_id', '');
        $delegationId = (int) $base['delegation_id'];

        if ($mirror && $op === 'delete' && ! $isLines) {
            $limit = (int) ($ctx['scopes']['data']['bulk_delete_confirm'] ?? 50);
            if ($limit > 0 && $this->deleteCount($delegationId) >= $limit) {
                return $this->finish($request, $base, $path, $started, $this->error(409, 'DELEGATION_BULK_DELETE_CONFIRM_REQUIRED',
                    "本委托一小时内已删除 {$limit} 条，继续删除需要企业确认（委托详情里调整阈值）", ['limit' => $limit]));
            }
        }

        // 写附件 / 图片字段：值里的文件 id 必须是本委托上传过或读到过的（X2 / R1 P1-1：防止把别处的文件 id 塞进附件字段再读回来）
        if ($mode === 'production' && in_array($op, ['create', 'update'], true)) {
            $keys = $this->fileFieldKeys($request, $systemId, $definitionId);
            $ids = $keys === null ? [] : Jdy2DelegationFiles::harvest($request->all(), $keys);
            if ($keys === null && $this->bodyHasFileLike($request->all())) {
                return $this->finish($request, $base, $path, $started, $this->error(503, 'DELEGATION_FILE_CHECK_UNAVAILABLE', '暂时无法核对附件字段，请稍后重试'));
            }
            foreach ($ids as $fid) {
                if (! Jdy2DelegationFiles::allows($delegationId, $fid)) {
                    return $this->finish($request, $base, $path, $started, $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED,
                        '附件里有不属于本委托可用范围的文件，请重新打开这条记录或重新上传后再保存', ['file_id' => $fid]));
                }
            }
        }

        if ($mirror) {
            $before = null;
            if ($op !== 'create') {
                $before = $this->snapshot($request, $systemId, $definitionId, $instanceId);
                if (! is_array($before)) {
                    // 取不到前镜像就无法回滚：拒绝（fail-closed）
                    return $this->finish($request, $base, $path, $started, $this->error(503, 'DELEGATION_CHANGE_LOG_UNAVAILABLE', '无法记录修改前的数据，本次修改未执行，请稍后重试'));
                }
            }
            $id = Jdy2DelegationPartnerClient::recordChange([
                'request_id' => $base['request_id'],
                'delegation_id' => $delegationId,
                'user_id' => (int) $base['real_user_id'],
                'company_id' => (int) $base['company_id'],
                'system_id' => $systemId,
                'column_id' => $columnId,
                'definition_id' => $definitionId,
                'instance_id' => $instanceId !== '' ? $instanceId : null,
                'op' => $op === 'create' ? 'create' : ($op === 'delete' && ! $isLines ? 'delete' : 'update'),
                'before' => $before,
                'batch_id' => $this->batchId($request),
            ]);
            if ($id === null) {
                return $this->finish($request, $base, $path, $started, $this->error(503, 'DELEGATION_CHANGE_LOG_UNAVAILABLE', '变更账本暂时不可用，本次修改未执行，请稍后重试'));
            }
            $changeId = $id;
        }

        $response = $next($request);
        $status = $response->getStatusCode();

        if ($mirror && $changeId > 0) {
            $ok = $status >= 200 && $status < 300;
            $after = null;
            if ($ok && $op === 'create') {
                $created = $this->decode($response);
                $instanceId = (string) ($created['mongo_instance_id'] ?? $created['data']['mongo_instance_id'] ?? '');
            }
            if ($ok && ! ($op === 'delete' && ! $isLines) && $instanceId !== '') {
                $after = $this->snapshot($request, $systemId, $definitionId, $instanceId);
            }
            $body = ['status' => $ok ? 'applied' : 'failed', 'after' => $after, 'instance_id' => $instanceId !== '' ? $instanceId : null, 'http_status' => $status];
            if (! Jdy2DelegationPartnerClient::finishChange($changeId, $body)) {
                Jdy2DelegationAuditSpool::retryChange($changeId, $body);
            }
            if ($ok && $op === 'delete' && ! $isLines) {
                $this->bumpDeleteCount($delegationId);
            }
        }

        if ($mode === 'production' && $op === 'view' && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            // 范围内表单的附件 / 图片字段里出现的文件，委托人才能打开（见 Jdy2DelegationFiles）：
            // 只看读响应、只看定义里的文件类型字段、敏感字段不收
            $seen = $this->decode($response);
            $keys = $seen !== null ? $this->fileFieldKeys($request, $systemId, $definitionId) : null;
            if ($seen !== null && $keys !== null) {
                Jdy2DelegationFiles::remember($delegationId, Jdy2DelegationFiles::harvest($seen, $keys, array_fill_keys(array_map('strval', array_keys($rules)), true)));
            }
        }
        if ($rules !== []) {
            $response = $this->rewriteJson($response, static fn ($d) => Jdy2DelegationMasker::maskTree($d, $rules));
        }

        return $this->finish($request, $base + ['object_type' => 'form_instance', 'object_id' => $instanceId], $path, $started, $response);
    }

    /**
     * 表单定义里附件 / 图片字段的键；读定义走 forms-service（企业号取自登录态，带 BYPASS 标记不受委托 X-Form-* 限制）。
     *
     * @return array<string, true>|null 读不到定义时 null
     */
    private function fileFieldKeys(Request $request, int $systemId, int $definitionId): ?array
    {
        [$companyId] = Jdy2FormsGuardSupport::context($request);

        return Jdy2DelegationFiles::fileFieldKeys($companyId, $systemId, $definitionId, function () use ($request, $systemId, $definitionId) {
            try {
                $r = Http::timeout(10)->acceptJson()
                    ->withHeaders(Jdy2FormsGuardSupport::formsHeaders($request, $systemId) + [self::BYPASS_HEADER => '1'])
                    ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/designer/definitions', ['definition_id' => $definitionId]);
            } catch (Throwable $e) {
                Log::warning('jdy2.delegation.definition_fetch_failed', ['error' => $e->getMessage()]);

                return null;
            }
            $json = $r->json();

            return $r->successful() && is_array($json) ? ($json['data'] ?? null) ?? $json : null;
        });
    }

    /** 读不到定义时的兜底：请求体里有没有「像文件」的值（带 id 的对象列表），有就不放行这次写 */
    private function bodyHasFileLike(mixed $data, int $depth = 0): bool
    {
        if (! is_array($data) || $depth > 8) {
            return false;
        }
        foreach ($data as $v) {
            if (is_array($v) && array_is_list($v) && $v !== [] && is_array($v[0]) && isset($v[0]['id'])) {
                return true;
            }
            if (is_array($v) && $this->bodyHasFileLike($v, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /** 直接向 forms-service 取一条实例的全量（不受委托的 X-Form-* 限制，带 BYPASS 标记）。取不到返回 null。 */
    private function snapshot(Request $request, int $systemId, int $definitionId, string $instanceId): ?array
    {
        if ($instanceId === '') {
            return null;
        }
        try {
            $r = Http::timeout(10)->acceptJson()
                ->withHeaders(Jdy2FormsGuardSupport::formsHeaders($request, $systemId) + [self::BYPASS_HEADER => '1'])
                ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/instances/detail', [
                    'definition_id' => $definitionId,
                    'mongo_instance_id' => $instanceId,
                ]);
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.snapshot_failed', ['error' => $e->getMessage()]);

            return null;
        }
        $json = $r->json();

        return $r->successful() && is_array($json) ? $json : null;
    }

    /**
     * 显示字段（选择数据组件）：forms 优先按 definition_id 定位，所以有 definition_id 时问 forms 它真正属于哪个栏目；
     * 没有就必须同时给 system_id + column_id。最终栏目不在委托范围（至少 view）→ 403；参数不够判断 → 403（拿不准就拒绝）。
     */
    private function checkDisplayFields(Request $request, array $ctx): ?JsonResponse
    {
        $definitionId = (int) $request->query('definition_id', 0);
        $systemId = (int) $request->query('system_id', 0);
        $columnId = (int) $request->query('column_id', 0);
        if ($definitionId > 0) {
            $scope = Jdy2FormsGuardSupport::definitionScope($request, $definitionId);
            if ($scope instanceof JsonResponse) {
                return $scope;
            }
            if (($systemId > 0 && $systemId !== $scope['system_id']) || ($columnId > 0 && $columnId !== $scope['column_id'])) {
                return $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '表单与所给栏目不一致');
            }
            [$systemId, $columnId] = [$scope['system_id'], $scope['column_id']];
        }
        if ($systemId <= 0 || $columnId <= 0 || ! in_array('view', $this->columnOps($ctx, $systemId, $columnId), true)) {
            return $this->error(403, Jdy2DelegationRoutes::SCOPE_DENIED, '数据源表单不在委托范围内');
        }

        return null;
    }

    /** 数据源列表只留范围内（有 view）的栏目；认不出栏目的条目一律去掉 */
    private function filterColumns(mixed $data, array $ctx, int $systemId, int $depth = 0): mixed
    {
        if (! is_array($data) || $depth > 6) {
            return $data;
        }
        if (array_is_list($data)) {
            $out = [];
            foreach ($data as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (array_is_list($row)) {
                    $out[] = $this->filterColumns($row, $ctx, $systemId, $depth + 1);

                    continue;
                }
                $cid = (int) ($row['column_id'] ?? $row['columnId'] ?? 0);
                $sid = (int) ($row['system_id'] ?? $row['systemId'] ?? $systemId);
                if ($cid > 0 && in_array('view', $this->columnOps($ctx, $sid, $cid), true)) {
                    $out[] = $row;
                }
            }

            return $out;
        }
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->filterColumns($v, $ctx, $systemId, $depth + 1);
            }
        }

        return $data;
    }

    /** @return list<int> */
    private function scopeSystemIds(array $ctx): array
    {
        $ids = [];
        foreach ((array) ($ctx['scopes']['data']['systems'] ?? []) as $s) {
            if (is_array($s) && (int) ($s['system_id'] ?? 0) > 0) {
                $ids[] = (int) $s['system_id'];
            }
        }

        return $ids;
    }

    /** @return list<string> 该栏目授权的操作；不在范围 = [] */
    private function columnOps(array $ctx, int $systemId, int $columnId): array
    {
        foreach ((array) ($ctx['scopes']['data']['systems'] ?? []) as $s) {
            if (! is_array($s) || (int) ($s['system_id'] ?? 0) !== $systemId) {
                continue;
            }
            foreach ((array) ($s['columns'] ?? []) as $c) {
                if (is_array($c) && (int) ($c['column_id'] ?? 0) === $columnId) {
                    return array_values(array_intersect(['view', 'create', 'update', 'delete'], array_map('strval', (array) ($c['ops'] ?? []))));
                }
            }
        }

        return [];
    }

    /** @return array<string, string> field_code => mask_rule */
    private function sensitiveRules(array $ctx, int $systemId, int $columnId): array
    {
        $rules = [];
        foreach ((array) ($ctx['scopes']['sensitive_fields'] ?? $ctx['sensitive_fields'] ?? []) as $f) {
            if (! is_array($f) || (string) ($f['field_code'] ?? '') === '') {
                continue;
            }
            $fs = (int) ($f['system_id'] ?? 0);
            $fc = (int) ($f['column_id'] ?? 0);
            if (($fs === 0 || $fs === $systemId) && ($fc === 0 || $fc === $columnId)) {
                $rules[(string) $f['field_code']] = (string) ($f['mask_rule'] ?? 'full');
            }
        }

        return $rules;
    }

    private function filterSystems(mixed $data, array $allowed): mixed
    {
        $keep = static fn ($list) => array_values(array_filter($list, static fn ($row) => ! is_array($row) || in_array((int) ($row['id'] ?? $row['system_id'] ?? 0), $allowed, true)));
        if (is_array($data) && array_is_list($data)) {
            return $keep($data);
        }
        if (is_array($data)) {
            foreach (['data', 'items', 'list'] as $k) {
                if (is_array($data[$k] ?? null) && array_is_list($data[$k])) {
                    $data[$k] = $keep($data[$k]);
                } elseif (is_array($data[$k] ?? null)) {
                    $data[$k] = $this->filterSystems($data[$k], $allowed);
                }
            }
        }

        return $data;
    }

    /** @param bool $strict 成功（2xx）却认不出 JSON 时不放原文（裁剪类过滤用：宁缺不漏） */
    private function rewriteJson(Response $response, callable $fn, bool $strict = false): Response
    {
        $data = $this->decode($response);
        if ($data === null) {
            $status = $response->getStatusCode();
            if ($strict && $status >= 200 && $status < 300 && $status !== 204) {
                Log::error('jdy2.delegation.filter_unrecognized', ['status' => $status]);

                return $this->error(502, 'DELEGATION_FILTER_FAILED', '无法按委托范围过滤该数据');
            }

            return $response;
        }
        try {
            $response->setContent(json_encode($fn($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
            // 改写失败宁可不给数据，也不能把未打码的原文发出去
            Log::error('jdy2.delegation.rewrite_failed', ['error' => $e->getMessage()]);

            return $this->error(500, 'DELEGATION_FILTER_FAILED', '数据脱敏失败');
        }

        return $response;
    }

    private function decode(Response $response): ?array
    {
        $type = (string) $response->headers->get('Content-Type', '');
        if ($type !== '' && ! str_contains($type, 'json')) {
            return null;
        }
        $data = json_decode((string) $response->getContent(), true);

        return is_array($data) ? $data : null;
    }

    private function deleteCount(int $delegationId): int
    {
        try {
            return (int) Cache::get('jdy2:dlg:del:'.$delegationId, 0);
        } catch (Throwable) {
            return 0;
        }
    }

    private function bumpDeleteCount(int $delegationId): void
    {
        $key = 'jdy2:dlg:del:'.$delegationId;
        try {
            if (! Cache::add($key, 1, (int) config('jdy2_delegation.bulk_delete_window_seconds', 3600))) {
                Cache::increment($key);
            }
        } catch (Throwable) {
        }
    }

    private function batchId(Request $request): ?string
    {
        $b = (string) $request->headers->get('X-Delegate-Batch-Id', '');

        return preg_match('/^[A-Za-z0-9_\-:.]{1,64}$/', $b) === 1 ? $b : null;
    }

    private function requestId(Request $request): string
    {
        $id = (string) $request->headers->get('X-Request-Id', '');

        return preg_match('/^[A-Za-z0-9_\-:.]{8,64}$/', $id) === 1 ? 'gw-'.$id.'-'.Str::random(6) : (string) Str::uuid();
    }

    /** @param array<string, mixed> $data */
    private function error(int $status, string $code, string $message, array $data = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data === [] ? null : $data], $status);
    }

    /** 写审计 spool 后返回响应 */
    private function finish(Request $request, array $base, string $path, float $started, Response $response): Response
    {
        try {
            $raw = (string) $request->getContent();
            $route = $request->route();
            [$objectType, $objectId] = $this->objectOf($path, $base);
            $body = $request->isMethodSafe() ? '' : $raw;
            Jdy2DelegationAuditSpool::append([
                'request_id' => $base['request_id'],
                'delegation_id' => $base['delegation_id'],
                'real_user_id' => $base['real_user_id'],
                'company_id' => $base['company_id'],
                'mode' => $base['mode'],
                'method' => strtoupper($request->getRealMethod()),
                'path' => '/'.ltrim($request->path(), '/'),
                'query' => mb_substr((string) $request->getQueryString(), 0, 500),
                'route' => is_object($route) && method_exists($route, 'uri') ? $route->uri() : null,
                'object_type' => $objectType,
                'object_id' => $objectId,
                'system_id' => $base['system_id'] ?? null,
                'column_id' => $base['column_id'] ?? null,
                'status' => $response->getStatusCode(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'ip' => $request->ip(),
                'ua' => mb_substr((string) $request->userAgent(), 0, 255),
                'body_digest' => $body !== '' ? hash('sha256', $body) : null,
                'body_size' => strlen($body),
                'at' => now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            Log::error('jdy2.delegation.audit_failed', ['error' => $e->getMessage()]);
        }

        return $response;
    }

    /** @return array{0: string|null, 1: string|null} */
    private function objectOf(string $path, array $base): array
    {
        if (isset($base['object_type'])) {
            return [(string) $base['object_type'], ($base['object_id'] ?? '') !== '' ? (string) $base['object_id'] : null];
        }
        if (preg_match('#^system-apps/(\d+)/columns/(\d+)#', $path, $m) === 1) {
            return ['column', $m[2]];
        }
        if (preg_match('#^system-apps/(\d+)#', $path, $m) === 1) {
            return ['system', $m[1]];
        }
        if (preg_match('#^([a-z\-]+)(?:/[a-z\-]+)*/(\d+)#', $path, $m) === 1) {
            return [$m[1], $m[2]];
        }

        return [strtok($path, '/') ?: null, null];
    }
}
