<?php

namespace App\Support\Jdy2;

use App\Domain\Menus\MemberMenuGrantService;
use App\Domain\Org\CompanyRoleQuotaService;
use App\Domain\Org\OrgDeptNotFoundException;
use App\Domain\Org\OrgMemberConflictException;
use App\Domain\Org\OrgMemberQuotaExceededException;
use App\Domain\Org\OrgMemberService;
use App\Jdy2Billing\BillingDenied;
use App\Models\Tenant\IamUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 F2 / E01 P1-1）：新增成员（POST org/members）不再留下「幽灵成员」。
 *
 * 上游 OrgMemberService::create 的顺序是：按手机号代开账号（users-service 同时写 user_companies）→ ensureCompanyMembership
 * → 写租户库成员（事务里才查名额）。名额不足（billing 402 / 套餐 409）或任何后续校验失败时，前两步已经写进了 users-service，
 * 没有回滚：user_companies 里多出一条 active 成员，列表看不到、删不掉，还能登录进企业，席位 / 管理员上限被绕过。
 *
 * 这里在 Jdy2OrgGuard 里补两道（上游代码不动）：
 *  1. 事前：进控制器前先按同一口径（CompanyRoleQuotaService，含 billing 的 SeatQuota）查一次名额，不够直接回和上游相同的错误，
 *     users-service 一行都不写。事务里的那次检查照旧保留（并发兜底）。
 *  2. 事后：请求失败（任何非 2xx）时，如果这个手机号在请求前不是本企业成员、请求后却有了成员关系，且租户库里没有他的在职成员行，
 *     就调 users-service 的 membership-removed 撤掉（与「移除成员」同一个接口：删关系 + 吊销该企业 token；企业创建人不会被删）。
 */
