<?php

namespace App\Http\Middleware;

use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\Menus\AdminPermService;
use App\Domain\Plans\RulesPlanClient;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use App\Domain\Org\UsersServiceClient;
use App\Support\Jdy2\MemberCreateGuard;
use App\Support\Jdy2\MemberRank;
use App\Support\Jdy2\PlanCache;
use App\Support\Jdy2\StaleGrants;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-015 / Z-032 / Z-142 / Z-016 / Z-118）：company-service 的全局中间件，
 * 在请求进控制器之前按「路径 + 方法」补上上游缺的调用者检查。上游的控制器、路由、服务类都不动。
 *
 * 操作者是谁：和上游一致，取请求头 X-Company-Id / X-User-Id（网关用 token 结果重写，客户端改不了）。
 *
 * 一、企业内提权（Z-015）。上游只要「超管，或有组织管理权限的管理员」就能改任何人的角色，包括改自己、改创建人。
 *   - 改成员角色（PATCH org/members/{id} 带 permission_level 且和现值不同）：只有超管能改；不能改自己；创建人不能被降级。
 *   - 新增 / 导入成员：不是超管的操作者只能加「员工」。
 *   - 不是超管的操作者不能冻结、移除超管（否则管理员把超管全冻结 / 删掉，效果等同降级）。
 * 二、公众号成员代绑（Z-032）。上游只要求操作者是管理员，于是管理员可以给超管发起代绑、自己扫码，
 *   再用公众号登录拿到超管身份。这里要求被代绑者的级别必须低于操作者。
 * 三、管理员权限配置（Z-142）。上游控制器完全不看调用者（只有网关在挡）。这里要求写操作的调用者是超管，
 *   并且 perm_key 必须是正常的标识符格式。
 * 四、移除成员后通知 users-service 删掉成员关系和 token（Z-016）。上游只软删租户库的 iam_user，
 *   被移除的人旧 token 继续有效，还能重新登录选到这家企业。
 * 五、进入成员 / 系统写接口前先把套餐缓存热好（Z-118），让持锁事务里不再发 HTTP。
 * 六、第二轮补的两件出口上的事：
 *   - R3-05：管理员改一个「已启用」成员的手机号会被 users-service 拒绝（接管风险，见 users 的 Jdy2IdentityGuard）。
 *     上游把 users 的错误只转成一句 message、409，错误码丢了；这里把错误码 USER_MOBILE_CHANGE_FORBIDDEN 补回响应里，
 *     前端可以据此把输入框置灰或给出固定文案。
 *   - R3-10：改成员姓名 / 头像、企业改名成功后，通知 users-service 丢掉 /auth/me 的短缓存，刷新页面就能看到新值。
 *
 * 九、新增成员（FD8 F2 / E01 P1-1）：进控制器前先查名额；新增失败后撤掉 users-service 里多出来的成员关系（见 MemberCreateGuard）。
 *
 * 十、XC（product/fix-handoff/XC-管理员权限.md）：
 *   - 改别人的手机号、账号状态、角色，移除、代绑微信，一律要求对方级别低于自己（MemberRank，企业创建人高于其他超管）；
 *   - 改系统成员（PUT system-apps/{id}/access-members）：除了上游要的「系统管理」编辑权，还要对这个系统有搭建范围和维护权。
 *     AI、应用安装、复制都是调这个接口，所以放在这里一处就都管到；
 *   - 移除 / 改角色 / 重新加入时收回了哪些旧授权（StaleGrants），放进响应的 revoked_grants；
 *   - 路径一律用解码后的：路由匹配的是解码后的路径，按原始路径判断的话 org/%6dembers/5 能绕过整个守卫。
 *
 * 检查本身出错（查库失败等）时拒绝请求，不放行。企业不存在 / 租户库没就绪时不拦：上游自己会回 404 / 409，也写不进任何东西。
 */
class Jdy2OrgGuard
{
    /** 导入表头里表示「角色」的列名，与上游 OrgMemberImportExportService::HEADER_ALIASES 一致 */
    private const IMPORT_LEVEL_KEYS = ['角色权限', 'permission_level', 'permission'];

    /** 导入时算作「员工」的写法；留空上游也按员工处理 */
    private const IMPORT_EMPLOYEE_VALUES = ['', '员工', 'employee'];

