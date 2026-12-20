<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\S;
use Illuminate\Support\Facades\DB;

/**
 * 对外查询（契约：D、B 按此签名调用）。
 *   scoreOf(subjectId) → {total, tier, tags[], stars, review_count, in_protection}；主体没有在世身份 → null。
 *   多身份时取总分最高的身份（名录按「当前浏览角色」的需要另用 scoreOfMembership）。
 *   tags 是公开标签编码（按优先级）；stars 是贝叶斯星级（评价 < 3 条时调用方自己隐藏，Z13）。
 */
class ScoreQuery
{
    public function __construct(
        private readonly ScoreEngine $engine,
        private readonly Settings $settings,
        private readonly Tags $tags,
        private readonly Relations $relations,
    ) {}

    /** @return array{total:float, tier:string, tags:list<string>, stars:?float, review_count:int, in_protection:bool}|null */
    public function scoreOf(int $subjectId): ?array
    {
        $ms = DB::table('pt_memberships')->where('subject_id', $subjectId)->whereIn('status', ScoreEngine::LIVE)->whereNotNull('activated_at')->get();
        if ($ms->isEmpty()) {
            return null;
        }
        $best = null;
        foreach ($ms as $m) {
            $c = $this->current($m);
            if ($best === null || $c['total'] > $best['total']) {
                $best = $c;
            }
        }
        $rev = $this->reviewStats($subjectId);

        return [
            'total' => $best['total'], 'tier' => $best['band'],
            'tags' => array_map(fn ($t) => $t['code'], $this->tags->of($subjectId, 'PUBLIC')),
            'stars' => $rev['stars'], 'review_count' => $rev['review_count'], 'in_protection' => $best['protected'],
            // 以下为附加字段（签名之外，可不用）
            'membership_id' => $best['membership_id'], 'tag_names' => array_map(fn ($t) => $t['name'], $this->tags->of($subjectId, 'PUBLIC')),
        ];
    }

    // ───────── 门槛指标（B 包 Flow\Ports\ScoreAdapter 按方法名调用；Y 演练发现之前缺失，金牌门槛的评分 / 服务企业数一直「暂未就绪」） ─────────

    /** 伙伴评分：指定角色取该角色身份的当前分，否则取各身份最高分；还不是伙伴记 0 */
    public function score(int $subjectId, ?string $roleTypeCode = null): float
    {
        $ms = DB::table('pt_memberships')->where('subject_id', $subjectId)->whereIn('status', ScoreEngine::LIVE)->whereNotNull('activated_at')
            ->when($roleTypeCode !== null && $roleTypeCode !== '', fn ($q) => $q->where('role_type_code', $roleTypeCode))->get();
        $best = null;
        foreach ($ms as $m) {
            $t = $this->current($m)['total'];
            $best = $best === null ? $t : max($best, $t);
        }

        return (float) ($best ?? 0);
    }

    /** 当前有效标签 code（含内部标签：门槛可按内部标签配置） @return list<string> */
    public function tags(int $subjectId): array
    {
        return array_values(array_unique(array_map(fn ($t) => (string) $t['code'], $this->tags->of($subjectId, 'INTERNAL'))));
    }

    /** 近 N 天终局的处罚单数 + 不挂处罚单的已执行违约账单数（撤销的不算） */
    public function violationCount(int $subjectId, int $days): int
    {
        $since = now()->subDays(max(1, $days));
        $pen = DB::table('ps_penalties')->where('subject_id', $subjectId)->where('status', 'FINAL')->where('updated_at', '>=', $since)->count();
        $bills = DB::table('ps_penalty_bills')->where('subject_id', $subjectId)->where('status', 'EXECUTED')->where('executed_at', '>=', $since)
            ->whereNotExists(fn ($q) => $q->from('ps_penalties')->whereColumn('ps_penalties.bill_no', 'ps_penalty_bills.bill_no'))->count();

        return $pen + $bills;
    }

