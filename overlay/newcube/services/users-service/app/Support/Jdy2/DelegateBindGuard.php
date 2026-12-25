<?php

namespace App\Support\Jdy2;

use App\Domain\Auth\CompanyServiceClient;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * jdy2 overlay 新增文件（审计修复 Z-031）：管理员「代绑微信」的目标限制。
 *
 * 微信绑定存在平台账号上，全平台通用：管理员把自己的微信代绑到别人账号上之后，就能扫码登录对方在所有企业的身份。
 * 而把任意已注册手机号加为本企业成员不需要对方同意，所以上游「目标在本企业就行」的校验挡不住接管。
 *
 * 这里只允许代绑「本企业代开、而且本人还从没登录过」的账号：
 *  - 仍是初始密码状态（must_change_password）；
 *  - 从没登录过（last_login_at 为空）；
 *  - 是代开出来的账号（邮箱是代开占位地址）；
 *  - 只属于当前这一家企业（账号上没有记「谁代开的」，用「只在本企业」来判断是本企业开的）。
 * 其余账号只能本人登录后自己绑。由 20-identity.mjs 在 WechatMemberBindService::assertTargetBindable 开头调用，
 * 发票据和确认绑定两步都会经过。
 */
final class DelegateBindGuard
{
    private const PROVISION_EMAIL_SUFFIX = '@provision.newcube.local';

    /**
     * @throws AuthorizationException
     */
    public static function assertTarget(User $target, int $companyId): void
    {
        if (! self::isProvisionedHereAndNeverLoggedIn($target, $companyId)) {
            throw new AuthorizationException('只能为本企业代开且尚未登录过的账号代绑微信，其他成员请本人登录后自行绑定。');
        }
    }

    /**
     * XC1：不能给级别比自己高的人代绑。绑上自己的微信就能以对方身份登录，和改手机号是一回事。
     * 发票据和确认绑定各查一次，级别以 company-service 为准；对方级别认不出来按最高算，不让绑。同级和以前一样。
     *
     * @param  array<string, mixed>  $targetProfile
     *
     * @throws AuthorizationException
     */
    public static function assertNotHigher(CompanyServiceClient $company, int $companyId, int $operatorId, array $targetProfile): void
    {
        $ranks = ['employee' => 1, 'admin' => 2, 'super_admin' => 3];
        $operator = $ranks[(string) ($company->orgPlatformUserProfile($companyId, $operatorId)['permission_level'] ?? '')] ?? 0;
        $target = $ranks[(string) ($targetProfile['permission_level'] ?? '')] ?? 4;
        if ($target > $operator) {
            throw new AuthorizationException('不能为级别比自己高的成员代绑微信。');
        }
        // 下面两个开关缺省关，含义见 config/jdy2.php；company-service 的 MemberRank 是同一套规则
        if ((bool) config('jdy2.admin_first_login_guard', false) && $target >= 2 && $operator < 3) {
            throw new AuthorizationException('这位管理员还没有登录过，微信只能由超级管理员代绑。');
        }
        if ((bool) config('jdy2.peer_account_guard', false) && $target === $operator
            && ! ($operator === 3 && (int) ($company->getCompanyById($companyId)['creator_user_id'] ?? 0) === $operatorId)) {
            throw new AuthorizationException('只能为级别低于自己的成员代绑微信。');
        }
    }

    /**
     * 同一个判断的批量版，给成员列表用（收尾：前端按它决定手机号能不能改、要不要显示代绑按钮）。两条查询，不按人循环。
     *
     * @param  list<int>  $userIds
     * @return array<int, bool> user_id => 是否「本企业代开且从未登录」
     */
    public static function managedMap(array $userIds, int $companyId): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        $map = array_fill_keys($userIds, false);
        if ($userIds === [] || $companyId <= 0) {
            return $map;
        }

        $candidates = User::query()
            ->whereIn('id', $userIds)
            ->where('must_change_password', true)
            ->whereNull('last_login_at')
            ->where('email', 'like', '%'.self::PROVISION_EMAIL_SUFFIX)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        if ($candidates === []) {
            return $map;
        }

        $companiesByUser = [];
        foreach (UserCompany::query()->whereIn('user_id', $candidates)->get(['user_id', 'company_id']) as $row) {
            $companiesByUser[(int) $row->user_id][] = (int) $row->company_id;
        }
        foreach ($candidates as $id) {
            $list = $companiesByUser[$id] ?? [];
            $map[$id] = count($list) === 1 && $list[0] === $companyId;
        }

        return $map;
    }

    /**
     * 「这个平台账号目前还完全归这家企业管」：本企业代开、本人从没登录过。
     * 改手机号的限制（见 Jdy2IdentityGuard）用的是同一个判断。
     */
    public static function isProvisionedHereAndNeverLoggedIn(User $target, int $companyId): bool
    {
        $neverLoggedIn = (bool) $target->must_change_password && $target->last_login_at === null;
        $provisioned = str_ends_with((string) $target->email, self::PROVISION_EMAIL_SUFFIX);
        if (! $neverLoggedIn || ! $provisioned || $companyId <= 0) {
            return false;
        }

        $companyIds = UserCompany::query()
            ->where('user_id', (int) $target->id)
            ->pluck('company_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return count($companyIds) === 1 && $companyIds[0] === $companyId;
    }
}
