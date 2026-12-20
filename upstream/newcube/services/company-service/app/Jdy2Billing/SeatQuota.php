<?php

namespace App\Jdy2Billing;

use App\Domain\Org\UsersServiceClient;
use App\Models\Tenant\IamUser;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：成员 / 管理员 / 超级管理员名额改读 billing 权益（契约 §3 max_employees 等）。
 *
 * 由 patches.d/50-billing-services.mjs 在 CompanyRoleQuotaService 两个方法开头各插一行调用：
 *   assertCanOccupyRole：allows() 返回 true 就直接放行，false 走上游原逻辑（rules-service 的 plan_quotas）；
 *   importSeatBudget   ：budget() 返回 false 走上游原逻辑，否则用它的结果。
 * 两处都已在成员写事务里，计数照上游加 lockForUpdate。
 *
 * 口径：按角色分别计（与上游、rules 套餐一致：max_employees 只数「员工」角色）；软删除的不算；
 * 冻结的成员不算（契约 §7 C 行）。冻结状态在 users-service，所以只在「不算冻结就已经满了」时才去问，
 * 平时不在锁里多发 HTTP；问不到就按全部计（偏严，与上游一致）。
 */
final class SeatQuota
{
    private const ROLE_TO_METER = [
        IamUser::PERMISSION_SUPER_ADMIN => 'max_super_admins',
        IamUser::PERMISSION_ADMIN => 'max_admins',
        IamUser::PERMISSION_EMPLOYEE => 'max_employees',
    ];

    /**
     * true = billing 放行；抛 BillingDenied = billing 拒绝；false = 回落上游。
     */
    public static function allows(int $companyId, string $permissionLevel, ?int $excludeIamUserId = null): bool
    {
        $meter = self::ROLE_TO_METER[$permissionLevel] ?? null;
        if ($meter === null) {
            return false; // 角色无效：交给上游报错
        }
        $limit = BillingGate::effectiveLimit($companyId, $meter);
        if ($limit === null) {
            return false;
        }
        if ($limit < 0) {
            return true;
        }

        $current = self::activeSeats($companyId, $permissionLevel, $excludeIamUserId, $limit);

        return BillingGate::stock($companyId, $meter, $current) === true;
    }

    /**
     * 批量导入的名额预算。false = 回落上游；null = 不限；否则 {remaining, limit}。
     *
     * @return array{remaining: int, limit: int}|null|false
     */
    public static function budget(int $companyId, string $permissionLevel): array|null|false
    {
        $meter = self::ROLE_TO_METER[$permissionLevel] ?? null;
        if ($meter === null) {
            return false;
        }
        $limit = BillingGate::effectiveLimit($companyId, $meter);
        if ($limit === null) {
            return false;
        }
        if ($limit < 0) {
            return null;
        }
        $current = self::activeSeats($companyId, $permissionLevel, null, $limit);

        // 预算按快照里的上限算；导入是批量的，不逐条问 /check。超出的行由上游按「名额不足」逐行报错
        return ['remaining' => max(0, $limit - $current), 'limit' => $limit];
    }

    /**
     * 当前占用（不含冻结）。先数全部；只有全部已经 ≥ 上限时才去 users-service 查冻结，减掉冻结的。
     */
    public static function activeSeats(int $companyId, string $permissionLevel, ?int $excludeIamUserId, int $limit): int
    {
        $query = IamUser::query()
            ->where('company_id', $companyId)
            ->where('permission_level', $permissionLevel);
        if ($excludeIamUserId !== null && $excludeIamUserId > 0) {
            $query->where('id', '!=', $excludeIamUserId);
        }
        $userIds = $query->lockForUpdate()->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
        $total = count($userIds);
        if ($total + 1 <= $limit) {
            return $total;
        }

        return $total - self::frozenCount($companyId, $userIds);
    }

    /**
     * @param  list<int>  $userIds
     */
    private static function frozenCount(int $companyId, array $userIds): int
    {
        $userIds = array_values(array_filter($userIds, static fn (int $id) => $id > 0));
        if ($userIds === []) {
            return 0;
        }
        try {
            $profiles = app(UsersServiceClient::class)->batchProfiles($userIds, $companyId);
        } catch (Throwable $e) {
            Log::warning('jdy2_billing.frozen_lookup_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return 0;
        }
        $frozen = 0;
        foreach ($profiles as $profile) {
            if (is_array($profile) && ($profile['member_status'] ?? null) === 'frozen') {
                $frozen++;
            }
        }

        return $frozen;
    }
}
