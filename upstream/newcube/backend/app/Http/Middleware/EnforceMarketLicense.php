<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\MarketClient;
use App\Support\Jdy2\SystemTargetResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 应用市场运行时授权闸门（overlay 新增文件，市场 MG 包；契约 product/15 §6.1-3/6/7、K15、C2；M3 §5.2、§5.3、§5.4）。
 * 由 MarketBridgeServiceProvider 挂到 api 组，并在 middlewarePriority 里排在
 * 鉴权 → EnforceBillingFeatures → Jdy2DelegationGuard / Jdy2DelegationDesignLock 之后（见该 Provider）。
 *
 * 三档（网关 .env MARKET_LICENSE_ENFORCE）：
 *   off     不拦不记（默认）；
 *   shadow  照常算，命中写 jdy2_market.license_shadow、认不出系统写 jdy2_market.license_unresolved，一律放行（供一周后评估）；
 *   on      拦。
 *
 * 拦截矩阵（M3 §5.2；状态口径按契约 C2：TRIAL_FROZEN 按 READONLY；EXPIRED / REFUNDED 按 SUSPENDED / REVOKED）：
 *   操作                                  ACTIVE/GRACE                 READONLY                  SUSPENDED/REVOKED
 *   读：表单数据、看板、打印渲染、审批详情   ✔                            ✔                         ✘ 403 APP_LICENSE_SUSPENDED（导出除外）
 *   表单数据增删改 / 导入、docgen 运行     ✔                            ✘ 403 APP_LICENSE_READONLY ✘
 *   审批发起                             ✔                            ✘                         ✘
 *   审批办理在办实例                      ✔                            ✔（只读开始后 30 天内）     ✘
 *   表单 / 打印 / 审批流 / 看板 / 栏目设计、  COPY ✔ / MANAGED ✘ 423       ✘                         ✘
 *   数据工厂编辑与手动运行、docgen 规则      MARKET_MANAGED_LOCKED
 *   发布范围、访问成员                     不锁（M3 §5.3：企业自己的权限配置）；访问成员人数 > 席位 → 409 SEAT_LIMIT（超管不计）
 *   AI 小工具 /ai-generator/tools/{id}/run  按快照 tools 的状态同「表单数据写」；export/copy/duplicate/clone 市场工具一律 403
 * 数据工厂定时、消息、单据转换自动触发、二维码由 installer license_enforce 在各服务里停，不在网关。
 *
 * 数据：MarketClient::runtimeSnapshot（60 秒 + 24 小时兜底副本；拿不到 → 放行并告警，fail-open）。
 * 企业没有任何市场系统 / 工具时快照为空，命中分类后立即放行（不查系统归属，不多打一次下游）。
 * 认不出系统（缺 system_id、forms 问不到归属）：放行并记日志——闸门是收费手段，不是安全边界，不能因为解析不出就误拦付费客户。
 *
 * 审批「发起」照 Jdy2ApprovalStartGuard 的路由形状（POST approval-runtime/start）在这里自行识别，不改那个文件。
 */
class EnforceMarketLicense
{
    public const MODE_OFF = 'off';

    public const MODE_SHADOW = 'shadow';

    public const MODE_ON = 'on';

    private const SUSPENDED = ['SUSPENDED', 'REVOKED', 'EXPIRED', 'REFUNDED'];

    private const READONLY = ['READONLY', 'TRIAL_FROZEN'];

