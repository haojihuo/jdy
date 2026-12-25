<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * GET /internal/partner/menu-context（契约 §6.2、§8；Z15）。网关 InjectPartnerMenus 按这个结果插菜单，缓存 60 秒。
 * 返回 {service_provider, service_provider_items[], partner_center:{visible, items[]}, platform[], is_partner, status, team_roles[], todo_count}
 *   - 伙伴中心：本企业有未终结的身份，且当前用户是超管或团队成员才可见；子项按 伙伴状态 × 团队角色 × 身份能力 裁剪（P6 B.3.1）；
 *   - PARTNER_DELEGATION_ENABLED=false 时三端都不下发委托相关页（契约 §7）；
 *   - 平台管理员返回 platform 列表（platform-manage_partner-*）。
 */
class MenuContext
{
    /** V2（product/20 V6，N1）：去掉旧的「伙伴套餐」「钱包类型」（年费 / 保证金 / 预存款）；加「合作等级与分成规则」「手工指定等级」 */
    public const PLATFORM_ITEMS = [
        'platform-manage_partner-roles', 'platform-manage_partner-tiers', 'platform-manage_partner-tier-assign', 'platform-manage_partner-list',
        'platform-manage_partner-conditions', 'platform-manage_partner-flows', 'platform-manage_partner-reviews', 'platform-manage_partner-directory',
        'platform-manage_partner-leads', 'platform-manage_partner-coop', 'platform-manage_partner-delegations', 'platform-manage_partner-score',
        'platform-manage_partner-complaints', 'platform-manage_partner-reports',
        'platform-manage_partner-sandbox-residuals', // 委托第二批 W1 残留清理队列（不受委托开关控制，第一批遗留的残留也要能处理）
        'platform-manage_partner-promo-templates', // PV 推广模板（PARTNER_PROMO_VIDEO_ENABLED=false 时不下发）
        'platform-manage_partner-referral', // PR 推荐归属（PARTNER_REFERRAL_ENABLED=false 时不下发）
        'platform-manage_partner-commission', // N2 推广佣金：明细 / 月度账单审核 / 分成规则（PARTNER_COMMISSION_ENABLED=false 时不下发）
    ];

    public function __construct(private readonly PartnerDirectory $directory, private readonly CompanyDirectory $companies) {}

    /** $companyRole / $platformAdmin 由网关传（推荐）；不传时超管查只读库、平台管理员按平台企业 + 超管判断 */
    public function build(int $companyId, int $userId, ?string $companyRole = null, ?bool $platformAdmin = null): array
    {
        $key = 'pt:menu:'.$companyId.':'.$userId.':'.($companyRole ?? '-').':'.($platformAdmin === null ? '-' : (int) $platformAdmin).':'.$this->fingerprint($companyId, $userId);

        return Cache::remember($key, (int) config('partner.menu_cache_seconds', 60), fn () => $this->compute($companyId, $userId, $companyRole, $platformAdmin));
    }

    /**
     * 这家企业的身份状态 + 这个人的团队分工，拼进缓存键：申请、撤回、审核结果、标记、分工一变就换键，旧缓存不再命中。
     * 直接读库而不是发「清缓存」：缓存放本机文件还是共用都对，不会漏掉别的机器，也不影响别的企业。
     */
    private function fingerprint(int $companyId, int $userId): string
    {
        $ms = DB::table('pt_memberships as m')->join('pt_subjects as s', 's.id', '=', 'm.subject_id')
            ->where('s.company_id', $companyId)->orderBy('m.id')->get(['m.id', 'm.status', 'm.revision', 's.status as subject_status']);
        $roles = DB::table('pt_company_staff')->where('company_id', $companyId)->where('user_id', $userId)->orderBy('role')->pluck('role')->all();

        return substr(sha1(json_encode([$ms->all(), $roles])), 0, 16);
    }

