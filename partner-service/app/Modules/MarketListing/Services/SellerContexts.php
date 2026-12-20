<?php

namespace App\Modules\MarketListing\Services;

use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\DepositMonitor;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\Rules;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 卖家上下文（契约 §5.1 P1）与定价上下文（P2）：M2 §1.1 四道闸门要的全部数据都从这里出，market 只做判断。
 *
 *   seller(companyId, userId)        企业是不是伙伴、各身份（状态 / 标记 / 有效能力 / 等级）、团队角色、保证金、主营类目白名单、上架配额、评分
 *   pricing(subjectId, membershipId) 定价引擎 scope 维度：等级、套餐、角色、评分档、类目白名单、配额、保证金达标、佣金档、结算周期
 *
 * 团队角色口径（M2 §1.3 → 现有伙伴团队分工）：SUPER_ADMIN→owner、PARTNER_ADMIN→partner_admin、FINANCE→finance、
 * COOP_MANAGER→sales、DELEGATE_STAFF→engineer、PRODUCT_OPS（若平台以后加这个分工）→product_ops。
 * 「作品运营」现在没有对应的团队分工（Core 的 STAFF_ROLES 里没有），先由伙伴管理员承担，见交接单。
 */
class SellerContexts
{
    public const TEAM_ROLE_MAP = ['SUPER_ADMIN' => 'owner', 'PARTNER_ADMIN' => 'partner_admin', 'PRODUCT_OPS' => 'product_ops', 'FINANCE' => 'finance',
        'COOP_MANAGER' => 'sales', 'DELEGATE_STAFF' => 'engineer'];

    /** 挡住「新上架」的限制标记（M2 §1.1 ①）；GRACE 期间也不能新上架，只能维护 */
    public const RESTRICT_FLAGS = ['PLATFORM_FROZEN', 'ARREARS', 'EXPELLED', 'QUALIFICATION_EXPIRED'];

    public function __construct(
        private readonly PartnerDirectory $directory,
        private readonly PartnerEntitlements $entitlements,
        private readonly DepositMonitor $deposits,
        private readonly BillingClient $billing,
    ) {}

    /** @return array<string, mixed>|null 不是伙伴返回 null */
    public function seller(int $companyId, int $userId): ?array
    {
        $subject = $this->directory->subjectByCompany($companyId);
        if ($subject === null) {
            return null;
        }
        $sid = (int) $subject['id'];
        $memberships = array_values(array_filter($this->directory->memberships($sid), static fn (array $m) => ! Rules::isTerminal($m['status'])));
        if ($memberships === []) {
            return null;
        }
        $staff = $userId > 0 ? $this->directory->staffRoles($companyId, $userId) : [];
        $team = [];
        foreach ($staff as $r) {
            if (isset(self::TEAM_ROLE_MAP[$r])) {
                $team[] = self::TEAM_ROLE_MAP[$r];
            }
        }
        $caps = [];
        foreach ($memberships as $m) {
            $caps = array_merge($caps, $m['effective_capabilities']);
        }

        return [
            'subject_id' => $sid,
            'company_id' => $companyId,
            'name' => $subject['name'],
            'subject_type' => $subject['subject_type'],
            'status_summary' => $subject['status_summary'],
            'memberships' => array_map(fn (array $m) => $this->shapeMembership($m), $memberships),
            'team_roles' => array_values(array_unique($team)),
            'staff_roles' => $staff,
            'capabilities' => array_values(array_unique($caps)),
            'deposit' => $this->deposit($sid),
            'categories_allowed' => $this->categories($sid),
            'quota' => $this->quota($sid),
            'score' => $this->score($sid),
            'receivable' => $this->receivable($sid, $companyId),
        ];
    }