    public function __construct(
        private readonly AdminPermService $adminPerm,
        private readonly TenantConnectionManager $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/*')) {
            return $next($request);
        }

        // 七、收尾（R1-01 第二层）：企业改名 / 注销。这道检查有自己的开关，不跟着 org_guard 走。
        $companyWriteDenied = $this->checkCompanyWrite($request);
        if ($companyWriteDenied !== null) {
            return $companyWriteDenied;
        }

        // 八、收尾：成员列表 / 详情补两个只读字段，给前端决定入口显示（见 decorateMemberFlags）
        if ($request->isMethod('GET')) {
            $response = $next($request);
            try {
                $this->decorateMemberFlags($request, $response);
            } catch (Throwable $e) {
                Log::info('jdy2.org_guard.member_flags_failed', ['error' => $e->getMessage()]);
            }

            return $response;
        }

        if (! (bool) config('jdy2.org_guard', true)) {
            return $next($request);
        }

        $companyId = (int) $request->header('X-Company-Id', '0');
        $operatorId = (int) $request->header('X-User-Id', '0');
        $removedUserId = 0;

        try {
            $denied = $this->check($request, $companyId, $operatorId, $removedUserId);
        } catch (Throwable $e) {
            Log::error('jdy2.org_guard.check_failed', [
                'path' => $request->decodedPath(), 'company_id' => $companyId, 'error' => $e->getMessage(),
            ]);

            return response()->json(['code' => 'ORG_GUARD_UNAVAILABLE', 'message' => '权限校验暂时不可用，请稍后重试'], 503);
        }
        if ($denied !== null) {
            return $denied;
        }

        // 九、新增成员不留「幽灵成员」（FD8 F2 / E01 P1-1）：事前查名额，失败后撤掉 users-service 里多出来的成员关系
        $memberCreate = $request->isMethod('POST') && $request->decodedPath() === 'api/v1/org/members' && $companyId > 0 && $operatorId > 0;
        $memberBefore = null;
        if ($memberCreate) {
            try {
                $memberCreate = $this->tenantReady($companyId);
            } catch (Throwable $e) {
                $memberCreate = false;
            }
        }
        if ($memberCreate) {
            $quotaDenied = MemberCreateGuard::precheckQuota($request, $companyId);
            if ($quotaDenied !== null) {
                return $quotaDenied;
            }
            // 部门、工号不对的，在 users-service 写任何东西之前就挡回去
            $invalid = MemberCreateGuard::precheckLocal($request, $companyId, $operatorId);
            if ($invalid !== null) {
                return $invalid;
            }
            $memberBefore = MemberCreateGuard::snapshot($request, $companyId);
        }
        $importBefore = null;
        if ($request->isMethod('POST') && $request->decodedPath() === 'api/v1/org/members/import' && $companyId > 0) {
            $importBefore = MemberCreateGuard::snapshotImport($request, $companyId);
        }

        StaleGrants::take();
        $response = $next($request);
        $this->reportRevokedGrants($request, $response);
        if ($importBefore !== null) {
            MemberCreateGuard::rollbackImport($companyId, $importBefore);
        }

        $ok = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        if ($removedUserId > 0 && $ok) {
            $this->notifyMembershipRemoved($companyId, $removedUserId);
        }
        if ($memberCreate && ! $ok) {
            try {
                MemberCreateGuard::rollbackGhost($request, $companyId, $memberBefore);
            } catch (Throwable $e) {
                Log::error('jdy2.org_guard.member_rollback_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
            }
        }

        try {
            if ($ok) {
                $this->forgetMeCacheAfterWrite($request, $companyId);
            } else {
                $this->tagMobileChangeForbidden($request, $response);
            }
        } catch (Throwable $e) {
            // 出口上的补充动作失败，不能改变上游已经给出的结果
            Log::warning('jdy2.org_guard.after_failed', ['path' => $request->decodedPath(), 'error' => $e->getMessage()]);
        }

        return $response;
    }

    private function check(Request $request, int $companyId, int $operatorId, int &$removedUserId): ?JsonResponse
    {
        $method = $request->method();
        $path = $request->decodedPath();

        $memberId = preg_match('#^api/v1/org/members/(\d+)$#', $path, $m) === 1 ? (int) $m[1] : 0;
        $isMemberPatch = $method === 'PATCH' && $memberId > 0;
        $isMemberDelete = $method === 'DELETE' && $memberId > 0;
        $isMemberCreate = $method === 'POST' && $path === 'api/v1/org/members';
        $isMemberImport = $method === 'POST' && $path === 'api/v1/org/members/import';
        $isBindTicket = $method === 'POST' && $path === 'api/v1/weixin/member-bind/ticket';
        $isAdminPermWrite = str_starts_with($path, 'api/v1/admin-perm/');
        $isSystemAppCreate = $method === 'POST' && $path === 'api/v1/system-apps';
        $accessSystemId = $method === 'PUT' && preg_match('#^api/v1/system-apps/(\d+)/access-members$#', $path, $m) === 1 ? (int) $m[1] : 0;

        if (! ($isMemberPatch || $isMemberDelete || $isMemberCreate || $isMemberImport
            || $isBindTicket || $isAdminPermWrite || $isSystemAppCreate || $accessSystemId > 0)) {
            return null;
        }
        if ($companyId <= 0 || ! $this->tenantReady($companyId)) {
            return null;
        }

        if ($isMemberCreate || $isMemberImport || $isSystemAppCreate
            || ($isMemberPatch && $request->has('permission_level'))) {
            $this->warmPlanCache($companyId);
        }
        if ($isSystemAppCreate) {
            return null;
        }

        if ($isAdminPermWrite) {
            // 上游这个控制器不读 X-User-Id，所以没带操作者也必须在这里拒绝
            if ($this->levelOf($companyId, $operatorId) !== IamUser::PERMISSION_SUPER_ADMIN) {
                return $this->deny('只有超级管理员可以配置管理员权限');
            }

            return $this->checkPermKeys($request);
        }

        // 其余几类接口上游自己会因为缺 X-User-Id 回 422，这里不重复处理
        if ($operatorId <= 0) {
            return null;
        }
        $operatorLevel = $this->levelOf($companyId, $operatorId);
        $operatorIsSuper = $operatorLevel === IamUser::PERMISSION_SUPER_ADMIN;

        if ($accessSystemId > 0) {
            return $operatorIsSuper || $this->canBuildSystem($companyId, $operatorId, $accessSystemId)
                ? null
                : $this->deny('您没有搭建和维护这个系统的权限，不能设置它的成员。请联系企业超级管理员');
        }

        if ($isMemberCreate) {
            $level = (string) $request->input('permission_level', '');
            if (! $operatorIsSuper && $level !== '' && $level !== IamUser::PERMISSION_EMPLOYEE) {
                return $this->deny('只有超级管理员可以新增管理员或超级管理员，您只能新增员工');
            }

            return null;
        }

        if ($isMemberImport) {
            if (! $operatorIsSuper && $this->importHasNonEmployee($request->input('rows'))) {
                return $this->deny('只有超级管理员可以导入管理员或超级管理员，请把「角色权限」一列都改成员工后再导入');
            }

            return null;
        }

        if ($isBindTicket) {
            $targetUserId = (int) $request->input('target_user_id', 0);
            if ($targetUserId <= 0 || $targetUserId === $operatorId) {
                return null; // 给自己绑，不涉及越权
            }
            $targetLevel = $this->levelOf($companyId, $targetUserId, false);
            if ($targetLevel !== null && ! $this->outranks($companyId, $operatorId, $operatorLevel, $targetUserId, $targetLevel)) {
                return $this->deny('只能为级别低于自己的成员代绑微信，对方请本人登录后自行绑定');
            }

            return null;
        }

        // 以下是针对某个已有成员的修改 / 移除
        /** @var IamUser|null $target */
        $target = IamUser::query()->where('company_id', $companyId)->whereKey($memberId)->first();
        if ($target === null) {
            return null; // 上游会回 404
        }
        $targetLevel = (string) $target->permission_level;
        $targetIsSuper = $targetLevel === IamUser::PERMISSION_SUPER_ADMIN;

        $targetUserId = (int) $target->user_id;
        $mayManage = $targetUserId === $operatorId
            || $this->outranks($companyId, $operatorId, $operatorLevel, $targetUserId, $targetLevel);

        if ($isMemberDelete) {
            if ($targetIsSuper && ! $operatorIsSuper) {
                return $this->deny('只有超级管理员可以移除超级管理员');
            }
            // 创建人谁也不能移除，由上游回它自己的提示；普通员工没有成员管理权，也由上游回
            if (! $mayManage && $targetUserId !== MemberRank::creatorOf($companyId) && $operatorLevel !== IamUser::PERMISSION_EMPLOYEE) {
                return $this->deny('只能移除级别低于自己的成员。管理员请由超级管理员移除，超级管理员请由企业创建人移除');
            }
            // 记下平台 user_id：上游软删之后要拿它去通知 users-service
            $removedUserId = (int) $target->user_id;

            return null;
        }

        if ($request->has('member_status') && $targetIsSuper && ! $operatorIsSuper
            && (string) $request->input('member_status') !== 'active') {
            return $this->deny('只有超级管理员可以冻结超级管理员');
        }
        if (! $mayManage && $this->changesAccount($request, $companyId, $targetUserId)) {
            return $this->deny('只能修改级别低于自己的成员的手机号和账号状态。管理员请由超级管理员修改，超级管理员请由企业创建人修改');
        }

        if (! $request->has('permission_level')) {
            return null;
        }
        $nextLevel = (string) $request->input('permission_level');
        // 成员编辑表单每次都会把原来的角色带上来；没变就不算改角色
        if ($nextLevel === $targetLevel) {
            return null;
        }
        if (! $operatorIsSuper) {
            return $this->deny('只有超级管理员可以调整成员的角色权限');
        }
        if ((int) $target->user_id === $operatorId) {
            return $this->deny('不能修改自己的角色权限，请由其他超级管理员操作');
        }
        $creatorUserId = (int) (Company::query()->whereKey($companyId)->value('creator_user_id') ?? 0);
        if ($creatorUserId > 0 && (int) $target->user_id === $creatorUserId
            && $nextLevel !== IamUser::PERMISSION_SUPER_ADMIN) {
            return $this->deny('企业创建人的角色权限不可降级');
        }
        if (! $mayManage) {
            return $this->deny('超级管理员的角色权限只能由企业创建人调整');
        }

        return null;
    }

