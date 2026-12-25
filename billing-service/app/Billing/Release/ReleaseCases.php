<?php

namespace App\Billing\Release;

use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use App\Billing\EntitlementService;
use App\Billing\LiveUsage;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;

/** 到期记录：什么时候开、怎么走、怎么恢复（契约 67 §1～§3）。这里没有任何删数据的代码。 */
class ReleaseCases
{
    /** 只管这些来源的付费订阅；试用、赠送、券、迁移来的都不管 */
    private const SOURCES = ['ORDER', 'DOWNGRADE', 'ADMIN_ASSIGN'];

    private const SOURCE_ACTIONS = ['ORDER_NEW', 'ORDER_RENEW', 'ORDER_UPGRADE', 'DOWNGRADE_APPLIED', 'ADMIN_ASSIGN'];

    private const NOT_PAID = ['FREE', 'INTERNAL', 'SANDBOX'];

    /** 发现得晚了这么多天以上，缓冲从发现那天重新算（客户之前没被提醒过） */
    private const LATE_DAYS = 3;

    public const ACTIVE = ['BUFFER', 'KEPT'];

    public function __construct(
        private readonly ReleaseRules $rules,
        private readonly ReleaseHolds $holds,
        private readonly CompanyRegistry $companies,
        private readonly Catalog $catalog,
    ) {}

    /** 这条有到期日的订阅归不归规则管（到期前、到期后都用它判断） */
    public function inScope(object $sub): bool
    {
        if ($sub->expires_at === null || $sub->is_trial || $sub->pending_edition_code
            || in_array($sub->edition_code, self::NOT_PAID, true) || ! in_array($sub->source, self::SOURCES, true)) {
            return false;
        }
        $start = $this->rules->start();

        return $start !== null && Day::at($sub->expires_at)->gte(Day::at($start)) && $this->holds->refusal((int) $sub->company_id) === null;
    }

    /** 开新记录。重复跑无害（唯一键）。@return array{opened: int, skipped: list<array{company_id: int, reason: string}>} */
    public function open(?int $only = null): array
    {
        $start = $this->rules->start();
        $out = ['opened' => 0, 'skipped' => []];
        if ($start === null) {
            return $out;
        }
        $found = [];
        $subs = DB::table('subscriptions')->whereNotNull('expires_at')->where('expires_at', '<=', now())->where('expires_at', '>=', $start)
            ->when($only, static fn ($q) => $q->where('company_id', $only))->get();
        foreach ($subs as $s) {
            if ($this->inScope($s)) {
                $found[(int) $s->company_id] = [(string) $s->edition_code, (string) $s->expires_at];
            }
        }
        // 巡检停过、已经回落免费版的：从订阅日志补
        $logs = DB::table('subscription_logs')->where('action', 'FALLBACK_FREE')->where('from_expires_at', '>=', $start)
            ->when($only, static fn ($q) => $q->where('company_id', $only))->orderBy('id')->get();
        foreach ($logs as $l) {
            if ($this->fallbackInScope($l)) {
                $found[(int) $l->company_id] = [(string) $l->from_edition, (string) $l->from_expires_at];
            }
        }
        foreach ($found as $cid => [$edition, $expiredAt]) {
            if (DB::table('rel_cases')->where(['scope' => 'COMPANY', 'company_id' => $cid, 'license_id' => 0, 'expired_at' => $expiredAt])->exists()) {
                continue;
            }
            // 企业已经没了：不开；现在问不到：下次再说
            $exists = $this->companies->existsUpstream($cid);
            if ($exists !== true) {
                $out['skipped'][] = ['company_id' => $cid, 'reason' => $exists === false ? '企业不存在' : '企业服务没有回答，下次再查'];

                continue;
            }
            $out['opened'] += $this->insert($cid, $edition, $expiredAt) ? 1 : 0;
        }

        return $out;
    }

    private function fallbackInScope(object $l): bool
    {
        $cid = (int) $l->company_id;
        // 「试用到期」也是这个动作，靠说明文字分；认不出的不管
        if ($l->remark !== '宽限期满，回落免费版' || in_array($l->from_edition, self::NOT_PAID, true) || $this->holds->refusal($cid) !== null) {
            return false;
        }
        // 之后又有别的变化（续费、指派、改免费）就不是这次的事了
        if (DB::table('subscription_logs')->where('company_id', $cid)->where('id', '>', $l->id)->exists()) {
            return false;
        }
        $from = DB::table('subscription_logs')->where('company_id', $cid)->where('id', '<', $l->id)
            ->where('action', '!=', 'GRACE')->where('action', 'not like', 'OPS_%')->orderByDesc('id')->value('action');

        return in_array($from, self::SOURCE_ACTIONS, true);
    }