final class MemberCreateGuard
{
    /** 新增成员请求进控制器前的名额预检。null = 放行。 */
    public static function precheckQuota(Request $request, int $companyId): ?JsonResponse
    {
        $level = (string) $request->input('permission_level', '');
        if (! in_array($level, [IamUser::PERMISSION_SUPER_ADMIN, IamUser::PERMISSION_ADMIN, IamUser::PERMISSION_EMPLOYEE], true)) {
            return null; // 交给上游的参数校验
        }
        try {
            app(CompanyRoleQuotaService::class)->assertCanOccupyRole($companyId, $level);
        } catch (BillingDenied $e) {
            return $e->render();
        } catch (OrgMemberQuotaExceededException $e) {
            // 与上游 OrgController::storeMember 的同一分支一致
            return response()->json([
                'code' => 'PLAN_ROLE_QUOTA_EXCEEDED',
                'message' => $e->getMessage(),
                'role' => $e->role,
                'used' => $e->used,
                'limit' => $e->limit,
            ], 409);
        } catch (Throwable $e) {
            // 套餐取不到等：不在这里拦，上游事务里会再判一次并给出它自己的错误
            Log::info('jdy2.member_create.precheck_skipped', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * 部门、工号、级别这些只看本企业数据就能判断的，在 users-service 代开账号之前先查（XC 第 8 条）。
     * 上游是先代开账号再查部门，部门编号不对时平台账号已经建好了。null = 放行；参数不全的也放行，由上游回 422。
     * 没有成员管理权限的人不在这里回答，免得拿它试探部门编号。
     */
    public static function precheckLocal(Request $request, int $companyId, int $operatorId): ?JsonResponse
    {
        $data = $request->all();
        $blank = static fn (string $k): bool => ! is_string($data[$k] ?? null) || trim($data[$k]) === '';
        if ($blank('mobile') || $blank('display_name') || $blank('permission_level') || (! isset($data['dept_id']) && ! isset($data['departments']))) {
            return null;
        }
        try {
            if (app(MemberMenuGrantService::class)->canManageGrants($companyId, $operatorId)) {
                app(OrgMemberService::class)->prepareMemberWrite($companyId, 0, $data);
            }
        } catch (OrgDeptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgMemberConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (Throwable $e) {
            Log::info('jdy2.member_create.local_check_skipped', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * 导入前记下哪些手机号还不是本企业成员。导入也是先代开账号，再查工号重复和名额，失败的行同样会留下半条成员记录。
     *
     * @return list<string>|null null = 查不到，事后不补偿
     */
    public static function snapshotImport(Request $request, int $companyId): ?array
    {
        $mobiles = [];
        foreach ((array) $request->input('rows') as $row) {
            foreach (is_array($row) ? $row : [] as $value) {
                // 表头有好几种写法，这里不认列名，长得像手机号的都查
                if (is_scalar($value) && preg_match('/^1\d{10}$/', trim((string) $value)) === 1) {
                    $mobiles[trim((string) $value)] = true;
                }
            }
        }
        $mobiles = array_map('strval', array_keys($mobiles));
        if ($mobiles === [] || count($mobiles) > 600) {
            return null;
        }
        try {
            $known = self::memberships($mobiles, $companyId);
        } catch (Throwable) {
            return null;
        }

        return array_values(array_filter($mobiles, static fn (string $m): bool => ! isset($known[$m])));
    }

    /**
     * 这些手机号里哪些已经是本企业成员。不用上游的 lookupByMobiles：它要求键是字符串，而 PHP 会把纯数字的手机号键转成整数，
     * 结果永远是空的。
     *
     * @param  list<string>  $mobiles
     * @return array<int|string, int> 手机号 => 平台用户编号
     */
    private static function memberships(array $mobiles, int $companyId): array
    {
        $items = Http::timeout(30)->acceptJson()
            ->post(rtrim((string) config('services.users.base_url', ''), '/').'/api/v1/users/lookup-by-mobiles', ['mobiles' => $mobiles, 'company_id' => $companyId])
            ->throw()->json('items');
        $found = [];
        foreach (is_array($items) ? $items : [] as $mobile => $profile) {
            if (is_array($profile) && (int) ($profile['id'] ?? 0) > 0 && ($profile['member_status'] ?? null) !== null) {
                $found[$mobile] = (int) $profile['id'];
            }
        }

        return $found;
    }

    /** @param  list<string>  $mobiles  导入前不是成员的手机号 */
    public static function rollbackImport(int $companyId, array $mobiles): void
    {
        if ($mobiles === []) {
            return;
        }
        try {
            $ids = array_values(self::memberships($mobiles, $companyId));
            $written = IamUser::query()->where('company_id', $companyId)->whereIn('user_id', $ids)->pluck('user_id')->map('intval')->all();
        } catch (Throwable $e) {
            Log::error('jdy2.member_create.import_check_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return;
        }
        foreach (array_diff($ids, $written) as $userId) {
            self::removeMembership($companyId, $userId);
        }
    }

    /**
     * 请求前记下：这个手机号对应的平台账号（没有则 0）、当时是不是本企业成员。查不到 users-service 时返回 null（事后不做补偿）。
     *
     * @return array{user_id: int, member: bool}|null
     */
    public static function snapshot(Request $request, int $companyId): ?array
    {
        $mobile = trim((string) $request->input('mobile', ''));
        if ($mobile === '') {
            return null;
        }
        $profile = self::lookup($mobile, $companyId);
        if ($profile === false) {
            return null;
        }

        return $profile === null
            ? ['user_id' => 0, 'member' => false]
            : ['user_id' => (int) $profile['id'], 'member' => ($profile['member_status'] ?? null) !== null];
    }

    /**
     * 新增失败后的补偿：请求前不是成员、现在却有成员关系、租户库里也没有他的在职成员行 → 撤掉成员关系。
     *
     * @param  array{user_id: int, member: bool}|null  $before
     */
    public static function rollbackGhost(Request $request, int $companyId, ?array $before): void
    {
        if ($before === null || $before['member']) {
            return;
        }
        $mobile = trim((string) $request->input('mobile', ''));
        $profile = self::lookup($mobile, $companyId);
        if (! is_array($profile) || ($profile['member_status'] ?? null) === null) {
            return; // 没留下成员关系
        }
        $userId = (int) $profile['id'];
        if ($userId <= 0) {
            return;
        }
        try {
            $hasIam = IamUser::query()->where('company_id', $companyId)->where('user_id', $userId)->exists();
        } catch (Throwable $e) {
            Log::error('jdy2.member_create.ghost_check_failed', ['company_id' => $companyId, 'user_id' => $userId, 'error' => $e->getMessage()]);

            return;
        }
        if ($hasIam) {
            return; // 租户库里有他（并发的另一次新增成功了）：不是幽灵
        }

        self::removeMembership($companyId, $userId);
    }

    private static function removeMembership(int $companyId, int $userId): void
    {
        $base = rtrim((string) config('services.users.base_url', ''), '/');
        try {
            $resp = Http::timeout(5)->acceptJson()->post($base.'/api/v1/internal/jdy2/membership-removed', [
                'user_id' => $userId,
                'company_id' => $companyId,
            ]);
            Log::warning('jdy2.member_create.ghost_membership_removed', [
                'company_id' => $companyId, 'user_id' => $userId, 'status' => $resp->status(), 'request_status' => 'failed',
            ]);
        } catch (Throwable $e) {
            Log::error('jdy2.member_create.ghost_remove_failed', ['company_id' => $companyId, 'user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return array{id: int, member_status: string|null}|null|false  null = 没有这个账号；false = 查询失败
     */
    private static function lookup(string $mobile, int $companyId): array|null|false
    {
        $base = rtrim((string) config('services.users.base_url', ''), '/');
        if ($mobile === '' || $base === '') {
            return false;
        }
        try {
            $resp = Http::timeout(5)->acceptJson()->get($base.'/api/v1/users/lookup', ['mobile' => $mobile, 'company_id' => $companyId]);
        } catch (Throwable $e) {
            Log::info('jdy2.member_create.lookup_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return false;
        }
        if ($resp->status() === 404) {
            return null;
        }
        $body = $resp->json();
        if (! $resp->successful() || ! is_array($body) || ! isset($body['id'])) {
            return false;
        }

        return ['id' => (int) $body['id'], 'member_status' => isset($body['member_status']) ? (string) $body['member_status'] : null];
    }
}
