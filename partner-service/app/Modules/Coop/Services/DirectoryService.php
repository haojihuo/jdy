<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Ports\ScorePort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 服务商名录（P3 §1，裁定 12 §3.3/3.14）。
 *
 * 进名录 5 条件同时满足（任一失效即下架，事件触发增量 + 每天 02:00 全量）：
 *   L1 套餐权益 p_directory_listed 且身份有 CAP_DIRECTORY
 *   L2 身份状态正常（A 的 can() 已含状态 + 限制标记）
 *   L3 主页有已通过版本，且含 Logo、简介、≥1 能力标签、营业执照
 *   L4 评分 ≥ 60，或在新入驻保护期（E 的 in_protection）
 *   L5 资质未过期，且没有「下架名录」类处罚（pd_holds DELIST）
 *
 * 排序「综合」= 评分 35% + 匹配 25% + 响应 15% + 活跃 10% + 付费加权（≤15，取 p_directory_pin_weight，硬上限 15）。
 * 匹配度依赖查询条件和看的人，所以存 rank_base（不含匹配），查询时再加。
 */
final class DirectoryService
{
    public function __construct(private PartnerPort $partners, private ScorePort $scores)
    {
    }

    /** 重算一个主体的名录行，返回 {listed, reasons[]} */
    public function recompute(int $subjectId): array
    {
        $subject = $this->partners->subject($subjectId);
        $profile = DB::table('pd_profiles')->where('subject_id', $subjectId)->first();
        $live = $profile && $profile->live_version_id ? DB::table('pd_profile_versions')->find($profile->live_version_id) : null;
        $memberships = $subject ? $this->partners->memberships($subjectId) : [];
        $reasons = [];

        // L1 + L2：至少一个身份既有 CAP_DIRECTORY（含状态与限制标记）又有进名录权益
        $listedEnt = (bool) $this->partners->entitlement($subjectId, 'p_directory_listed');
        $dirMembership = $subject ? $this->partners->pickMembership($subjectId, 'CAP_DIRECTORY') : null;
        $capOk = $dirMembership && $this->partners->can($dirMembership, 'CAP_DIRECTORY');
        if (! $listedEnt) {
            $reasons[] = ['key' => 'L1', 'text' => '当前套餐不含「进入服务商名录」权益'];
        }
        if (! $capOk) {
            $reasons[] = ['key' => 'L2', 'text' => '伙伴身份状态不正常或被限制（冻结、欠费、资质过期等）'];
        }
        // L3
        $tags = $profile ? Bus::arr($profile->tags_json) : [];
        $quals = $live ? Bus::arr($live->quals_json) : [];
        if (! $live) {
            $reasons[] = ['key' => 'L3', 'text' => '主页还没有审核通过的版本'];
        } else {
            $miss = [];
            if (! $live->logo_file_id) {
                $miss[] = 'Logo';
            }
            if (trim(strip_tags((string) $live->intro)) === '') {
                $miss[] = '简介';
            }
            if (! $tags) {
                $miss[] = '服务能力标签';
            }
            if (! collect($quals)->firstWhere('type_code', ProfileService::BUSINESS_LICENSE)) {
                $miss[] = '营业执照';
            }
            if ($miss) {
                $reasons[] = ['key' => 'L3', 'text' => '主页缺少：'.implode('、', $miss)];
            }
        }
        // L4
        $score = $this->scores->scoreOf($subjectId);
        if (! $score['in_protection'] && $score['total'] < (float) Cfg::get('listing_min_score')) {
            $reasons[] = ['key' => 'L4', 'text' => '评分低于 '.Cfg::get('listing_min_score').'，名录暂停展示'];
        }
        // L5
        $today = Clock::now()->toDateString();
        $expired = array_values(array_filter($quals, fn ($q) => ! empty($q['valid_to']) && $q['valid_to'] < $today));
        if ($expired) {
            $reasons[] = ['key' => 'L5', 'text' => '资质已过期：'.implode('、', array_column($expired, 'name'))];
        }
        $hold = DB::table('pd_holds')->where('subject_id', $subjectId)->where('kind', 'DELIST')->where('until', '>', now())->orderByDesc('until')->first();
        if ($hold) {
            $reasons[] = ['key' => 'L5', 'text' => '处罚：名录下架至 '.Clock::fmt(Clock::parse((string) $hold->until)).'（'.$hold->reason.'）'];
        }

        $stats = $this->stats($subjectId, $subject['company_id'] ?? null);
        $pin = (int) ($this->partners->entitlement($subjectId, 'p_directory_pin_weight') ?? 0);
        $paid = (float) max(0, min($pin, (int) Cfg::get('paid_weight_max'), Cfg::PAID_HARD_CAP));
        $w = (array) Cfg::get('weights');
        $scoreVal = $score['in_protection'] && $score['total'] <= 0 ? 70.0 : $score['total'];
        $rankBase = ($w['score'] ?? 35) * $scoreVal / 100 + ($w['response'] ?? 15) * $stats['response_factor'] + ($w['activity'] ?? 10) * $stats['activity_factor'] + $paid;
        $promo = DB::table('pd_promotions')->where('subject_id', $subjectId)->where('starts_at', '<=', now())->where('ends_at', '>', now())->exists()
            || ($paid >= (int) Cfg::get('promo_min_pin_weight') && $paid > 0);

        $old = DB::table('pd_listings')->where('subject_id', $subjectId)->first();
        $listed = ! $reasons;
        $firstActivated = collect($memberships)->pluck('activated_at')->filter()->min();
        $row = [
            'company_id' => $subject['company_id'] ?? null,
            'listed' => $listed,
            'reasons_json' => Bus::json($reasons),
            'name' => ($live && $live->brand_name) ? $live->brand_name : ($subject['name'] ?? ''),
            'role_codes_json' => Bus::json(array_values(array_unique(array_column($memberships, 'role_type_code')))),
            'industries_json' => $profile->industries_json ?? '[]',
            'regions_json' => $profile->regions_json ?? '[]',
            'tags_json' => $profile->tags_json ?? '[]',
            'remote_ok' => (bool) ($profile->remote_ok ?? false),
            'price_band' => $profile->price_band ?? null,
            'score' => round($scoreVal, 2), 'tier' => $score['tier'], 'in_protection' => $score['in_protection'],
            'stars' => $score['stars'], 'review_count' => $score['review_count'], 'score_tags_json' => Bus::json($score['tags']),
            'response_factor' => $stats['response_factor'], 'activity_factor' => $stats['activity_factor'],
            'paid_boost' => $paid, 'promo' => $promo, 'rank_base' => round($rankBase, 4),
            'avg_response_minutes' => $stats['avg_response_minutes'], 'served_count' => $stats['served'], 'active_count' => $stats['active'],
            'case_count' => $live ? count(Bus::arr($live->cases_json)) : 0,
            'listed_at' => $listed ? ($old && $old->listed ? $old->listed_at : now()) : null,
            'first_activated_at' => $firstActivated ?: ($old->first_activated_at ?? null),
            'recomputed_at' => now(), 'updated_at' => now(),
        ];
        if ($old) {
            DB::table('pd_listings')->where('id', $old->id)->update($row);
        } else {
            DB::table('pd_listings')->insert($row + ['subject_id' => $subjectId, 'created_at' => now()]);
        }
        if (($old ? (bool) $old->listed : false) !== $listed) {
            Bus::toPartner($subjectId, $subject['company_id'] ?? null, 'coop.directory_status_changed',
                ['listed' => $listed, 'reasons' => array_column($reasons, 'text')], ['inbox', 'email'], config('coop.links.partner_profile'));
        }

        return ['listed' => $listed, 'reasons' => $reasons];
    }

