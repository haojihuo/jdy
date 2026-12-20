<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\PartnerTier;
use App\Modules\Core\Events\PartnerEvents;
use App\Support\Clock;
use App\Support\PartnerException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 合作等级引擎（product/20 §1.2、N1）。
 *
 * 计数：「有效推广组织」= 推广项目的有效客户（pr_bindings：status=ACTIVE 且 effective_at 不为空，口径见 Referral\Stats\EffectiveClients），
 *       按 effective_at 落在过去 PARTNER_TIER_WINDOW_MONTHS（默认 12）个月滚动窗口内去重计数（company_id 本身唯一）。只读推广表，不改它。
 * 目标等级 = max(按计数能达到的最高等级, 平台手工指定的保底等级)。
 *   - 晋级：立即生效（每日任务 + 开通时 + 平台「立即复核」），换到对应权益套餐、通知伙伴；
 *   - 降级：只在月度复核（每月 1 日）发起：先通知、宽限 PARTNER_TIER_DOWNGRADE_GRACE_DAYS（默认 30）天；到期那天再算一次，仍不达标才降，
 *     期间回到门槛则取消；
 *   - 手工指定：DualReview（TIER_ASSIGN，发起人 + 另一位平台管理员复核、必填原因、审计），立即生效，并作为保底等级；指定 AUTO = 取消保底。
 * 只对「合作伙伴」角色（PARTNER）且身份生效中（ACTIVE / GRACE）的主体评估；退出后时间线记 EXIT（tierAt 返回 NONE）。
 * 等级时间线 pt_tier_history 只插入，tierAt() 按它取历史等级。
 */
class TierEngine implements PartnerTier
{
    public function __construct(private readonly TierCatalog $catalog, private readonly Notifier $notifier) {}

    // ================================================================ 契约（product/20 §3）

    public function tierAt(int $subjectId, CarbonInterface $at): array
    {
        $h = DB::table('pt_tier_history')->where('subject_id', $subjectId)->where('changes_tier', true)
            ->where('effective_at', '<=', $at->format('Y-m-d H:i:s'))->orderByDesc('effective_at')->orderByDesc('id')->first();
        if ($h === null || $h->to_code === null || $h->to_code === 'NONE') {
            return ['code' => 'NONE', 'first_rate_bp' => 0, 'renew_rate_bp' => 0, 'app_rate_bp' => 0, 'name' => '非合作伙伴', 'rank' => 0, 'config_version' => 0, 'since' => $h?->effective_at];
        }
        $v = $this->catalog->versionAt((string) $h->to_code, $at);

        return [
            'code' => (string) $h->to_code,
            'first_rate_bp' => (int) ($v['first_rate_bp'] ?? 0), 'renew_rate_bp' => (int) ($v['renew_rate_bp'] ?? 0), 'app_rate_bp' => (int) ($v['app_rate_bp'] ?? 0),
            'name' => (string) ($v['name'] ?? $h->to_code), 'rank' => (int) ($v['rank'] ?? 0), 'config_version' => (int) ($v['version'] ?? 0),
            'since' => CarbonImmutable::parse((string) $h->effective_at, Clock::TZ)->toIso8601String(),
        ];
    }

    // ================================================================ 计数与查询

    public function windowMonths(): int
    {
        return max(1, (int) config('partner.tier.window_months', 12));
    }

    public function graceDays(): int
    {
        return max(0, (int) config('partner.tier.downgrade_grace_days', 30));
    }

    /** 过去 N 个月的有效推广组织数（截至 $at） */
    public function countClients(int $subjectId, ?CarbonInterface $at = null): int
    {
        $at = $at !== null ? CarbonImmutable::instance($at) : Clock::now();

        return DB::table('pr_bindings')->where('subject_id', $subjectId)->where('status', 'ACTIVE')->whereNotNull('effective_at')
            ->where('effective_at', '>', $at->subMonths($this->windowMonths())->format('Y-m-d H:i:s'))
            ->where('effective_at', '<=', $at->format('Y-m-d H:i:s'))->distinct()->count('company_id');
    }

    /** 主体当前生效中的合作伙伴身份（ACTIVE 优先） */
    public function partnerMembership(int $subjectId): ?object
    {
        return DB::table('pt_memberships')->where('subject_id', $subjectId)->where('role_type_code', TierCatalog::ROLE)->whereIn('status', Rules::ENTITLED)
            ->orderByRaw("CASE WHEN status = 'ACTIVE' THEN 0 ELSE 1 END")->orderBy('id')->first();
    }

