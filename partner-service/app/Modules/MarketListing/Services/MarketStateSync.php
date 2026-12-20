<?php

namespace App\Modules\MarketListing\Services;

use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Core\Services\Rules;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 伙伴状态联动（契约 §5.1 P5）。
 *
 * 1) 身份变化 → 告诉 market（商品 LOCKED、K7 转副本排期）。market 的商品挂在「主体」上，所以按主体汇总成一个市场状态：
 *      active   有 ACTIVE / GRACE 的身份，且没被平台冻结 / 清退
 *      paused   还有未终结的身份，但都不能卖（暂停、停用、退出中、被冻结）
 *      exited   身份全部终结且有 EXITED（正常退出）
 *      cleared  同上，但是被清退（EXPELLED 标记或 exit_reason_type = EXPEL*）
 *    与上次发出的状态不同才发（pml_subject_states 记上次的值）；paused / exited / cleared → active 发 restored。
 *    投 market POST /api/v1/internal/market/partner-events {event_uid, type: membership.<paused|exited|cleared|restored>, subject_id, ...}，
 *    走 Core 的外发箱（失败退避重试），event_uid 带版本号保证 market 侧幂等。
 *
 * 2) billing.partner_debt.overdue → 该主体全部未终结身份打 ARREARS；billing.partner_debt.cleared → 问 billing 还有没有逾期欠款、
 *    违约账单还有没有待缴，都没有了才撤 ARREARS（ARREARS 和违约账单共用，不能一结清就撤）。
 */
class MarketStateSync
{
    public const OUTBOX_KIND = 'MARKET_PARTNER_EVENT';

    public function __construct(private readonly Outbox $outbox, private readonly SellerContexts $contexts) {}

    public function state(int $subjectId): string
    {
        $ms = DB::table('pt_memberships')->where('subject_id', $subjectId)->get(['status', 'hold_flags', 'exit_reason_type']);
        if ($ms->isEmpty()) {
            return 'none';
        }
        $live = $ms->filter(fn ($m) => ! Rules::isTerminal((string) $m->status));
        foreach ($live as $m) {
            $flags = Clock::decode($m->hold_flags);
            if (in_array($m->status, ['ACTIVE', 'GRACE'], true) && array_intersect($flags, ['PLATFORM_FROZEN', 'EXPELLED']) === []) {
                return 'active';
            }
        }
        // 只在申请 / 入驻流程中（从没开通过）的身份不算「暂停」：没卖过东西，market 不需要知道（否则新申请会被误报 paused → restored）
        if ($live->contains(fn ($m) => ! in_array((string) $m->status, ['APPLYING', 'ONBOARDING'], true))) {
            return 'paused';
        }
        if ($live->isNotEmpty() && $ms->every(fn ($m) => ! in_array((string) $m->status, ['EXITED'], true))) {
            return 'none';
        }
        $exited = $ms->filter(fn ($m) => $m->status === 'EXITED');
        if ($exited->isEmpty()) {
            return 'none'; // 只有被驳回 / 撤回的申请：从来没卖过东西
        }
        foreach ($exited as $m) {
            if (in_array('EXPELLED', Clock::decode($m->hold_flags), true) || str_starts_with(strtoupper((string) $m->exit_reason_type), 'EXPEL')) {
                return 'cleared';
            }
        }

        return 'exited';
    }