    /** @return array<string, mixed> */
    public function pricing(int $subjectId, ?int $membershipId = null): array
    {
        $subject = $this->directory->subject($subjectId) ?? throw PartnerException::notFound();
        $all = array_values(array_filter($this->directory->memberships($subjectId), static fn (array $m) => ! Rules::isTerminal($m['status'])));
        $m = null;
        if ($membershipId !== null && $membershipId > 0) {
            foreach ($all as $x) {
                if ($x['id'] === $membershipId) {
                    $m = $x;
                }
            }
            if ($m === null) {
                throw PartnerException::validation(['membership_id' => ['这个身份不属于该伙伴，或已终结']]);
            }
        } else {
            // 没指定上架角色：取有上架能力、档位最高的身份
            usort($all, static fn ($a, $b) => [$b['tier_rank'], $b['id']] <=> [$a['tier_rank'], $a['id']]);
            foreach ($all as $x) {
                if (array_intersect(['CAP_LIST_SOFTWARE', 'CAP_LIST_SERVICE'], $x['effective_capabilities']) !== []) {
                    $m = $x;
                    break;
                }
            }
            $m ??= $all[0] ?? null;
        }
        $score = $this->score($subjectId);

        return [
            'subject_id' => $subjectId,
            'company_id' => $subject['company_id'],
            'name' => $subject['name'],
            'membership_id' => $m['id'] ?? null,
            'status' => $m['status'] ?? 'NONE',
            'flags' => $m['flags'] ?? [],
            'level' => $m !== null ? $this->level((int) $m['tier_rank']) : null,
            'tier_rank' => $m['tier_rank'] ?? 0,
            'plan_id' => $m['plan_id'] ?? null,
            'plan_code' => $m['plan_code'] ?? null,
            'role_type_code' => $m['role_type_code'] ?? null,
            'capabilities' => $m['effective_capabilities'] ?? [],
            'score' => $score['total'] ?? null,
            'score_band' => $score['band'] ?? null,
            'categories_allowed' => $this->categories($subjectId),
            'quota' => $this->quota($subjectId),
            'deposit' => $this->deposit($subjectId),
            'commission_tier' => $this->safeValue($subjectId, 'p_commission_tier'),
            'settlement_cycle' => $this->safeValue($subjectId, 'p_settlement_cycle'),
        ];
    }

    public function level(int $tierRank): string
    {
        return (string) (config('market_listing.levels')[$tierRank] ?? 'T'.$tierRank);
    }

    /** @return list<int> 主营类目白名单（market 后台类目 id）；空 = 平台还没限定（邀请制下由白名单把关，见交接单） */
    public function categories(int $subjectId): array
    {
        return DB::table('pml_category_whitelists')->where('subject_id', $subjectId)->where('status', 'ACTIVE')->orderBy('category_id')
            ->pluck('category_id')->map(fn ($v) => (int) $v)->all();
    }