    public function state(int $subjectId): ?object
    {
        return DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->first();
    }

    /**
     * 伙伴端 / 平台端展示用的等级概要。
     *
     * @return array<string, mixed>
     */
    public function summary(int $subjectId, bool $withHistory = true): array
    {
        $st = $this->state($subjectId);
        $clients = $this->countClients($subjectId);
        $tiers = $this->catalog->all();
        $cur = $st !== null ? $this->catalog->row((string) $st->tier_code) : null;
        $next = $cur !== null ? $this->catalog->next($cur) : null;
        $out = [
            'subject_id' => $subjectId,
            'is_partner' => $this->partnerMembership($subjectId) !== null,
            'tier' => $cur !== null ? $this->catalog->shape($cur) : null,
            'effective_clients' => $clients,
            'window_months' => $this->windowMonths(),
            'floor_tier_code' => $st?->floor_tier_code,
            'auto_tier_code' => $st?->auto_tier_code,
            'next' => $next !== null ? ['code' => (string) $next->code, 'name' => (string) $next->name, 'min_effective_clients' => (int) $next->min_effective_clients,
                'gap' => max(0, (int) $next->min_effective_clients - $clients)] : null,
            'pending_downgrade' => $st !== null && $st->pending_tier_code !== null ? [
                'to_code' => (string) $st->pending_tier_code, 'to_name' => (string) ($this->catalog->row((string) $st->pending_tier_code)->name ?? $st->pending_tier_code),
                'notified_at' => $st->pending_notified_at, 'effective_at' => $st->pending_effective_at,
            ] : null,
            'evaluated_at' => $st?->evaluated_at,
            'reviewed_at' => $st?->reviewed_at,
            'downgrade_grace_days' => $this->graceDays(),
            'tiers' => $tiers,
        ];
        if ($withHistory) {
            $out['history'] = DB::table('pt_tier_history')->where('subject_id', $subjectId)->orderByDesc('id')->limit(50)->get()
                ->map(fn ($h) => ['action' => (string) $h->action, 'from_code' => $h->from_code, 'to_code' => $h->to_code, 'effective_at' => $h->effective_at,
                    'effective_clients' => (int) $h->effective_clients, 'reason' => $h->reason, 'requested_by' => $h->requested_by !== null ? (int) $h->requested_by : null,
                    'reviewed_by' => $h->reviewed_by !== null ? (int) $h->reviewed_by : null, 'created_at' => $h->created_at])->all();
        }

        return $out;
    }

    // ================================================================ 评估

    /** 身份开通（membership.activated）时：建等级状态，直接定到能达到的等级 */
    public function onActivated(int $membershipId): void
    {
        $m = DB::table('pt_memberships')->where('id', $membershipId)->first();
        if ($m === null || $m->role_type_code !== TierCatalog::ROLE) {
            return;
        }
        $this->evaluate((int) $m->subject_id, false);
    }

    /** 身份退出（membership.exited）：时间线记 EXIT，清掉状态（再次入驻从头算） */
    public function onExited(int $subjectId): void
    {
        if ($this->partnerMembership($subjectId) !== null) {
            return;
        }
        $st = $this->state($subjectId);
        if ($st === null) {
            return;
        }
        DB::transaction(function () use ($subjectId, $st) {
            $this->history($subjectId, 'EXIT', (string) $st->tier_code, 'NONE', true, (int) $st->effective_clients, '合作伙伴身份已退出');
            DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->delete();
        });
    }