    /** 近 N 天裁定成立（含部分成立）的投诉数；处罚被申诉撤销的不算 */
    public function upheldComplaintCount(int $subjectId, int $days): int
    {
        return DB::table('ps_complaints')->where('subject_id', $subjectId)->whereIn('ruling', ['UPHELD', 'PARTIAL'])
            ->where('ruled_at', '>=', now()->subDays(max(1, $days)))
            ->whereNotExists(fn ($q) => $q->from('ps_penalties')->whereColumn('ps_penalties.source_ref', 'ps_complaints.complaint_no')->where('ps_penalties.status', 'REVOKED'))
            ->count();
    }

    /** 服务过的企业数（合作 / 委托，去重）；给了窗口就只算窗口内仍在服务或结束的 */
    public function servedCompanies(int $subjectId, ?int $days = null): int
    {
        return (int) DB::table('ps_service_links')->where('subject_id', $subjectId)
            ->when($days !== null && $days > 0, fn ($q) => $q->where(fn ($q2) => $q2->whereNull('ended_at')->orWhere('ended_at', '>=', now()->subDays($days))))
            ->distinct()->count('client_company_id');
    }

    /** 委托交付完成数（delegation.completed 每单记一条 DELEG_ONTIME 事实） */
    public function deliveredProjects(int $subjectId, ?int $days = null): int
    {
        return DB::table('ps_facts')->where('subject_id', $subjectId)->where('fact_type', 'DELEG_ONTIME')
            ->when($days !== null && $days > 0, fn ($q) => $q->where('occurred_at', '>=', now()->subDays($days)))->count();
    }

    /** 一个身份的当前分（没有就按新入驻初始化） */
    public function current(object $m): array
    {
        $c = DB::table('ps_score_current')->where('membership_id', $m->id)->first();
        if ($c === null) {
            $this->engine->init($m);
            $c = DB::table('ps_score_current')->where('membership_id', $m->id)->first();
        }
        $protected = (bool) $c->protected && (! $c->protection_until || S::parse($c->protection_until) > S::now());

        return ['membership_id' => (int) $m->id, 'role_code' => (string) $m->role_type_code, 'total' => round((float) $c->total, 2), 'band' => (string) $c->band,
            'protected' => $protected, 'protection_until' => $protected ? S::iso($c->protection_until) : null, 'updated_at' => S::iso($c->updated_at)];
    }

    public function reviewStats(int $sid): array
    {
        $company = DB::table('pt_subjects')->where('id', $sid)->value('company_id');
        $agg = Reviews::aggregate($sid, $company ? $this->relations->relatedWeights((int) $company) : []);

        return ['stars' => $agg['shares'] > 0 ? $agg['bayes'] : null, 'review_count' => $agg['shares']];
    }