    private function compute(int $companyId, int $userId, ?string $companyRole, ?bool $platformAdmin): array
    {
        $delegation = (bool) config('partner.delegation_enabled');
        $isSuper = $companyRole !== null ? $companyRole === 'super_admin' : (bool) $this->companies->isSuperAdmin($companyId, $userId);
        $isAdmin = $isSuper || $companyRole === 'admin';
        $isPlatformCompany = in_array($companyId, (array) config('partner.platform_company_ids'), true);
        $platformAdmin ??= $isPlatformCompany && $isSuper;

        // 企业端「服务商」：全员可见名录；合作页超管 / 管理员（员工走现有成员菜单授权，网关处理）；委托页超管
        $sp = ['service-provider_directory', 'service-provider_profile', 'service-provider_feedback'];
        if ($isAdmin) {
            $sp[] = 'service-provider_cooperations';
        }
        if ($isSuper && $delegation) {
            $sp[] = 'service-provider_delegations';
            $sp[] = 'service-provider_delegation-review';
        }

        $subject = $this->directory->subjectByCompany($companyId);
        $memberships = $subject ? $this->directory->memberships((int) $subject['id']) : [];
        $live = array_values(array_filter($memberships, fn ($m) => $m['live']));
        $roles = $this->rolesFor($companyId, $userId, $isSuper);
        $visible = $live !== [] && $roles !== [];
        $items = $visible ? $this->centerItems($live, $roles, $delegation) : [];
        $todo = $visible ? (int) DB::table('pt_todos')->where('company_id', $companyId)->where('status', 'OPEN')
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $userId))->whereNotIn('kind', self::hiddenTodoKinds($roles))->count() : 0;

        $platform = [];
        if ($platformAdmin) {
            $promo = (bool) config('promo.enabled');
            $referral = (bool) config('referral.enabled');
            $platform = array_values(array_filter(self::PLATFORM_ITEMS, fn ($k) => ($delegation || $k !== 'platform-manage_partner-delegations')
                && ($promo || $k !== 'platform-manage_partner-promo-templates')
                && ($referral || $k !== 'platform-manage_partner-referral')));
            if (! config('commission.enabled', true)) { // N2
                $platform = array_values(array_diff($platform, ['platform-manage_partner-commission']));
            }
        }

        return [
            'service_provider' => true,
            'service_provider_items' => $sp,
            'partner_center' => ['visible' => $visible, 'items' => $items],
            'platform' => $platform,
            'is_partner' => $live !== [],
            'status' => $subject['status_summary'] ?? null,
            'team_roles' => $roles,
            'todo_count' => $todo,
            'can_join' => $isSuper && ! $isPlatformCompany && ! in_array($companyId, (array) config('partner.bridge_company_ids'), true) && ($subject === null || $subject['status'] !== 'BLACKLISTED'),
        ];
    }

    /**
     * 不该看投诉的团队成员（只有交付、财务角色），待办里也不显示投诉申辩。待办列表和菜单角标共用。
     *
     * @param list<string> $roles @return list<string>
     */
    public static function hiddenTodoKinds(array $roles): array
    {
        return array_intersect(['SUPER_ADMIN', ...\App\Modules\Score\Services\Complaints::PARTNER_ROLES], $roles) !== [] ? [] : ['score.complaint_defense'];
    }

    /** @return list<string> */
    private function rolesFor(int $companyId, int $userId, bool $isSuper): array
    {
        if ($isSuper) {
            return ['SUPER_ADMIN', ...Rules::STAFF_ROLES];
        }

        return DB::table('pt_company_staff')->where('company_id', $companyId)->where('user_id', $userId)->orderBy('role')->pluck('role')->map(fn ($r) => (string) $r)->all();
    }

    /** @return list<string> */
    private function centerItems(array $live, array $roles, bool $delegation): array
    {
        $has = fn (string ...$r) => in_array('SUPER_ADMIN', $roles, true) || array_intersect($r, $roles) !== [];
        $statuses = array_column($live, 'status');
        $working = array_intersect($statuses, ['ACTIVE', 'GRACE']) !== [];
        $established = array_diff($statuses, ['APPLYING', 'ONBOARDING']) !== [];
        $cap = function (string ...$caps) use ($live): bool {
            foreach ($live as $m) {
                if (array_intersect($caps, $m['effective_capabilities']) !== []) {
                    return true;
                }
            }

            return false;
        };

        $items = ['partner-center_overview'];
        if ($has('PARTNER_ADMIN')) {
            $items[] = 'partner-center_profile';
        }
        if ($established) {
            if ($has('PARTNER_ADMIN')) {
                $items[] = 'partner-center_memberships';
            }
            // V2（N1）：不再有伙伴钱包（预存款 / 保证金）页 partner-center_wallets
            $items[] = 'partner-center_score';
        }
        if ($working) {
            if ($has('PARTNER_ADMIN', 'COOP_MANAGER') && $cap('CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH')) {
                $items[] = 'partner-center_customers';
            }
            if ($has('PARTNER_ADMIN', 'COOP_MANAGER') && $cap('CAP_OUTREACH_POOL', 'CAP_OUTREACH_SEARCH')) {
                $items[] = 'partner-center_pool';
            }
            if ($delegation && $has('PARTNER_ADMIN', 'DELEGATE_STAFF') && $cap('CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA')) {
                $items[] = 'partner-center_delegations';
            }
            // PV 推广（契约 product/19 D2：所有有效会员都有，不按角色能力卡）；开关关着不下发
            if (config('promo.enabled')) {
                $items[] = 'partner-center_promo';
            }
        }
        // N2 推广收益（佣金明细 / 账单 / 提现）：已入驻的伙伴，超管 / 伙伴事务管理员 / 财务；开关关着不下发
        if ($established && $has('PARTNER_ADMIN', 'FINANCE') && config('commission.enabled', true)) {
            $items[] = 'partner-center_earnings';
        }
        if ($has('PARTNER_ADMIN')) {
            $items[] = 'partner-center_team';
        }

        return array_values(array_unique($items));
    }
}