    /**
     * 评估一个主体。$monthly = 月度复核（只有它会发起降级通知）。
     *
     * @return array{result:string, from?:string, to?:string, clients?:int}
     */
    public function evaluate(int $subjectId, bool $monthly = false): array
    {
        $m = $this->partnerMembership($subjectId);
        if ($m === null) {
            return ['result' => 'skipped'];
        }
        $now = Clock::now();
        $clients = $this->countClients($subjectId, $now);
        $auto = $this->catalog->forClients($clients);
        if ($auto === null) {
            return ['result' => 'no_tiers'];
        }

        return DB::transaction(function () use ($subjectId, $m, $now, $clients, $auto, $monthly) {
            $st = DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->lockForUpdate()->first();
            $floor = $st?->floor_tier_code !== null ? $this->catalog->row((string) $st->floor_tier_code) : null;
            $target = $floor !== null && (int) $floor->rank > (int) $auto->rank ? $floor : $auto;
            $base = ['auto_tier_code' => $auto->code, 'effective_clients' => $clients, 'evaluated_at' => $now, 'updated_at' => now()] + ($monthly ? ['reviewed_at' => $now] : []);

            if ($st === null) {
                DB::table('pt_partner_tiers')->insert($base + ['subject_id' => $subjectId, 'tier_code' => $target->code, 'created_at' => now()]);
                $this->history($subjectId, 'INIT', null, (string) $target->code, true, $clients, '成为合作伙伴');
                $this->syncPlan($m, $target, 'TIER_INIT');

                return ['result' => 'init', 'to' => (string) $target->code, 'clients' => $clients];
            }
            $cur = $this->catalog->row((string) $st->tier_code) ?? $this->catalog->lowest();
            DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update($base);

            if ((int) $target->rank > (int) $cur->rank) {
                $this->setTier($subjectId, $m, $cur, $target, 'PROMOTE', $clients, '有效推广组织 '.$clients.' 家，达到「'.$target->name.'」门槛');
                $this->notify($m, 'tier.promoted', $target, $clients, 'promote:'.$subjectId.':'.$target->code.':'.$now->format('Ymd'));

                return ['result' => 'promoted', 'from' => (string) $cur->code, 'to' => (string) $target->code, 'clients' => $clients];
            }
            if ((int) $target->rank === (int) $cur->rank) {
                if ($st->pending_tier_code !== null) {
                    $this->clearPending($subjectId);
                    $this->history($subjectId, 'DOWNGRADE_CANCEL', (string) $cur->code, null, false, $clients, '有效推广组织回到门槛，取消降级');
                    $this->notify($m, 'tier.downgrade_cancelled', $cur, $clients, 'dgc:'.$subjectId.':'.$now->format('Ymd'));

                    return ['result' => 'downgrade_cancelled', 'to' => (string) $cur->code, 'clients' => $clients];
                }
                // 自动等级与当前相同也要对齐套餐（例如平台在通用套餐页改过身份的档）
                $this->syncPlan($m, $cur, 'TIER_SYNC');

                return ['result' => 'unchanged', 'to' => (string) $cur->code, 'clients' => $clients];
            }

            // 目标更低：降级流程
            if ($st->pending_tier_code !== null) {
                if ($st->pending_effective_at !== null && CarbonImmutable::parse((string) $st->pending_effective_at, Clock::TZ)->lessThanOrEqualTo($now)) {
                    $this->clearPending($subjectId);
                    $this->setTier($subjectId, $m, $cur, $target, 'DOWNGRADE', $clients, '降级宽限期满，有效推广组织 '.$clients.' 家');
                    $this->notify($m, 'tier.downgraded', $target, $clients, 'dg:'.$subjectId.':'.$now->format('Ymd'));

                    return ['result' => 'downgraded', 'from' => (string) $cur->code, 'to' => (string) $target->code, 'clients' => $clients];
                }
                if ($st->pending_tier_code !== $target->code) {
                    DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update(['pending_tier_code' => $target->code, 'updated_at' => now()]);
                }

                return ['result' => 'pending', 'from' => (string) $cur->code, 'to' => (string) $target->code, 'clients' => $clients];
            }
            if (! $monthly) {
                return ['result' => 'below_waiting_review', 'from' => (string) $cur->code, 'to' => (string) $target->code, 'clients' => $clients];
            }
            $this->scheduleDowngrade($subjectId, $m, $cur, $target, $clients, '月度复核：过去 '.$this->windowMonths().' 个月有效推广组织 '.$clients.' 家，低于「'.$cur->name.'」门槛 '.$cur->min_effective_clients.' 家');

            return ['result' => 'downgrade_notified', 'from' => (string) $cur->code, 'to' => (string) $target->code, 'clients' => $clients];
        });
    }