    /** 平台改主营类目白名单（整体覆盖） @param list<int> $categoryIds */
    public function setCategories(int $subjectId, array $categoryIds, int $operatorId): array
    {
        $this->directory->subject($subjectId) ?? throw PartnerException::notFound();
        $ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn ($v) => $v > 0)));
        DB::transaction(function () use ($subjectId, $ids, $operatorId) {
            DB::table('pml_category_whitelists')->where('subject_id', $subjectId)->whereNotIn('category_id', $ids ?: [0])
                ->update(['status' => 'REMOVED', 'updated_by' => $operatorId, 'updated_at' => now()]);
            foreach ($ids as $c) {
                DB::table('pml_category_whitelists')->updateOrInsert(['subject_id' => $subjectId, 'category_id' => $c],
                    ['status' => 'ACTIVE', 'updated_by' => $operatorId, 'updated_at' => now(), 'created_at' => now()]);
            }
        });

        return $this->categories($subjectId);
    }

    /** @return array<string, array{limit:int, used:int}> */
    public function quota(int $subjectId): array
    {
        $out = [];
        foreach ((array) config('market_listing.quota_keys') as $key) {
            try {
                $c = $this->entitlements->check($subjectId, (string) $key, 0);
                $out[$key] = ['limit' => (int) $c['limit'], 'used' => (int) $c['used']];
            } catch (PartnerException) {
                $out[$key] = ['limit' => 0, 'used' => 0]; // 计量项还没种（MarketListingSeeder 没跑）：按 0 处理，闸门会拦
            }
        }

        return $out;
    }

    /**
     * 保证金（M2 §1.1 ④）：required = 各身份套餐要求之和；balance 问 billing 的 DEPOSIT 钱包（问不到为 null）；
     * shortfall = 已被打上 DEPOSIT_SHORTFALL 标记。按商品类型的更高要求（服务 ≥ 1 万）由 market 的定价规则字段 listing_deposit_min_cents 比对 balance。
     *
     * @return array{required_cents:int, balance_cents:?int, shortfall:bool}
     */
    public function deposit(int $subjectId): array
    {
        $required = $this->deposits->requiredCents($subjectId);
        $companyId = DB::table('pt_subjects')->where('id', $subjectId)->value('company_id');
        $balance = null;
        if ($companyId) {
            try {
                $w = $this->billing->typedWallets((int) $companyId);
                $balance = (int) ($w['DEPOSIT']['available_cents'] ?? 0);
            } catch (Throwable $e) {
                Log::info('market_listing.deposit_unknown', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);
            }
        }
        $flagged = DB::table('pt_memberships')->where('subject_id', $subjectId)->whereNotIn('status', Rules::TERMINAL)->get(['hold_flags'])
            ->contains(fn ($m) => in_array('DEPOSIT_SHORTFALL', Clock::decode($m->hold_flags), true));

        return ['required_cents' => $required, 'balance_cents' => $balance, 'shortfall' => $flagged];
    }

    /** @return array{total:?float, band:?string} */
    public function score(int $subjectId): array
    {
        $q = 'App\\Modules\\Score\\Services\\ScoreQuery';
        if (! class_exists($q)) {
            return ['total' => null, 'band' => null];
        }
        try {
            $s = app($q)->scoreOf($subjectId);
        } catch (Throwable) {
            $s = null;
        }

        return ['total' => $s['total'] ?? null, 'band' => $s['tier'] ?? null];
    }

    /** MH §4：P1、P6 查伙伴应付平台款（逾期欠款）。billing 不可用 = null，由 market 决定 fail-closed */
    public function receivable(int $subjectId, int $companyId): ?array
    {
        try {
            $r = $this->billing->send('GET', '/partners/'.$subjectId.'/receivable-summary', $companyId);

            return ['has_overdue_debt' => (bool) ($r['has_overdue_debt'] ?? false), 'net_receivable_cents' => (int) ($r['net_receivable_cents'] ?? 0),
                'unsettled_cents' => (int) ($r['unsettled_cents'] ?? 0), 'overdue_debt_cents' => (int) ($r['overdue_debt_cents'] ?? 0)];
        } catch (Throwable $e) {
            Log::info('market_listing.receivable_unknown', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array<string, mixed> */
    private function shapeMembership(array $m): array
    {
        $flags = $m['flags'];

        return [
            'id' => $m['id'], 'role_type_code' => $m['role_type_code'], 'role_type_name' => $m['role_type_name'], 'plan_id' => $m['plan_id'],
            'plan_code' => $m['plan_code'], 'plan_name' => $m['plan_name'], 'tier_rank' => $m['tier_rank'], 'level' => $this->level((int) $m['tier_rank']),
            'status' => $m['status'], 'flags' => $flags, 'capabilities' => $m['effective_capabilities'],
            // 能不能「新上架」：ACTIVE 且没有限制标记；GRACE 只能维护已上架商品（M2 §1.1 ①）
            'can_list_new' => $m['status'] === 'ACTIVE' && array_intersect($flags, self::RESTRICT_FLAGS) === [],
            'can_maintain' => in_array($m['status'], ['ACTIVE', 'GRACE'], true) && array_intersect($flags, ['PLATFORM_FROZEN', 'EXPELLED']) === [],
            'expires_at' => $m['expires_at'],
        ];
    }

    private function safeValue(int $subjectId, string $key): mixed
    {
        try {
            return $this->entitlements->value($subjectId, $key);
        } catch (PartnerException) {
            return null;
        }
    }
}