    public function recomputeAll(): int
    {
        $n = 0;
        foreach ($this->partners->allSubjectIds() as $sid) {
            try {
                $this->recompute((int) $sid);
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /**
     * 每天 02:00：资质到期前 30 天提醒；已过期的发 qualification.expired（E 标签失效）。下架由随后的全量重算完成（L5）。
     */
    public function qualificationSweep(): array
    {
        $today = Clock::now()->toDateString();
        $soon = Clock::now()->addDays(30)->toDateString();
        $n = ['expiring' => 0, 'expired' => 0];
        $rows = DB::table('pd_profiles')->join('pd_profile_versions', 'pd_profile_versions.id', '=', 'pd_profiles.live_version_id')
            ->get(['pd_profiles.subject_id', 'pd_profiles.company_id', 'pd_profile_versions.quals_json']);
        foreach ($rows as $r) {
            foreach (Bus::arr($r->quals_json) as $q) {
                $to = $q['valid_to'] ?? null;
                if (! $to) {
                    continue;
                }
                if ($to < $today) {
                    Bus::emit('qualification.expired', 'qualification.expired:'.$r->subject_id.':'.$q['type_code'].':'.$to, (int) $r->subject_id, null, null, 'qualification', $q['type_code'],
                        ['type_code' => $q['type_code'], 'valid_to' => $to]);
                    $n['expired']++;
                } elseif ($to === $soon) {
                    Bus::toPartner((int) $r->subject_id, $r->company_id ? (int) $r->company_id : null, 'coop.qualification_expiring',
                        ['name' => $q['name'], 'valid_to' => $to], ['inbox', 'email'], config('coop.links.partner_profile'));
                    $n['expiring']++;
                }
            }
        }

        return $n;
    }

    /** 响应（近 90 天企业发起的请求：答复率 × 按时率）、活跃（近 30 天有动作的天数）、服务企业数 */
    private function stats(int $subjectId, ?int $partnerCompanyId): array
    {
        $since90 = Clock::now()->subDays(90);
        $reqs = DB::table('pd_cooperations')->where('subject_id', $subjectId)->where('initiator_side', 'company')
            ->where('sla_started_at', '>=', $since90)->get(['sla_started_at', 'sla_due_at', 'responded_at', 'status']);
        $total = $reqs->count();
        $answered = $reqs->whereNotNull('responded_at');
        $inTime = $answered->filter(fn ($r) => $r->sla_due_at === null || $r->responded_at <= $r->sla_due_at)->count();
        $resp = $total > 0 ? ($answered->count() / $total) * ($answered->count() ? $inTime / $answered->count() : 0) : 0.6; // 没有请求时给中性值
        $skip = (bool) Cfg::get('sla_skip_weekend');
        $mins = $answered->map(fn ($r) => Clock::workSecondsBetween(Clock::parse((string) $r->sla_started_at), Clock::parse((string) $r->responded_at), $skip) / 60)->values();
        $avg = $mins->count() ? (int) round($mins->avg()) : null;

        $since30 = Clock::now()->subDays(30);
        $days = DB::table('pd_coop_events')->join('pd_cooperations', 'pd_cooperations.id', '=', 'pd_coop_events.cooperation_id')
            ->where('pd_cooperations.subject_id', $subjectId)->where('pd_coop_events.actor_side', 'partner')->where('pd_coop_events.created_at', '>=', $since30)
            ->pluck('pd_coop_events.created_at')->map(fn ($t) => substr((string) $t, 0, 10));
        $days = $days->merge(DB::table('pd_messages')->join('pd_conversations', 'pd_conversations.id', '=', 'pd_messages.conversation_id')
            ->where('pd_conversations.subject_id', $subjectId)->where('pd_messages.sender_side', 'partner')->where('pd_messages.created_at', '>=', $since30)
            ->pluck('pd_messages.created_at')->map(fn ($t) => substr((string) $t, 0, 10)))->unique()->count();
        $act = min(1, $days / 10);
        // A 的每日活跃打点（pt_activity_days）有就一起看，登录活跃按 20 天封顶
        if ($partnerCompanyId && Schema::hasTable('pt_activity_days')) {
            try {
                $loginDays = DB::table('pt_activity_days')->where('company_id', $partnerCompanyId)->where('day', '>=', $since30->toDateString())->distinct()->count('day');
                $act = max($act, min(1, $loginDays / 20));
            } catch (\Throwable) {
            }
        }

        return [
            'response_factor' => round($resp, 4), 'activity_factor' => round($act, 4), 'avg_response_minutes' => $avg,
            'served' => DB::table('pd_cooperations')->where('subject_id', $subjectId)->whereNotNull('accepted_at')->distinct()->count('company_id'),
            'active' => DB::table('pd_cooperations')->where('subject_id', $subjectId)->where('status', 'accepted')->count(),
        ];
    }

    /**
     * 名录查询。$viewer = 看名录的企业（取其合作偏好里的行业、地区算匹配度）。
     *
     * @param array<string, mixed> $q
     */
    public function search(array $q, ?int $viewerCompanyId): array
    {
        $rows = DB::table('pd_listings')->where('listed', true)->get();
        $f = fn ($k) => isset($q[$k]) && $q[$k] !== '' && $q[$k] !== null ? $q[$k] : null;
        $list = fn ($v) => $v === null ? [] : (is_array($v) ? array_values(array_filter($v)) : array_values(array_filter(explode(',', (string) $v))));

        $roles = $list($f('role'));
        $industries = $list($f('industry'));
        $region = $f('region');
        $tags = $list($f('tags'));
        $scoreTags = $list($f('score_tags'));
        $price = $f('price');
        $resp = $f('resp') !== null ? (int) $f('resp') : null; // 答复时长上限（小时）
        $kw = $f('keyword') !== null ? mb_strtolower(trim((string) $f('keyword'))) : null;
        $tagNames = $kw ? DB::table('pd_dicts')->where('kind', 'capability_tag')->pluck('name', 'code')->all() : [];

        $rows = $rows->filter(function ($r) use ($roles, $industries, $region, $tags, $scoreTags, $price, $resp, $kw, $tagNames, $q) {
            $rRoles = Bus::arr($r->role_codes_json);
            $rInd = Bus::arr($r->industries_json);
            $rTags = Bus::arr($r->tags_json);
            if ($roles && ! array_intersect($roles, $rRoles)) {
                return false;
            }
            if ($industries && ! array_intersect($industries, $rInd)) {
                return false;
            }
            if ($region !== null && self::regionMatch((string) $region, Bus::arr($r->regions_json), (bool) $r->remote_ok, ! empty($q['remote'])) <= 0) {
                return false;
            }
            if ($tags && ! array_intersect($tags, $rTags)) {
                return false;
            }
            if ($scoreTags && ! array_intersect($scoreTags, Bus::arr($r->score_tags_json))) {
                return false;
            }
            if ($price !== null && $r->price_band !== $price) {
                return false;
            }
            if ($resp !== null && ($r->avg_response_minutes === null || $r->avg_response_minutes > $resp * 60)) {
                return false;
            }
            if (! empty($q['has_case']) && (int) $r->case_count <= 0) {
                return false;
            }
            if (! empty($q['served_min']) && (int) $r->served_count < (int) $q['served_min']) {
                return false;
            }
            if ($kw) {
                $hay = mb_strtolower($r->name.' '.implode(' ', array_map(fn ($t) => $tagNames[$t] ?? $t, $rTags)));
                if (! str_contains($hay, $kw)) {
                    return false;
                }
            }

            return true;
        })->values();

        $pref = $viewerCompanyId ? DB::table('pd_prefs')->where('company_id', $viewerCompanyId)->first() : null;
        $wMatch = (float) (((array) Cfg::get('weights'))['match'] ?? 25);
        $scored = $rows->map(function ($r) use ($pref, $region, $industries, $wMatch) {
            $wantRegion = $region ?? ($pref->region_code ?? null);
            $wantInd = $industries ?: (($pref && $pref->industry_code) ? [$pref->industry_code] : []);
            $m = 0.5;
            if ($wantRegion || $wantInd) {
                $rm = $wantRegion ? self::regionMatch((string) $wantRegion, Bus::arr($r->regions_json), (bool) $r->remote_ok, true) : 0.5;
                $im = $wantInd ? (array_intersect($wantInd, Bus::arr($r->industries_json)) ? 1 : 0) : 0.5;
                $m = 0.5 * $rm + 0.5 * $im;
            }
            $r->match = $m;
            $r->composite = (float) $r->rank_base + $wMatch * $m;

            return $r;
        });

        $sort = (string) ($q['sort'] ?? 'composite');
        $sorted = match ($sort) {
            'score' => $scored->sortByDesc(fn ($r) => [(float) $r->score, (float) $r->composite])->values(),
            'response' => $scored->sortBy(fn ($r) => $r->avg_response_minutes ?? PHP_INT_MAX)->values(),
            'served' => $scored->sortByDesc(fn ($r) => [(int) $r->served_count, (float) $r->composite])->values(),
            'newest' => $scored->sortByDesc(fn ($r) => (string) ($r->first_activated_at ?? $r->listed_at))->values(),
            default => $scored->sortByDesc('composite')->values(),
        };
        $pageSize = max(1, min(48, (int) ($q['page_size'] ?? Cfg::get('page_size'))));
        $page = max(1, (int) ($q['page'] ?? 1));
        $seq = $sort === 'composite' ? $this->arrange($sorted->all(), $pageSize) : array_map(fn ($r) => [$r, false], $sorted->all());
        $total = count($seq);
        $slice = array_slice($seq, ($page - 1) * $pageSize, $pageSize);

        return [
            'items' => array_map(fn ($pair) => $this->card($pair[0], $pair[1], $pair[2] ?? false), $slice),
            'total' => $total, 'page' => $page, 'page_size' => $pageSize,
        ];
    }

    /**
     * 推广位与新入驻曝光：每页第 1、5、9 位放推广（≤3，标「推广」，同页不重复，按天轮转）；
     * 第一页再给 2 个新入驻保护期内的伙伴曝光位（防头部垄断）。推广伙伴本身也必须在名录里（rows 已过滤）。
     *
     * @return list<array{0:object,1:bool,2?:bool}>  [行, 是否推广, 是否新入驻曝光]
     */
    private function arrange(array $organic, int $pageSize): array
    {
        $positions = array_values(array_filter(array_map(fn ($p) => (int) $p - 1, (array) Cfg::get('promo_positions')), fn ($p) => $p >= 0 && $p < $pageSize));
        $positions = array_slice($positions, 0, max(0, min(3, (int) Cfg::get('promo_slots_per_page'))));
        $promos = array_values(array_filter($organic, fn ($r) => (bool) $r->promo));
        $seed = (int) Clock::now()->format('Ymd');
        if (count($promos) > 1) {
            $off = $seed % count($promos);
            $promos = array_merge(array_slice($promos, $off), array_slice($promos, 0, $off));
        }
        // 新入驻曝光：保护期内、不在第一页自然位里的，挑 2 个提到第一页
        $newSlots = (int) Cfg::get('newcomer_slots');
        $boosted = [];
        if ($newSlots > 0) {
            $tail = array_slice($organic, $pageSize);
            $cands = array_values(array_filter($tail, fn ($r) => (bool) $r->in_protection && ! $r->promo));
            if ($cands) {
                mt_srand($seed);
                shuffle($cands);
                mt_srand();
                $boosted = array_slice($cands, 0, $newSlots);
                $ids = array_map(fn ($r) => $r->subject_id, $boosted);
                $organic = array_values(array_filter($organic, fn ($r) => ! in_array($r->subject_id, $ids, true)));
                foreach ($boosted as $i => $b) {
                    array_splice($organic, min(count($organic), 2 + 4 * $i), 0, [$b]);
                }
            }
        }
        $boostIds = array_map(fn ($r) => $r->subject_id, $boosted);
        if (! $promos || ! $positions) {
            return array_map(fn ($r) => [$r, false, in_array($r->subject_id, $boostIds, true)], $organic);
        }

        $out = [];
        $queue = $organic;
        $pi = 0;
        $guard = 0;
        while ($queue && $guard++ < 10000) {
            $pagePromos = [];
            foreach ($positions as $_) {
                if (count($pagePromos) >= count($promos)) {
                    break;
                }
                $pagePromos[] = $promos[$pi % count($promos)];
                $pi++;
            }
            $promoIds = array_map(fn ($r) => $r->subject_id, $pagePromos);
            $page = [];
            $deferred = [];
            for ($pos = 0; $pos < $pageSize; $pos++) {
                $idx = array_search($pos, $positions, true);
                if ($idx !== false && isset($pagePromos[$idx])) {
                    $page[] = [$pagePromos[$idx], true, false];

                    continue;
                }
                while ($queue && in_array($queue[0]->subject_id, $promoIds, true)) {
                    $deferred[] = array_shift($queue);
                }
                if (! $queue) {
                    break;
                }
                $r = array_shift($queue);
                $page[] = [$r, false, in_array($r->subject_id, $boostIds, true)];
            }
            $queue = array_merge($deferred, $queue);
            // 只剩被推广的伙伴且它们本页已出现：不再为它们单开一页
            if ($queue && ! array_diff(array_map(fn ($r) => $r->subject_id, $queue), $promoIds) && count($page) > count($pagePromos)) {
                $queue = [];
            }
            $out = array_merge($out, $page);
            if (count($page) <= count($pagePromos)) {
                break;
            }
        }

        return $out;
    }

    /** 地区匹配：同市 / 伙伴覆盖全省 1，同省 0.7，支持远程 0.4，否则 0。地区码用 6 位行政区划码 */
    public static function regionMatch(string $want, array $partnerRegions, bool $remoteOk, bool $acceptRemote): float
    {
        $prov = substr($want, 0, 2).'0000';
        $best = 0.0;
        foreach ($partnerRegions as $r) {
            $r = (string) $r;
            if ($r === $want || $r === $prov || $r === '000000') {
                return 1.0;
            }
            if (substr($r, 0, 2) === substr($want, 0, 2)) {
                $best = max($best, 0.7);
            }
        }
        if ($best === 0.0 && $remoteOk && $acceptRemote) {
            $best = 0.4;
        }

        return $best;
    }

    /** 企业端卡片：只展示标签、星级（≥3 条评价）和客观指标区间，不展示分数（Z13） */
    public function card(object $r, bool $promo = false, bool $newcomer = false): array
    {
        $profile = DB::table('pd_profiles')->where('subject_id', $r->subject_id)->first(['live_version_id']);
        $live = $profile && $profile->live_version_id ? DB::table('pd_profile_versions')->find($profile->live_version_id, ['logo_file_id', 'slogan']) : null;

        return [
            'subject_id' => (int) $r->subject_id,
            'name' => $r->name,
            'logo_url' => $live && $live->logo_file_id ? config('coop.file_url').'/'.rawurlencode($live->logo_file_id) : null,
            'slogan' => $live->slogan ?? null,
            'role_codes' => Bus::arr($r->role_codes_json),
            'tags' => array_slice(Bus::arr($r->tags_json), 0, 4),
            'score_tags' => array_slice(Bus::arr($r->score_tags_json), 0, 3),
            'stars' => $r->stars !== null ? (float) $r->stars : null,
            'review_count' => (int) $r->review_count,
            'newcomer' => (bool) $r->in_protection,
            'regions' => Bus::arr($r->regions_json),
            'remote_ok' => (bool) $r->remote_ok,
            'price_band' => $r->price_band,
            'response_band' => self::responseBand($r->avg_response_minutes),
            'served_band' => self::servedBand((int) $r->served_count),
            'case_count' => (int) $r->case_count,
            'promo' => $promo,
            'newcomer_slot' => $newcomer,
        ];
    }

    public static function responseBand(?int $minutes): ?string
    {
        if ($minutes === null) {
            return null;
        }

        return match (true) {
            $minutes <= 240 => '4 小时内',
            $minutes <= 1440 => '24 小时内',
            $minutes <= 2880 => '48 小时内',
            default => '48 小时以上',
        };
    }

    public static function servedBand(int $n): string
    {
        return match (true) {
            $n <= 0 => '暂无',
            $n < 5 => '1–4 家',
            $n < 10 => '5–9 家',
            $n < 50 => '10–49 家',
            default => '50 家以上',
        };
    }

    /** 详情：在名录 / 与看的企业有合作或往来 / 本伙伴自己 / 平台管理员 才能看 */
    public function detail(int $subjectId, int $viewerCompanyId, bool $platformAdmin): array
    {
        $l = DB::table('pd_listings')->where('subject_id', $subjectId)->first();
        $own = $l && (int) $l->company_id === $viewerCompanyId;
        $related = DB::table('pd_cooperations')->where('subject_id', $subjectId)->where('company_id', $viewerCompanyId)->exists()
            || DB::table('pd_outreaches')->where('subject_id', $subjectId)->where('company_id', $viewerCompanyId)->exists();
        if (! $l || (! $l->listed && ! $own && ! $related && ! $platformAdmin)) {
            throw CoopException::notFound('服务商不存在或已下架');
        }
        $profile = DB::table('pd_profiles')->where('subject_id', $subjectId)->first();
        $live = $profile && $profile->live_version_id ? DB::table('pd_profile_versions')->find($profile->live_version_id) : null;
        $ps = app(ProfileService::class);
        $active = DB::table('pd_cooperations')->where('subject_id', $subjectId)->where('company_id', $viewerCompanyId)->whereNotNull('active_key')->first(['id', 'status']);
        $blocked = DB::table('pd_blocks')->where('subject_id', $subjectId)->where('company_id', $viewerCompanyId)->exists();

        return $this->card($l) + [
            'listed' => (bool) $l->listed,
            'is_self' => $own,
            'home' => $live ? $ps->versionOut($live, false) : null,
            'industries' => Bus::arr($l->industries_json),
            'team_size_band' => $profile->team_size_band ?? null,
            'founded_year' => $profile->founded_year ?? null,
            'promise' => $profile ? Bus::arr($profile->promise_json) : [],
            'active_cooperation' => $active ? ['id' => (int) $active->id, 'status' => $active->status] : null,
            'blocked' => $blocked,
        ];
    }

    /** 伙伴后台「名录状态」卡片 */
    public function status(int $subjectId): array
    {
        $r = $this->recompute($subjectId);
        $keys = array_column($r['reasons'], 'key');
        $names = ['L1' => '套餐含进名录权益', 'L2' => '身份状态正常', 'L3' => '主页已审核通过且信息完整', 'L4' => '评分达标（新入驻 90 天内不看分）', 'L5' => '资质未过期、无下架处罚'];

        return [
            'listed' => $r['listed'],
            'conditions' => array_map(fn ($k) => ['key' => $k, 'name' => $names[$k], 'passed' => ! in_array($k, $keys, true),
                'reasons' => array_values(array_map(fn ($x) => $x['text'], array_filter($r['reasons'], fn ($x) => $x['key'] === $k)))], array_keys($names)),
        ];
    }
}