    public static function mode(): string
    {
        $m = (string) config('jdy2_market.license_enforce', self::MODE_OFF);

        return in_array($m, [self::MODE_SHADOW, self::MODE_ON], true) ? $m : self::MODE_OFF;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $mode = self::mode();
        if ($mode === self::MODE_OFF) {
            return $next($request);
        }
        $companyId = GatewayIdentity::companyId($request);
        $path = GatewayIdentity::apiPath($request);
        if ($companyId <= 0 || $path === null || $path === '') {
            return $next($request);
        }
        $method = strtoupper($request->getRealMethod());
        if ($method === 'OPTIONS') {
            return $next($request);
        }

        $class = self::classify($request, $method, $path);
        if ($class === null) {
            return $next($request);
        }

        $snap = MarketClient::runtimeSnapshot($companyId);
        if ($snap === null) {
            return $next($request);
        }

        $block = null;
        $hitSystem = null;
        if ($class['op'] === 'tool_copy' || $class['op'] === 'tool_run') {
            $tool = $snap['tools'][$class['tool_id']] ?? null;
            if (! is_array($tool)) {
                return $next($request);
            }
            $block = $class['op'] === 'tool_copy'
                ? [403, 'MARKET_TOOL_COPY_FORBIDDEN', '应用市场购买的 AI 小工具不能导出或复制。', ['tool_id' => $class['tool_id'], 'product_id' => $tool['product_id'] ?? null]]
                : self::decide('data_write', $tool, ['tool_id' => $class['tool_id']]);
        } else {
            if ($snap['systems'] === []) {
                return $next($request);
            }
            $systems = ($class['resolve'])();
            if ($systems === []) {
                self::logUnresolved($request, $companyId, $class['op'], $path);

                return $next($request);
            }
            foreach ($systems as $sid) {
                $entry = $snap['systems'][$sid] ?? null;
                if (! is_array($entry)) {
                    continue;
                }
                $block = self::decide($class['op'], $entry, ['system_id' => $sid]);
                if ($block === null && $class['op'] === 'perm' && $method === 'PUT' && str_ends_with($path, '/access-members')) {
                    $block = self::seatCheck($request, $companyId, $entry);
                }
                if ($block !== null) {
                    $hitSystem = $sid;
                    break;
                }
            }
        }

        if ($block === null) {
            return $next($request);
        }
        [$status, $code, $message, $data] = $block;
        if ($mode === self::MODE_SHADOW) {
            Log::info('jdy2_market.license_shadow', [
                'company_id' => $companyId,
                'user_id' => GatewayIdentity::userId($request),
                'method' => $method,
                'path' => $path,
                'op' => $class['op'],
                'system_id' => $hitSystem,
                'would' => $status.' '.$code,
                'stale' => (bool) ($snap['stale'] ?? false),
            ]);

            return $next($request);
        }

        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status);
    }

    /**
     * 请求归哪类操作；null = 不归闸门管。resolve 是延迟执行的系统解析（快照为空时根本不调）。
     *
     * @return array{op: string, resolve?: callable(): list<int>, tool_id?: int}|null
     */
    public static function classify(Request $request, string $method, string $path): ?array
    {
        $write = ! in_array($method, ['GET', 'HEAD'], true);
        $one = static fn (int $sid): array => $sid > 0 ? [$sid] : [];

        // AI 小工具
        if (preg_match('#^ai-generator/tools/(\d+)/(export|copy|duplicate|clone)(/|$)#', $path, $m) === 1) {
            return ['op' => 'tool_copy', 'tool_id' => (int) $m[1]];
        }
        if ($write && preg_match('#^ai-generator/tools/(\d+)/run(/|$)#', $path, $m) === 1) {
            return ['op' => 'tool_run', 'tool_id' => (int) $m[1]];
        }

        // 发布范围、访问成员：不按状态锁，只查席位（M3 §5.3）
        if (preg_match('#^system-apps/(\d+)/(columns/\d+/publish|access-members)$#', $path, $m) === 1) {
            return $write ? ['op' => 'perm', 'resolve' => static fn (): array => [(int) $m[1]]] : null;
        }

        // 表单实例
        if ($path === 'forms/instances' || str_starts_with($path, 'forms/instances/')) {
            if (preg_match('#(^|/)(export|export-batch)(/|$)#', $path) === 1) {
                return null;
            }
            $op = (! $write || $path === 'forms/instances/query') ? 'read' : 'data_write';

            return ['op' => $op, 'resolve' => static fn (): array => $one(SystemTargetResolver::formsInstanceTarget($request))];
        }

        // 审批运行时（发起：照 Jdy2ApprovalStartGuard 的路由形状）
        if (str_starts_with($path, 'approval-runtime/')) {
            $resolve = static fn (): array => $one(SystemTargetResolver::approvalTarget($request));
            if ($path === 'approval-runtime/start' && $method === 'POST') {
                return ['op' => 'approval_start', 'resolve' => $resolve];
            }
            if ($write && preg_match('#^approval-runtime/(tasks/\d+/actions|instances/\d+/revoke)$#', $path) === 1) {
                return ['op' => 'approval_act', 'resolve' => $resolve];
            }
            if (! $write && preg_match('#^approval-runtime/instances/\d+$#', $path) === 1) {
                return ['op' => 'read', 'resolve' => $resolve];
            }

            return null;   // 「我发起的」「我的待办」这类跨系统列表不拦
        }

        // 打印：渲染 / 下载是读，其余写是模板设计
        if ($path === 'print-templates' || str_starts_with($path, 'print-templates/')) {
            if (preg_match('#/(export|export-batch)$#', $path) === 1 || ! $write) {
                return ['op' => 'read', 'resolve' => static fn (): array => $one(SystemTargetResolver::printTarget($request))];
            }

            return ['op' => 'design', 'resolve' => static fn (): array => $one(SystemTargetResolver::printTarget($request))];
        }

        // 数据工厂：查看是读；保存、发布、手动运行、改定时都算编辑（M3 §5.2「数据工厂：编辑 / 手动运行」）
        if ($path === 'data-factory' || str_starts_with($path, 'data-factory/')) {
            return ['op' => $write ? 'df_edit' : 'read', 'resolve' => static fn (): array => $one(SystemTargetResolver::dataFactoryTarget($request))];
        }

        // docgen：规则增删改启停 = 设计；运行、预览、重试、关联 = 数据写
        if ($write && str_starts_with($path, 'docgen/')) {
            $sub = substr($path, strlen('docgen/'));
            $op = ($sub === 'rules' || str_starts_with($sub, 'rules/')) ? 'design' : 'data_write';
            // 只认子任务 C 列出的对外写接口（解析要打 docgen，放在闭包里，快照为空时不会执行）
            if (preg_match('#^(rules(/\d+(/(enable|disable))?)?|preview|run|jobs/\d+/items/\d+/retry|(triggers|writebacks|follows)/\d+/retry|links/follow|links/\d+/void)$#', $sub) !== 1) {
                return null;
            }

            return ['op' => $op, 'resolve' => static fn (): array => SystemTargetResolver::docgenTargets($request, $method, $path) ?? []];
        }

        // 看板运行时查询：POST，但是读
        if (self::isDashboardQuery($path) && preg_match('#^system-apps/(\d+)/#', $path, $m) === 1) {
            return ['op' => 'read', 'resolve' => static fn (): array => [(int) $m[1]]];
        }

        // 其余结构写（表单定义、栏目、看板 / 聚合页定义、审批流模板、系统改名删除）
        if ($write) {
            $sid = SystemTargetResolver::designTarget($request, $method, $path);
            if ($sid !== null) {
                return ['op' => 'design', 'resolve' => static fn (): array => $one($sid)];
            }

            return null;
        }

        // 系统内的读：栏目树、看板定义 / 发布版、看板查询（GET 部分；看板查询 POST 见下）
        if (preg_match('#^system-apps/(\d+)/(columns|dashboard)(/|$)#', $path, $m) === 1) {
            return ['op' => 'read', 'resolve' => static fn (): array => [(int) $m[1]]];
        }

        return null;
    }

    /** 看板运行时查询是 POST 的读；在 classify 的 design 分支之前单独认出来 */
    public static function isDashboardQuery(string $path): bool
    {
        return preg_match('#^system-apps/\d+/columns/\d+/dashboard/runtime-query(/|$)#', $path) === 1;
    }

    /**
     * 单个系统 / 工具在某操作下的判定；null = 放行。
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $ids
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>}|null
     */
    public static function decide(string $op, array $entry, array $ids): ?array
    {
        $state = strtoupper((string) ($entry['state'] ?? ''));
        $mode = strtoupper((string) ($entry['mode'] ?? ''));
        $susp = in_array($state, self::SUSPENDED, true);
        $ro = in_array($state, self::READONLY, true);
        $data = $ids + [
            'product_id' => $entry['product_id'] ?? null,
            'license_id' => $entry['license_id'] ?? null,
            'state' => $state,
            'renew_url' => '/app-market/my-apps'.(isset($entry['license_id']) ? '?license='.(int) $entry['license_id'] : ''),
        ];
        $suspended = [403, 'APP_LICENSE_SUSPENDED', '该应用的授权已停用，请续费或联系管理员。', $data];
        $readonly = [403, 'APP_LICENSE_READONLY', '该应用的授权已到期，目前只读；续费后即可恢复。', $data];

        switch ($op) {
            case 'read':
                return $susp ? $suspended : null;
            case 'data_write':
            case 'approval_start':
                return $susp ? $suspended : ($ro ? $readonly : null);
            case 'approval_act':
                if ($susp) {
                    return $suspended;
                }
                if ($ro) {
                    $since = $entry['readonly_since'] ?? $entry['readonly_started_at'] ?? $entry['readonly_at'] ?? null;
                    $ts = is_string($since) || is_int($since) ? (is_int($since) ? $since : strtotime($since)) : false;
                    if ($ts !== false && $ts > 0 && time() - $ts > 86400 * max(0, (int) config('jdy2_market.readonly_act_days', 30))) {
                        return $readonly;
                    }
                }

                return null;
            case 'design':
            case 'df_edit':
                if ($susp) {
                    return $suspended;
                }
                if ($ro) {
                    return $readonly;
                }
                if ($mode === 'MANAGED') {
                    return [423, 'MARKET_MANAGED_LOCKED', '这是应用市场托管的系统，结构由服务商维护，不能修改（可在「我的应用」里转为副本后自行修改）。', [
                        'system_id' => $ids['system_id'] ?? null,
                        'product_id' => $entry['product_id'] ?? null,
                    ]];
                }

                return null;
            default:
                return null;   // perm、export
        }
    }

    /**
     * 席位：PUT system-apps/{sid}/access-members 的人数 > seats → 409 SEAT_LIMIT；企业超管不计席位。
     *
     * @param  array<string, mixed>  $entry
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>}|null
     */
    private static function seatCheck(Request $request, int $companyId, array $entry): ?array
    {
        $seats = $entry['seats'] ?? null;
        if (! is_numeric($seats) || (int) $seats <= 0) {
            return null;   // NULL = 不限
        }
        $ids = $request->input('iam_user_ids');
        if (! is_array($ids)) {
            return null;   // 形状不对让上游自己 422
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if (count($ids) <= (int) $seats) {
            return null;
        }
        $assigned = 0;
        foreach ($ids as $uid) {
            if (! GatewayIdentity::isSuperAdmin($companyId, $uid)) {
                $assigned++;
            }
        }
        if ($assigned <= (int) $seats) {
            return null;
        }

        return [409, 'SEAT_LIMIT', '访问成员人数超过了该应用购买的席位数，请先加购席位。', ['seats' => (int) $seats, 'assigned' => $assigned]];
    }

    private static function logUnresolved(Request $request, int $companyId, string $op, string $path): void
    {
        try {
            if (! Cache::add('jdy2:mkt:unresolved:'.$companyId.':'.sha1($op.$path), 1, 60)) {
                return;
            }
        } catch (Throwable) {
        }
        Log::info('jdy2_market.license_unresolved', [
            'company_id' => $companyId,
            'user_id' => GatewayIdentity::userId($request),
            'method' => $request->getRealMethod(),
            'path' => $path,
            'op' => $op,
            'mode' => self::mode(),
        ]);
    }
}