    /** 对方级别是否低于自己 */
    private function outranks(int $companyId, int $operatorId, ?string $operatorLevel, int $targetUserId, string $targetLevel): bool
    {
        $creator = MemberRank::creatorOf($companyId);

        return MemberRank::of($creator, $operatorId, $operatorLevel) > MemberRank::of($creator, $targetUserId, $targetLevel);
    }

    /**
     * 请求里的手机号 / 账号状态和现在的是不是不一样。成员编辑表单每次都把原值带上来，没变不算改。
     * 现值查不到就抛错，由 handle() 回 503，不放行。
     */
    private function changesAccount(Request $request, int $companyId, int $targetUserId): bool
    {
        $fields = array_filter(['mobile', 'member_status'], static fn (string $f): bool => $request->has($f));
        if ($fields === []) {
            return false;
        }
        $profile = app(UsersServiceClient::class)->batchProfiles([$targetUserId], $companyId)[$targetUserId] ?? null;
        if (! is_array($profile)) {
            throw new \RuntimeException('member profile unavailable');
        }
        foreach ($fields as $field) {
            $given = $request->input($field);
            if (! is_scalar($given) || trim((string) $given) !== (string) ($profile[$field] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /** 这个系统在他的可搭建范围里，而且他有「表单设计器维护/发布」权限 */
    private function canBuildSystem(int $companyId, int $userId, int $systemId): bool
    {
        if ($this->adminPerm->getEffectiveAccessLevel($companyId, $userId, 'formDesignerMaintain') !== 'edit') {
            return false;
        }
        $scope = $this->adminPerm->effectiveBuildScopeSystemIds($companyId, $userId);

        return $scope === null || in_array($systemId, $scope, true);
    }

    /** 这次请求收回了哪些旧授权：放进响应，网关据此记操作日志 */
    private function reportRevokedGrants(Request $request, Response $response): void
    {
        $revoked = StaleGrants::take();
        if ($revoked === [] || ! $request->is('api/v1/org/*') || $response->getStatusCode() >= 300) {
            return;
        }
        $body = json_decode((string) $response->getContent());
        if ($body instanceof \stdClass) {
            $body->revoked_grants = $revoked;
            $response->setContent((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    private function tenantReady(int $companyId): bool
    {
        $status = Company::query()->whereKey($companyId)->value('provision_status');
        if ($status !== 'ready') {
            return false;
        }
        $this->tenants->configureMysql($companyId);

        return true;
    }

    /**
     * @param  bool  $activeOnly  操作者必须是在职成员才有级别；查代绑目标时离职的也按原级别算（宁严勿松）
     */
    private function levelOf(int $companyId, int $userId, bool $activeOnly = true): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        if ($activeOnly) {
            return $this->adminPerm->getPermissionLevel($companyId, $userId);
        }
        $level = IamUser::query()->where('company_id', $companyId)->where('user_id', $userId)->value('permission_level');

        return $level !== null ? (string) $level : null;
    }

    private function importHasNonEmployee(mixed $rows): bool
    {
        if (! is_array($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach ($row as $key => $value) {
                if (! is_string($key) || ! in_array(trim($key), self::IMPORT_LEVEL_KEYS, true)) {
                    continue;
                }
                $text = is_scalar($value) ? trim((string) $value) : '';
                if (! in_array($text, self::IMPORT_EMPLOYEE_VALUES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** perm_key 没有现成的白名单可对（菜单模板在网关那边），这里至少保证它是个正常的标识符，不是任意字符串 */
    private function checkPermKeys(Request $request): ?JsonResponse
    {
        if (! $request->isMethod('PUT') || preg_match('#^api/v1/admin-perm/groups/\d+/items$#', $request->decodedPath()) !== 1) {
            return null;
        }
        $items = $request->input('items');
        if (! is_array($items)) {
            return null;
        }
        foreach ($items as $item) {
            $key = is_array($item) ? trim((string) ($item['perm_key'] ?? '')) : '';
            if ($key !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_.:\-]{0,63}$/', $key) !== 1) {
                return response()->json(['code' => 'PERM_KEY_INVALID', 'message' => '权限项标识格式不正确'], 422);
            }
        }

        return null;
    }

    private function warmPlanCache(int $companyId): void
    {
        try {
            $current = app(CompanySubscriptionService::class)->getCurrent($companyId);
            $planId = (int) ($current?->plan_id ?? 0);
            if ($planId <= 0) {
                $planId = (int) (Company::query()->whereKey($companyId)->value('plan_id') ?? 0);
            }
            if ($planId > 0 && PlanCache::get($planId) === null) {
                // planQuotas 内部走 fetchPlan，取到之后会写进 PlanCache
                app(RulesPlanClient::class)->planQuotas($planId, ['max_employees']);
            }
        } catch (Throwable) {
            // 预热失败不影响请求：事务里会照上游原样再取一次
        }
    }

    /**
     * 上游 company-service 的 PUT / DELETE /companies/{id} 完全不看是谁调的（网关转发这两条时也不带身份头），
     * 第一、二轮只有网关一层在挡；本机上任何能发 HTTP 的进程都能直接改名、注销任意企业。
     * 这里要求二选一：
     *   - 带有效的服务间口令（网关转发时带；网关已经核对过「本企业超管或平台超管」）；
     *   - 或者请求头里的 X-Company-Id 就是这家企业，且 X-User-Id 是它的超级管理员。
     * id 段不是规范的十进制正整数（"3.0"、"3 "、"+3" 这类会被 PHP 转成 3 的写法）一律 404。
     */
    private function checkCompanyWrite(Request $request): ?JsonResponse
    {
        $mode = (string) config('jdy2.company_write_guard', 'enforce');
        if ($mode === 'off' || ! in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true)
            || preg_match('#^api/v1/companies/([^/]+)$#', $request->decodedPath(), $m) !== 1) {
            return null;
        }

        $reason = null;
        $status = 403;
        if (preg_match('/^[1-9]\d{0,17}$/', $m[1]) !== 1) {
            [$reason, $status] = ['bad_id', 404];
        } else {
            $expected = (string) config('services.internal.token', '');
            $given = (string) $request->headers->get('X-Internal-Service-Token', '');
            $tokenOk = $expected !== '' && $given !== '' && hash_equals($expected, $given);
            if (! $tokenOk) {
                $id = (int) $m[1];
                $companyId = (int) $request->header('X-Company-Id', '0');
                $operatorId = (int) $request->header('X-User-Id', '0');
                $isOwnSuper = false;
                try {
                    $isOwnSuper = $companyId === $id && $operatorId > 0 && $this->tenantReady($id)
                        && $this->levelOf($id, $operatorId) === IamUser::PERMISSION_SUPER_ADMIN;
                } catch (Throwable $e) {
                    Log::warning('jdy2.company_write_guard.check_failed', ['company_id' => $id, 'error' => $e->getMessage()]);
                }
                if (! $isOwnSuper) {
                    $reason = 'caller_not_allowed';
                }
            }
        }
        if ($reason === null) {
            return null;
        }

        Log::warning('jdy2.company_write_guard.denied', [
            'method' => $request->method(), 'path' => $request->decodedPath(), 'reason' => $reason,
            'remote' => $request->ip(), 'mode' => $mode,
        ]);
        if ($mode !== 'enforce') {
            return null;
        }

        return $status === 404
            ? response()->json(['message' => '企业不存在'], 404)
            : response()->json(['code' => 'COMPANY_WRITE_FORBIDDEN', 'message' => '只有本企业的超级管理员或平台管理端可以修改、注销企业'], 403);
    }

    /**
     * 成员列表（GET org/members）和成员详情（GET org/members/{id}）的每个成员补两个字段：
     *   mobile_editable    管理员能不能改这个人的手机号
     *   can_delegate_bind  管理员能不能替这个人代绑微信（看的是自己这一行时为 true：给自己绑不算代绑）
     * 口径和后端真正拦截时用的一样（users-service 的 DelegateBindGuard：本企业代开且本人从未登录）。
     * 只是给前端决定置灰 / 隐藏用的提示，后端的拦截不依赖它；取不到（users 没答上来）就不加这两个字段，前端按原样处理。
     */
    private function decorateMemberFlags(Request $request, Response $response): void
    {
        if (! (bool) config('jdy2.member_flags', true) || $response->getStatusCode() !== 200
            || preg_match('#^api/v1/org/members(/\d+)?$#', $request->decodedPath(), $m) !== 1) {
            return;
        }
        $companyId = (int) $request->header('X-Company-Id', '0');
        $operatorId = (int) $request->header('X-User-Id', '0');
        // 按对象解码再编码回去：按数组解的话，原响应里的空对象 {} 会被写回成 []，改掉上游的返回形状
        $body = json_decode((string) $response->getContent());
        if ($companyId <= 0 || ! $body instanceof \stdClass) {
            return;
        }

        $rows = isset($m[1]) ? [$body] : ($body->items ?? null);
        if (! is_array($rows) || $rows === []) {
            return;
        }
        $userIds = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass && (int) ($row->user_id ?? 0) > 0) {
                $userIds[] = (int) $row->user_id;
            }
        }
        $base = rtrim((string) config('services.users.base_url', ''), '/');
        if ($userIds === [] || $base === '') {
            return;
        }

        $resp = Http::connectTimeout(1)->timeout(3)->acceptJson()->post($base.'/api/v1/internal/jdy2/account-flags', [
            'company_id' => $companyId,
            'user_ids' => array_values(array_unique($userIds)),
        ]);
        $flags = $resp->successful() ? $resp->json('flags') : null;
        if (! is_array($flags)) {
            return;
        }

        $creator = MemberRank::creatorOf($companyId);
        $operatorRank = MemberRank::of($creator, $operatorId, $this->tenantReady($companyId) ? $this->levelOf($companyId, $operatorId) : null);

        // $rows 里放的是对象，改它们就是改 $body 里的同一批对象
        foreach ($rows as $row) {
            if (! $row instanceof \stdClass) {
                continue;
            }
            $uid = (int) ($row->user_id ?? 0);
            if ($uid <= 0 || ! isset($flags[(string) $uid])) {
                continue;
            }
            $managed = (bool) ($flags[(string) $uid]['managed'] ?? false)
                && $operatorRank > MemberRank::of($creator, $uid, isset($row->permission_level) ? (string) $row->permission_level : IamUser::PERMISSION_SUPER_ADMIN);
            $row->mobile_editable = $managed;
            $row->can_delegate_bind = $managed || ($operatorId > 0 && $uid === $operatorId);
        }
        $response->setContent((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** users-service 拒绝改手机号时的提示语开头，用它认出这一类失败（上游只把 message 传了回来） */
    private const MOBILE_FORBIDDEN_HINT = '手机号只能由本人修改';

    private function tagMobileChangeForbidden(Request $request, Response $response): void
    {
        if (! $request->isMethod('PATCH') || $response->getStatusCode() !== 409 || ! $request->has('mobile')
            || preg_match('#^api/v1/org/members/\d+$#', $request->decodedPath()) !== 1) {
            return;
        }
        $body = json_decode((string) $response->getContent(), true);
        if (! is_array($body) || ! str_contains((string) ($body['message'] ?? ''), self::MOBILE_FORBIDDEN_HINT)) {
            return;
        }
        $body['code'] = 'USER_MOBILE_CHANGE_FORBIDDEN';
        $body['errors'] = ['mobile' => [(string) $body['message']]];
        $response->setContent((string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    private function forgetMeCacheAfterWrite(Request $request, int $companyId): void
    {
        $path = $request->decodedPath();
        $payload = null;

        if ($request->isMethod('PATCH') && preg_match('#^api/v1/org/members/(\d+)$#', $path, $m) === 1
            && ($request->has('display_name') || $request->has('avatar_file_id') || $request->has('permission_level'))) {
            $userId = (int) (IamUser::query()->where('company_id', $companyId)->whereKey((int) $m[1])->value('user_id') ?? 0);
            $payload = $userId > 0 ? ['company_id' => $companyId, 'user_id' => $userId] : null;
        } elseif ($request->isMethod('PATCH') && $path === 'api/v1/internal/org/avatar') {
            // 网关「换头像」走这条内部路由，操作的是当前用户自己
            $userId = (int) $request->header('X-User-Id', '0');
            $payload = $userId > 0 && $companyId > 0 ? ['company_id' => $companyId, 'user_id' => $userId] : null;
        } elseif ($request->isMethod('PUT') && preg_match('#^api/v1/companies/(\d+)$#', $path, $m) === 1) {
            $payload = ['company_id' => (int) $m[1]];
        }
        if ($payload === null) {
            return;
        }

        $base = rtrim((string) config('services.users.base_url', ''), '/');
        if ($base === '') {
            return;
        }
        // 通知不到只是多等 30 秒缓存自己过期，所以超时给得很短、失败只记一条
        $response = Http::connectTimeout(1)->timeout(2)->acceptJson()->post($base.'/api/v1/internal/jdy2/me-cache/forget', $payload);
        if (! $response->successful()) {
            Log::info('jdy2.org_guard.me_cache_forget_failed', $payload + ['status' => $response->status()]);
        }
    }

    private function notifyMembershipRemoved(int $companyId, int $userId): void
    {
        $base = rtrim((string) config('services.users.base_url', ''), '/');
        try {
            if ($base === '') {
                throw new \RuntimeException('USERS_SERVICE_URL is empty');
            }
            // 服务间口令由 Jdy2IdentityServiceProvider 在 HTTP 客户端层统一带上
            $response = Http::timeout(5)->acceptJson()->post($base.'/api/v1/internal/jdy2/membership-removed', [
                'user_id' => $userId,
                'company_id' => $companyId,
            ]);
            if (! $response->successful()) {
                throw new \RuntimeException('HTTP '.$response->status());
            }
        } catch (Throwable $e) {
            // 成员在本服务已经移除成功，不能因为通知失败把结果改成失败；
            // 但这条必须有人看：没通知到的话，这个人的登录态还在，要手工处理
            Log::error('jdy2.org_guard.membership_removed_notify_failed', [
                'company_id' => $companyId, 'user_id' => $userId, 'error' => $e->getMessage(),
            ]);
        }
    }

    private function deny(string $message): JsonResponse
    {
        return response()->json(['code' => 'ORG_PERMISSION_DENIED', 'message' => $message], 403);
    }
}