    /**
     * 批量：daily = 晋级 + 到期的降级；monthly = 全量复核（含发起降级通知）。$subjectId 只跑一个。
     *
     * @return array<string, int>
     */
    public function run(string $mode = 'daily', ?int $subjectId = null): array
    {
        $monthly = $mode === 'monthly';
        $ids = $subjectId !== null ? collect([$subjectId]) : DB::table('pt_memberships')->where('role_type_code', TierCatalog::ROLE)->whereIn('status', Rules::ENTITLED)
            ->distinct()->orderBy('subject_id')->pluck('subject_id')
            ->merge(DB::table('pt_partner_tiers')->pluck('subject_id'))->unique()->values();
        $stats = ['checked' => 0, 'skipped' => 0, 'errors' => 0];
        foreach ($ids as $sid) {
            try {
                $r = $this->partnerMembership((int) $sid) === null ? ['result' => 'gone'] : $this->evaluate((int) $sid, $monthly);
                if ($r['result'] === 'gone') {
                    $this->onExited((int) $sid);
                }
                $stats[$r['result']] = ($stats[$r['result']] ?? 0) + 1;
                $stats['checked']++;
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error('partner.tier_evaluate_failed', ['subject_id' => $sid, 'error' => $e->getMessage()]);
            }
        }

        return $stats;
    }

    // ================================================================ 手工指定（DualReview 执行器调）

    /**
     * 平台指定等级：$tierCode = 某个等级（立即生效并作为保底）或 AUTO（取消保底，回到按计数；需要降级时照常先通知宽限）。
     *
     * @return array<string, mixed>
     */
    public function assign(int $subjectId, string $tierCode, string $reason, int $requestedBy, int $reviewedBy, ?int $requestId = null): array
    {
        $m = $this->partnerMembership($subjectId);
        if ($m === null) {
            throw PartnerException::stateConflict('NOT_PARTNER', ['ACTIVE', 'GRACE'], '这个主体没有生效中的合作伙伴身份，不能指定等级');
        }
        $this->evaluate($subjectId, false); // 先确保有状态行、自动等级是新的
        $clients = $this->countClients($subjectId);
        $auto = $this->catalog->forClients($clients);

        return DB::transaction(function () use ($subjectId, $m, $tierCode, $reason, $requestedBy, $reviewedBy, $requestId, $clients, $auto) {
            $st = DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->lockForUpdate()->first();
            $cur = $this->catalog->row((string) $st->tier_code) ?? $this->catalog->lowest();
            $meta = ['requested_by' => $requestedBy, 'reviewed_by' => $reviewedBy, 'admin_request_id' => $requestId];
            if (strtoupper($tierCode) === 'AUTO') {
                DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update(['floor_tier_code' => null, 'updated_at' => now()]);
                $this->history($subjectId, 'MANUAL_CLEAR', (string) $cur->code, null, false, $clients, $reason, $meta);
                if ((int) $auto->rank > (int) $cur->rank) {
                    $this->setTier($subjectId, $m, $cur, $auto, 'PROMOTE', $clients, '取消保底后按有效推广组织数晋级');
                } elseif ((int) $auto->rank < (int) $cur->rank && $st->pending_tier_code === null) {
                    $this->scheduleDowngrade($subjectId, $m, $cur, $auto, $clients, '平台取消保底等级，有效推广组织 '.$clients.' 家低于当前等级门槛');
                }

                return ['subject_id' => $subjectId, 'floor_tier_code' => null, 'tier_code' => (string) DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->value('tier_code')];
            }
            $to = $this->catalog->require(strtoupper($tierCode));
            $effective = (int) $auto->rank > (int) $to->rank ? $auto : $to;
            DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update(['floor_tier_code' => $to->code, 'updated_at' => now()]);
            $this->clearPending($subjectId);
            if ($effective->code !== $cur->code) {
                $this->setTier($subjectId, $m, $cur, $effective, 'MANUAL_SET', $clients, $reason, $meta + ['floor' => $to->code]);
            } else {
                $this->history($subjectId, 'MANUAL_SET', (string) $cur->code, (string) $cur->code, false, $clients, $reason, $meta + ['floor' => $to->code]);
            }
            $this->notify($m, 'tier.assigned', $effective, $clients, 'assign:'.$subjectId.':'.($requestId ?? 0), ['reason' => $reason]);

            return ['subject_id' => $subjectId, 'floor_tier_code' => (string) $to->code, 'tier_code' => (string) $effective->code];
        });
    }

    // ================================================================ 内部