    /** 内部 GET /internal/partner/scores：批量 */
    public function batch(array $subjectIds): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', $subjectIds)) as $sid) {
            if ($sid > 0) {
                $out[(string) $sid] = $this->scoreOf($sid);
            }
        }

        return $out;
    }

    /**
     * 内部 POST /internal/partner/eligibility/check：{subject_id, membership_id?, action}
     *   DIRECTORY        进名录：≥ 60 或保护期内（Z13）
     *   ENTERPRISE_SEARCH 主动搜索企业：≥ 70（保护期按 70）且无 OUTREACH_BLOCKED
     *   POOL_CLAIM       公海 / 新客线索：评分档月上限（实际 = min(套餐权益, 本值)，Z12），D 档 0
     *   RECEIVE_COOP     接新合作：没有 PLATFORM_FROZEN / ARREARS
     * 对应用途开关关闭（D8）时不看分数，只看标记。
     */
    public function eligibility(int $sid, ?int $mid, string $action): array
    {
        $q = DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', ScoreEngine::LIVE)->whereNotNull('activated_at');
        $ms = $mid ? $q->where('id', $mid)->get() : $q->get();
        if ($ms->isEmpty()) {
            return ['allowed' => false, 'reason' => 'NOT_PARTNER', 'total' => null, 'band' => null, 'in_protection' => false];
        }
        $best = null;
        $flags = [];
        foreach ($ms as $m) {
            $c = $this->current($m);
            if ($best === null || $c['total'] > $best['total']) {
                $best = $c;
                $flags = S::arr($m->hold_flags);
            }
        }
        $base = ['total' => $best['total'], 'band' => $best['band'], 'in_protection' => $best['protected'], 'membership_id' => $best['membership_id']];
        $effective = $best['protected'] ? max($best['total'], 70.0) : $best['total'];
        switch (strtoupper($action)) {
            case 'DIRECTORY':
                $min = (float) $this->settings->get('directory_min_score', 60);
                $ok = ! $this->settings->use('directory') || $best['protected'] || $best['total'] >= $min;

                return $base + ['allowed' => $ok, 'reason' => $ok ? null : 'SCORE_TOO_LOW', 'required' => $min];
            case 'ENTERPRISE_SEARCH':
                $min = (float) $this->settings->get('search_min_score', 70);
                if (in_array('OUTREACH_BLOCKED', $flags, true)) {
                    return $base + ['allowed' => false, 'reason' => 'OUTREACH_BLOCKED', 'required' => $min];
                }
                $ok = ! $this->settings->use('search') || $effective >= $min;

                return $base + ['allowed' => $ok, 'reason' => $ok ? null : 'SCORE_TOO_LOW', 'required' => $min];
            case 'POOL_CLAIM':
                if (in_array('OUTREACH_BLOCKED', $flags, true)) {
                    return $base + ['allowed' => false, 'reason' => 'OUTREACH_BLOCKED', 'band_limit' => 0];
                }
                if (! $this->settings->use('pool')) {
                    return $base + ['allowed' => true, 'reason' => null, 'band_limit' => -1];
                }
                $caps = (array) $this->settings->get('pool_band_caps');
                $band = $best['protected'] && in_array($best['band'], ['C', 'D'], true) ? 'B' : $best['band'];
                $limit = (int) ($caps[$band] ?? 0);

                return $base + ['allowed' => $limit !== 0, 'reason' => $limit !== 0 ? null : 'BAND_LIMIT_ZERO', 'band_limit' => $limit];
            case 'RECEIVE_COOP':
                $blocked = array_values(array_intersect($flags, ['PLATFORM_FROZEN', 'ARREARS', 'EXPELLED']));

                return $base + ['allowed' => $blocked === [], 'reason' => $blocked === [] ? null : 'FLAGGED', 'flags' => $blocked];
        }

        return $base + ['allowed' => false, 'reason' => 'UNKNOWN_ACTION'];
    }

    /** 续费折扣（P4 §4：S 9 折、A 95 折；用途开关关闭 = 100） */
    public function renewalDiscount(int $mid): array
    {
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        if ($m === null) {
            return ['rate' => 100, 'band' => null];
        }
        $c = $this->current($m);
        $rates = (array) $this->settings->get('renewal_discount');
        $rate = $this->settings->use('renewal_discount') ? (int) ($rates[$c['band']] ?? 100) : 100;

        return ['rate' => $rate, 'band' => $c['band'], 'total' => $c['total']];
    }

    /** 企业端「信誉」：不含数字分（Z13） */
    public function reputation(int $sid): array
    {
        $rev = $this->reviewStats($sid);
        $agg = DB::table('ps_reviews')->where('subject_id', $sid)->where('status', 'PUBLISHED')->pluck('tags');
        $cloud = [];
        foreach ($agg as $t) {
            foreach (S::arr($t) as $tag) {
                $cloud[$tag] = ($cloud[$tag] ?? 0) + 1;
            }
        }
        arsort($cloud);
        // 客观指标区间：取最近一次快照
        $m = DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', ScoreEngine::LIVE)->orderBy('activated_at')->first();
        $snap = $m ? DB::table('ps_score_snapshots')->where('subject_id', $sid)->orderByDesc('stat_date')->first() : null;
        $counts = $snap ? S::arr($snap->counts) : [];
        $r2 = $counts['ind_raw']['r2'] ?? null;
        $r2n = (int) ($counts['ind_n']['r2'] ?? 0);
        $s1 = $counts['ind_raw']['s1'] ?? null;
        $s1n = (int) ($counts['ind_n']['s1'] ?? 0);
        $clients = (int) ($counts['effective_clients'] ?? 0);

        return [
            'subject_id' => $sid, 'partner_name' => S::subjectName($sid), 'tags' => $this->tags->of($sid, 'PUBLIC'),
            'stars' => $rev['review_count'] >= 3 ? $rev['stars'] : null, 'review_count' => $rev['review_count'],
            'tag_cloud' => array_map(fn ($k, $v) => ['tag' => $k, 'count' => $v], array_keys($cloud), array_values($cloud)),
            'indicators' => [
                'response_bucket' => $r2 === null || $r2n < 3 ? null : ($r2 <= 30 ? '30m' : ($r2 <= 120 ? '2h' : ($r2 <= 1440 ? '1d' : 'gt1d'))),
                'clients_bucket' => $clients === 0 ? null : ($clients <= 5 ? '1-5' : ($clients <= 20 ? '6-20' : '20+')),
                'joined_days' => $m && $m->activated_at ? (int) S::parse($m->activated_at)->diffInDays(S::now()) : null,
                'on_time_rate' => $s1 !== null && $s1n >= 5 ? round((float) $s1, 1) : null,
            ],
        ];
    }

    /** 伙伴端 / 平台端完整拆解 */
    public function view(object $m): array
    {
        $r = $this->engine->compute($m);
        $cur = $this->current($m);
        $snap7 = DB::table('ps_score_snapshots')->where('membership_id', $m->id)->where('stat_date', '<=', S::now()->subDays(7)->toDateString())->orderByDesc('stat_date')->first();
        $last = DB::table('ps_score_snapshots')->where('membership_id', $m->id)->orderByDesc('stat_date')->first();
        // 改进建议（规则生成）：把指标提升到满分能多拿几分，取前 3
        $advice = [];
        $sumW = array_sum(array_map(fn ($d) => $d['applicable'] ? $d['weight'] : 0, $r['dims'])) ?: 1;
        foreach ($r['dims'] as $d) {
            if (! $d['applicable']) {
                continue;
            }
            $sv = array_sum(array_column($d['indicators'], 'weight')) ?: 1;
            foreach ($d['indicators'] as $i) {
                $gain = $d['weight'] / $sumW * $i['weight'] / $sv * (100 - $i['norm']);
                if ($gain >= 0.5) {
                    $target = $i['good'] ?? $i['x_good'];
                    $advice[] = ['text' => '把「'.$i['name'].'」提升到 '.($target !== null ? $target.($i['unit'] ?? '') : '满分').'，预计 +'.round($gain, 1).' 分', 'gain' => round($gain, 1)];
                }
            }
        }
        usort($advice, fn ($a, $b) => $b['gain'] <=> $a['gain']);

        return [
            'membership_id' => (int) $m->id, 'subject_id' => (int) $m->subject_id, 'partner_name' => S::subjectName((int) $m->subject_id), 'role_code' => (string) $m->role_type_code,
            'total' => $cur['total'], 'band' => $cur['band'], 'base' => $r['base'], 'bonus' => $r['bonus'], 'penalty' => $r['penalty'],
            'in_protection' => $cur['protected'], 'protection_until' => $cur['protection_until'],
            'shadow' => ['active' => $this->settings->inShadow(), 'until' => $this->settings->shadowUntil()?->toIso8601String()],
            'model_version' => $r['model_version'], 'stat_date' => $last->stat_date ?? null,
            'change_7d' => $snap7 ? round($cur['total'] - (float) $snap7->total, 2) : null, 'percentile' => $last && $last->percentile !== null ? (float) $last->percentile : null,
            'dims' => array_map(fn ($d) => array_merge($d, ['indicators' => array_map(fn ($i) => array_diff_key($i, ['u_raw' => 1]), $d['indicators'])]), $r['dims']),
            'advice' => array_slice($advice, 0, 3), 'tags' => $this->tags->of((int) $m->subject_id, 'PARTNER', (int) $m->id), 'next_tags' => $this->tags->gaps($m),
        ];
    }
}