    /** 重新计算并在变化时发给 market。返回发出的类型（没变返回 null） */
    public function sync(int $subjectId, string $why = ''): ?string
    {
        $now = $this->state($subjectId);
        $row = DB::table('pml_subject_states')->where('subject_id', $subjectId)->first();
        $prev = $row->state ?? 'active'; // 第一次见到：默认认为原来在正常卖
        if ($now === 'none' || $now === $prev) {
            if ($row === null && $now !== 'none') {
                DB::table('pml_subject_states')->insertOrIgnore(['subject_id' => $subjectId, 'state' => $now, 'version' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }

            return null;
        }
        $type = $now === 'active' ? 'restored' : $now;
        $version = (int) ($row->version ?? 0) + 1;
        if ($row === null) {
            DB::table('pml_subject_states')->insertOrIgnore(['subject_id' => $subjectId, 'state' => $now, 'version' => $version, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            $n = DB::table('pml_subject_states')->where('subject_id', $subjectId)->where('version', $row->version)->update(['state' => $now, 'version' => $version, 'updated_at' => now()]);
            if ($n === 0) {
                return null; // 并发：另一进程已处理
            }
        }
        $payload = ['event_uid' => 'pml:'.$subjectId.':'.$version.':'.$type, 'type' => 'membership.'.$type, 'subject_id' => $subjectId, 'partner_id' => $subjectId,
            'from' => $prev, 'to' => $now, 'reason' => mb_substr($why, 0, 200), 'occurred_at' => now()->toIso8601String()];
        if (in_array($type, ['exited', 'cleared'], true)) {
            $payload['obligation_end_at'] = $this->obligationEnd($subjectId);
        }
        $this->outbox->enqueue(self::OUTBOX_KIND, 'pml:'.$subjectId.':'.$version, $payload, 0);

        return $type;
    }

    /** Outbox 处理器：真正发给 market（口令没配 = 只记日志，不算失败，避免外发箱无限重试） */
    public static function deliver(array $payload): void
    {
        $url = (string) config('market_listing.market.url');
        $token = (string) config('market_listing.market.token');
        if ($token === '') {
            Log::warning('market_listing.market_not_configured', ['event_uid' => $payload['event_uid'] ?? null]);

            return;
        }
        $res = Http::timeout((int) config('market_listing.market.timeout', 5))->acceptJson()->withHeaders([
            'X-Market-Internal-Token' => $token, 'X-Service-Name' => 'partner-service',
        ])->post($url.'/api/v1/internal/market/partner-events', ['events' => [$payload]]);
        if (! $res->successful()) {
            throw new RuntimeException('market partner-events HTTP '.$res->status());
        }
    }

    public function onDebtOverdue(array $p): void
    {
        $sid = (int) ($p['partner_subject_id'] ?? $p['subject_id'] ?? 0);
        foreach ($this->liveMemberships($sid) as $mid) {
            app(PartnerLifecycle::class)->setFlag($mid, 'ARREARS', true, '市场应付平台款逾期（'.($p['debt_no'] ?? '').'）');
        }
    }

    public function onDebtCleared(array $p): void
    {
        $sid = (int) ($p['partner_subject_id'] ?? $p['subject_id'] ?? 0);
        $companyId = (int) DB::table('pt_subjects')->where('id', $sid)->value('company_id');
        if ($sid <= 0) {
            return;
        }
        $r = $this->contexts->receivable($sid, $companyId);
        if ($r === null) {
            throw new RuntimeException('billing 暂时问不到欠款情况，稍后重试'); // 事件标失败，partner:events-retry 重派
        }
        if ($r['has_overdue_debt']) {
            return;
        }
        if (DB::getSchemaBuilder()->hasTable('ps_penalty_bills')
            && DB::table('ps_penalty_bills')->where('subject_id', $sid)->where('status', 'EXECUTED')->where('arrears_cents', '>', 0)->exists()) {
            return; // 违约账单还有待缴：ARREARS 留给违约账单模块撤
        }
        foreach ($this->liveMemberships($sid) as $mid) {
            app(PartnerLifecycle::class)->setFlag($mid, 'ARREARS', false, '市场应付平台款已结清（'.($p['debt_no'] ?? '').'）');
        }
    }

    /** @return list<int> */
    private function liveMemberships(int $subjectId): array
    {
        return DB::table('pt_memberships')->where('subject_id', $subjectId)->whereNotIn('status', Rules::TERMINAL)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    private function obligationEnd(int $subjectId): ?string
    {
        $v = DB::table('pt_exit_obligations as o')->join('pt_memberships as m', 'm.id', '=', 'o.membership_id')->where('m.subject_id', $subjectId)
            ->where('o.kind', 'MARKET')->where('o.status', 'OPEN')->max('o.deadline_at');

        return $v ? \Carbon\CarbonImmutable::parse((string) $v, Clock::TZ)->toIso8601String() : null;
    }
}