    private function scheduleDowngrade(int $subjectId, object $m, object $cur, object $target, int $clients, string $reason): void
    {
        $now = Clock::now();
        $due = $now->addDays($this->graceDays());
        DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update(['pending_tier_code' => $target->code, 'pending_notified_at' => $now, 'pending_effective_at' => $due, 'updated_at' => now()]);
        $this->history($subjectId, 'DOWNGRADE_NOTICE', (string) $cur->code, (string) $target->code, false, $clients, $reason, ['effective_at' => $due->toIso8601String()]);
        $this->notify($m, 'tier.downgrade_notice', $cur, $clients, 'dgn:'.$subjectId.':'.$now->format('Ym'), [
            'to_tier_name' => (string) $target->name, 'threshold' => (int) $cur->min_effective_clients, 'effective_date' => $due->format('Y-m-d'),
        ]);
    }

    private function clearPending(int $subjectId): void
    {
        DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update(['pending_tier_code' => null, 'pending_notified_at' => null, 'pending_effective_at' => null, 'updated_at' => now()]);
    }

    private function setTier(int $subjectId, object $m, object $from, object $to, string $action, int $clients, string $reason, array $meta = []): void
    {
        DB::table('pt_partner_tiers')->where('subject_id', $subjectId)->update(['tier_code' => $to->code, 'pending_tier_code' => null, 'pending_notified_at' => null, 'pending_effective_at' => null, 'updated_at' => now()]);
        $this->history($subjectId, $action, (string) $from->code, (string) $to->code, true, $clients, $reason, $meta);
        $this->syncPlan($m, $to, 'TIER_'.$action);
        PartnerEvents::emit('partner.tier.changed', [
            'event_name' => 'partner.tier.changed', 'partner_id' => $subjectId, 'subject_id' => $subjectId, 'membership_id' => (int) $m->id,
            'company_id' => $m->company_id !== null ? (int) $m->company_id : null, 'from_code' => (string) $from->code, 'to_code' => (string) $to->code,
            'action' => $action, 'effective_clients' => $clients, 'occurred_at' => now()->toIso8601String(),
        ], 'partner.tier.changed:'.$subjectId.':'.$to->code.':'.Clock::now()->format('YmdHisu'));
    }

    /** 身份的权益套餐对齐到等级（Core 的 switchPlan：换权益、推加成、发 membership.plan_changed，名录等模块据此刷新） */
    private function syncPlan(object $m, object $tier, string $action): void
    {
        if ((string) $m->plan_code === (string) $tier->plan_code) {
            return;
        }
        $plan = $this->catalog->plan($tier);
        if ($plan === null) {
            Log::warning('partner.tier_plan_missing', ['tier' => $tier->code, 'plan_code' => $tier->plan_code]);

            return;
        }
        $fresh = DB::table('pt_memberships')->where('id', $m->id)->first();
        app(PartnerLifecycle::class)->switchPlan($fresh, $plan, $action);
    }

    private function history(int $subjectId, string $action, ?string $from, ?string $to, bool $changes, int $clients, ?string $reason, array $meta = []): void
    {
        DB::table('pt_tier_history')->insert([
            'subject_id' => $subjectId, 'action' => $action, 'from_code' => $from, 'to_code' => $to, 'changes_tier' => $changes,
            'effective_at' => Clock::now(), 'effective_clients' => $clients, 'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'requested_by' => $meta['requested_by'] ?? null, 'reviewed_by' => $meta['reviewed_by'] ?? null, 'admin_request_id' => $meta['admin_request_id'] ?? null,
            'payload' => ($p = array_diff_key($meta, array_flip(['requested_by', 'reviewed_by', 'admin_request_id']))) !== [] ? json_encode($p, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => now(),
        ]);
    }

    private function notify(object $m, string $event, object $tier, int $clients, string $ref, array $extra = []): void
    {
        $lc = app(PartnerLifecycle::class);
        $channels = in_array($event, ['tier.promoted', 'tier.downgrade_notice', 'tier.downgraded'], true) ? ['inbox', 'sms'] : ['inbox'];
        $this->notifier->notify($event, $lc->to($m, ['SUPER_ADMIN', 'PARTNER_ADMIN']), [
            'tier_name' => (string) $tier->name, 'tier_code' => (string) $tier->code, 'clients' => $clients, 'window' => $this->windowMonths(),
            'link' => 'partner-center_overview', 'ref' => $ref,
        ] + $extra, $channels);
    }
}