    private function insert(int $cid, string $edition, string $expiredAt): bool
    {
        $days = $this->rules->daysFor($expiredAt);
        if ($days === null) {
            return false;
        }
        $expiredOn = Day::of($expiredAt);
        $late = -Day::until($expiredOn) > self::LATE_DAYS;
        $due = Day::add($late ? Day::today() : $expiredOn, $days['buffer_days']);

        return DB::transaction(function () use ($cid, $edition, $expiredAt, $expiredOn, $days, $due, $late): bool {
            $n = DB::table('rel_cases')->insertOrIgnore([
                'scope' => 'COMPANY', 'company_id' => $cid, 'license_id' => 0, 'edition_from' => $edition,
                'expired_at' => $expiredAt, 'expired_on' => $expiredOn, 'rule_version' => $days['version'], 'due_on' => $due,
                'status' => 'BUFFER', 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($n !== 1) {
                return false;
            }
            $id = (int) DB::table('rel_cases')->where(['scope' => 'COMPANY', 'company_id' => $cid, 'license_id' => 0, 'expired_at' => $expiredAt])->value('id');
            Events::add($id, 'OPENED', null, 'BUFFER', ['due_on' => $due, 'late' => $late, 'rule_version' => $days['version']]);

            return true;
        });
    }

    /** 已经续费的转「已恢复」。@return int 恢复了几家 */
    public function recoverPaid(?int $only = null): int
    {
        $n = 0;
        foreach (DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', self::ACTIVE)->when($only, static fn ($q) => $q->where('company_id', $only))->get() as $c) {
            if ($this->holds->paidNow((int) $c->company_id) === true) {
                $n += (int) $this->recover((int) $c->id, 'PAID', 0);
            }
        }

        return $n;
    }

    /** BUFFER / KEPT → RECOVERED。清除开始后不能恢复 */
    public function recover(int $caseId, string $kind, int $by): bool
    {
        return DB::transaction(static function () use ($caseId, $kind, $by): bool {
            $c = DB::table('rel_cases')->where('id', $caseId)->lockForUpdate()->first();
            if ($c === null || ! in_array($c->status, self::ACTIVE, true)) {
                return false;
            }
            DB::table('rel_cases')->where('id', $caseId)->update([
                'status' => 'RECOVERED', 'recovered_at' => now(), 'recovered_by' => $by ?: null, 'recovered_kind' => $kind,
                'holds' => null, 'hold_since' => null, 'manual_required' => false, 'version' => $c->version + 1, 'updated_at' => now(),
            ]);
            Events::add($caseId, 'RECOVERED', $c->status, 'RECOVERED', ['kind' => $kind], $by > 0 ? 'user:'.$by : 'system');

            return true;
        });
    }

    /** 把最新的挡住原因写回记录；被挡满 hold.max_days 的转人工 */
    public function refreshHolds(?int $only = null): void
    {
        $max = (int) ($this->rules->active()?->config['hold.max_days'] ?? ReleaseConfig::DEFAULTS['hold.max_days']);
        foreach (DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', self::ACTIVE)->when($only, static fn ($q) => $q->where('company_id', $only))->get() as $c) {
            [$stage, $day] = self::next($c);
            // 只留挡住「下一步」的：还在缓冲期的，不提清除才要的条件
            $holds = array_values(array_filter($this->holds->check($c, Day::until($day) <= 7), static fn (array $h): bool => ReleaseHolds::blocks([$h], $stage)));
            $stuck = Day::until($day) < 0 && ReleaseHolds::blocks($holds, $stage);
            $since = $stuck ? ($c->hold_since ?? now()) : null;
            $manual = $stuck && ((bool) $c->manual_required || now()->diffInDays($since, true) >= $max);
            DB::table('rel_cases')->where('id', $c->id)->where('status', $c->status)->update([
                'holds' => json_encode($holds, JSON_UNESCAPED_UNICODE), 'hold_since' => $since, 'manual_required' => $manual, 'updated_at' => now(),
            ]);
            if ($manual && ! $c->manual_required) {
                Events::add((int) $c->id, 'MANUAL_REQUIRED', $c->status, $c->status, ['holds' => array_column($holds, 'code')]);
            }
        }
    }

    /** 下一步是什么、哪天是最后一天。@return array{string, string} */
    public static function next(object $c): array
    {
        return $c->status === 'BUFFER' ? ['FREEZE', substr((string) $c->due_on, 0, 10)] : ['PURGE', substr((string) $c->keep_until, 0, 10)];
    }

    /** 到日该冻结的（最后能用的一天已过），早到期的先 @return list<object> */
    public function dueToFreeze(): array
    {
        return DB::table('rel_cases')->where('scope', 'COMPANY')->where('status', 'BUFFER')->whereNull('paused_at')->where('manual_required', false)
            ->whereDate('due_on', '<', Day::today())->orderBy('due_on')->orderBy('id')->get()->all();
    }

    /**
     * 冻结一家。检查过了才冻结，锁内把计费自己的部分再查一遍。
     *
     * @return array{ok: bool, holds: list<array<string, mixed>>}
     */
    public function freeze(int $caseId): array
    {
        $before = DB::table('rel_cases')->where('id', $caseId)->first();
        $holds = $before === null ? [] : $this->holds->check($before);
        if ($before === null || ReleaseHolds::blocks($holds, 'FREEZE')) {
            return ['ok' => false, 'holds' => $holds];
        }

        return DB::transaction(function () use ($before): array {
            // 先锁订阅再锁记录：付款入账也先锁订阅，两边不会各走一半
            DB::table('subscriptions')->where('company_id', $before->company_id)->lockForUpdate()->first();
            $c = DB::table('rel_cases')->where('id', $before->id)->lockForUpdate()->first();
            $holds = $this->holds->local($c);
            if ($c->status !== 'BUFFER' || $c->paused_at !== null || (int) $c->version !== (int) $before->version
                || Day::until((string) $c->due_on) >= 0 || ReleaseHolds::blocks($this->unforced($c, $holds), 'FREEZE')) {
                return ['ok' => false, 'holds' => $holds];
            }
            $keep = Day::add(Day::today(), $this->rules->daysFor((string) $c->expired_at)['keep_days'] ?? ReleaseConfig::LIMITS['plan.keep_days'][1]);
            DB::table('rel_cases')->where('id', $c->id)->update([
                'status' => 'KEPT', 'frozen_at' => now(), 'keep_until' => $keep, 'holds' => null, 'hold_since' => null,
                'version' => $c->version + 1, 'updated_at' => now(),
            ]);
            Events::add((int) $c->id, 'FROZEN', 'BUFFER', 'KEPT', ['keep_until' => $keep]);

            return ['ok' => true, 'holds' => []];
        });
    }

    private function unforced(object $c, array $holds): array
    {
        $forced = (array) (json_decode((string) $c->purge_state, true)['forced'] ?? []);

        return array_filter($holds, static fn (array $h): bool => $h['unknown'] || (string) ($forced[$h['code']] ?? '') < Day::today());
    }

    // ------------------------------------------------------------ 改用免费版

    /** 数据在不在免费版额度内。@return array{ok: bool, reason: ?string, over: list<array<string, mixed>>} */
    public function stayFree(int $cid): array
    {
        if (! ($this->rules->active()?->config['plan.allow_stay_free'] ?? false)) {
            return ['ok' => false, 'reason' => 'STAY_FREE_DISABLED', 'over' => []];
        }
        app(LiveUsage::class)->touch($cid, true);
        $ent = app(EntitlementService::class);
        $ctx = $ent->context($cid);
        $free = $this->catalog->currentQuotas('FREE');
        $over = [];
        $unknown = false;
        foreach ($this->catalog->meters() as $key => $m) {
            if ($m->type !== 'STOCK') {
                continue;
            }
            $limit = (int) ($free[$key] ?? 0);
            if ($limit === -1) {
                continue;
            }
            $used = $ent->meterState($ctx, $m)['used'];
            if ($used === null || (int) $used > $limit) {
                $unknown = $unknown || $used === null;
                $over[] = ['key' => $key, 'label' => (string) $m->name, 'unit' => (string) $m->unit, 'limit' => $limit, 'used' => $used === null ? null : (int) $used];
            }
        }

        return ['ok' => $over === [], 'reason' => $over === [] ? null : ($unknown ? 'STAY_FREE_UNKNOWN' : 'STAY_FREE_OVER_LIMIT'), 'over' => $over];
    }

    public function chooseFree(int $cid, int $userId): void
    {
        $c = $this->current($cid);
        if ($c === null || ! in_array($c->status, self::ACTIVE, true)) {
            throw BillingException::conflict('RELEASE_STATE', '现在不需要这个操作');
        }
        $r = $this->stayFree($cid);
        if (! $r['ok']) {
            throw BillingException::conflict($r['reason'], match ($r['reason']) {
                'STAY_FREE_DISABLED' => '平台现在不开放改用免费版',
                'STAY_FREE_UNKNOWN' => '有几项用量暂时没查到，请稍后再试',
                default => '数据超过了免费版的额度，请先删减，或者续费',
            }, ['over' => $r['over']]);
        }
        if (! $this->recover((int) $c->id, 'STAY_FREE', $userId)) {
            throw BillingException::conflict('RELEASE_STATE', '状态刚刚变了，请刷新后再试');
        }
    }

    /** 这家现在正在走的记录（没有 = null） */
    public function current(int $cid): ?object
    {
        return DB::table('rel_cases')->where('scope', 'COMPANY')->where('company_id', $cid)->whereIn('status', ['BUFFER', 'KEPT', 'PURGING', 'PURGED'])->orderByDesc('id')->first();
    }

    // ------------------------------------------------------------ 平台对单家的动作（custops 复核后调）

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function act(int $cid, string $op, array $in, int $operator, string $reason): array
    {
        return DB::transaction(function () use ($cid, $op, $in, $operator, $reason): array {
            $cur = $this->current($cid);
            $c = $cur === null ? null : DB::table('rel_cases')->where('id', $cur->id)->lockForUpdate()->first();
            if ($c === null || ! in_array($c->status, self::ACTIVE, true)) {
                throw BillingException::conflict('RELEASE_STATE', '这家企业没有正在进行的到期记录');
            }
            [, $day] = self::next($c);
            $field = $c->status === 'BUFFER' ? 'due_on' : 'keep_until';
            $actor = 'user:'.$operator;
            $detail = ['reason' => $reason];
            if ($op === 'restore') {
                $this->recover((int) $c->id, 'PLATFORM', $operator);

                return $this->brief((int) $c->id);
            }
            $set = match ($op) {
                'pause' => $c->paused_at !== null ? throw BillingException::conflict('RELEASE_STATE', '已经暂停了')
                    : ['paused_at' => now(), 'paused_by' => $operator, 'paused_reason' => mb_substr($reason, 0, 500)],
                // 暂停了几天，截止日就往后推几天
                'unpause' => $c->paused_at === null ? throw BillingException::conflict('RELEASE_STATE', '现在没有暂停')
                    : ['paused_at' => null, 'paused_by' => null, 'paused_reason' => null, $field => Day::add($day, max(0, -Day::until(Day::of($c->paused_at))))],
                'extend' => [$field => Day::add(max($day, Day::today()), (int) $in['days']), 'manual_required' => false, 'hold_since' => null],
                'force' => $this->forced($c, (array) $in['codes']),
                default => throw BillingException::notFound('没有这个动作'),
            };
            if (isset($set[$field]) && $set[$field] < $day) {
                throw BillingException::invalid('RELEASE_DATE_EARLIER', '截止日只能往后推');
            }
            DB::table('rel_cases')->where('id', $c->id)->update($set + ['version' => $c->version + 1, 'updated_at' => now()]);
            if (isset($set[$field])) {
                $detail += ['field' => $field, 'before' => $day, 'after' => $set[$field]];
            }
            Events::add((int) $c->id, strtoupper($op), $c->status, $c->status, $detail + array_intersect_key($in, ['days' => 1, 'codes' => 1]), $actor);

            return $this->brief((int) $c->id);
        });
    }

    /** 放行某几种挡住原因，7 天有效 @param list<string> $codes @return array<string, mixed> */
    private function forced(object $c, array $codes): array
    {
        if ($codes === [] || array_diff($codes, ReleaseHolds::FORCEABLE) !== []) {
            throw BillingException::invalid('RELEASE_NOT_FORCEABLE', '只有「在办审批」和「没付完的订单」可以放行，其他要真的办完');
        }
        $state = (array) json_decode((string) $c->purge_state, true);
        foreach ($codes as $k) {
            $state['forced'][$k] = Day::add(Day::today(), 7);
        }

        return ['purge_state' => json_encode($state), 'manual_required' => false, 'hold_since' => null];
    }

    /** @return array<string, mixed> */
    private function brief(int $id): array
    {
        $c = DB::table('rel_cases')->where('id', $id)->first();

        return ['case_id' => $id, 'status' => $c->status, 'due_on' => substr((string) $c->due_on, 0, 10),
            'keep_until' => $c->keep_until === null ? null : substr((string) $c->keep_until, 0, 10), 'paused' => $c->paused_at !== null];
    }
}
