<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\S;
use Illuminate\Support\Facades\DB;

/**
 * 反作弊：关联企业识别（P4 §6.1）。
 *   信号来源：ps_fingerprints（只存哈希）。写入口：POST /internal/partner/score/signals（网关 / users-service / company-service 推），
 *   以及本模块从 A、D 的表里能拿到的（伙伴主体的信用代码、成员重叠走 company-service 只读库时由日结补）。
 *   强信号（同信用代码 / 同法人 / 成员重叠 / 同收付款账户）直接判关联；中（同手机 / 邮箱域）2 分；弱（同 IP / 设备，需 ≥ 3 天）1 分；累计 ≥ 3 → 疑似（人工）。
 *   关联只把数据权重置 0，不直接处罚。
 */
class Relations
{
    public const STRONG = ['CREDIT_CODE', 'LEGAL_PERSON', 'MEMBER', 'BANK_ACCOUNT'];
    public const MEDIUM = ['PHONE', 'EMAIL_DOMAIN', 'INVITE'];
    public const WEAK = ['IP', 'DEVICE', 'REG_IP'];

    private array $memo = [];

    /** 记一条信号（幂等：同企业同种同哈希同一天只记一次） */
    public function signal(int $companyId, string $kind, string $hash, ?string $day = null): void
    {
        $kind = strtoupper($kind);
        if ($companyId <= 0 || $hash === '' || ! in_array($kind, [...self::STRONG, ...self::MEDIUM, ...self::WEAK], true)) {
            return;
        }
        DB::table('ps_fingerprints')->insertOrIgnore(['company_id' => $companyId, 'kind' => $kind, 'hash' => mb_substr($hash, 0, 64), 'day' => $day ?? S::now()->toDateString(), 'created_at' => now()]);
    }

    /** 关联权重：client_company_id → 0（强 / 确认）| 0.3（疑似）；不在表里 = 1 */
    public function relatedWeights(int $companyId): array
    {
        if (isset($this->memo[$companyId])) {
            return $this->memo[$companyId];
        }
        $out = [];
        $rows = DB::table('ps_relations')->where(fn ($q) => $q->where('company_a', $companyId)->orWhere('company_b', $companyId))
            ->whereIn('verdict', ['AUTO', 'CONFIRMED', 'SUSPECT'])->get();
        foreach ($rows as $r) {
            $other = (int) $r->company_a === $companyId ? (int) $r->company_b : (int) $r->company_a;
            $out[$other] = $r->verdict === 'SUSPECT' ? 0.3 : 0.0;
        }

        return $this->memo[$companyId] = $out;
    }

    public function check(int $a, int $b): array
    {
        [$x, $y] = $a < $b ? [$a, $b] : [$b, $a];
        $r = DB::table('ps_relations')->where('company_a', $x)->where('company_b', $y)->first();
        $related = $r !== null && in_array($r->verdict, ['AUTO', 'CONFIRMED'], true);

        return ['related' => $related, 'level' => $r === null ? 'NONE' : ($r->verdict === 'SUSPECT' ? 'SUSPECT' : ($related ? 'STRONG' : 'CLEARED'))];
    }

    /**
     * 日结：只看「伙伴企业 × 它的客户企业」这些对（全量两两比较没有意义且太贵）。
     * @return int 新增或变化的关系数
     */
    public function detect(?int $onlyPartner = null, ?int $onlyClient = null): int
    {
        // 指定一对时只算这一对（评价 / 投诉落库前即时判一次，免得新客户要等到第二天日结才降权）
        $pairs = $onlyPartner !== null && $onlyClient !== null
            ? collect([(object) ['p' => $onlyPartner, 'c' => $onlyClient]])
            : DB::table('ps_service_links as l')->join('pt_subjects as s', 's.id', '=', 'l.subject_id')->whereNotNull('s.company_id')
                ->select('s.company_id as p', 'l.client_company_id as c')->distinct()->get();
        $changed = 0;
        $since = S::now()->subDays(30)->toDateString();
        foreach ($pairs as $pair) {
            $p = (int) $pair->p;
            $c = (int) $pair->c;
            if ($p === $c) {
                continue;
            }
            $signals = [];
            $score = 0;
            $strong = false;
            $fpP = DB::table('ps_fingerprints')->where('company_id', $p)->get(['kind', 'hash', 'day']);
            if ($fpP->isEmpty()) {
                continue;
            }
            $fpC = DB::table('ps_fingerprints')->where('company_id', $c)->get(['kind', 'hash', 'day']);
            foreach ($fpP->groupBy('kind') as $kind => $rows) {
                $mine = $rows->pluck('hash')->unique()->all();
                $theirs = $fpC->where('kind', $kind)->pluck('hash')->unique()->all();
                if (array_intersect($mine, $theirs) === []) {
                    continue;
                }
                if (in_array($kind, self::STRONG, true)) {
                    $strong = true;
                    $signals[] = ['kind' => $kind, 'strength' => 'STRONG'];
                } elseif (in_array($kind, self::MEDIUM, true)) {
                    $score += 2;
                    $signals[] = ['kind' => $kind, 'strength' => 'MEDIUM'];
                } else {
                    // 弱信号：30 天内 ≥ 3 个不同日子同时出现同一哈希
                    $daysP = $rows->where('day', '>=', $since)->groupBy('hash')->map(fn ($g) => $g->pluck('day')->map(fn ($d) => substr((string) $d, 0, 10))->all());
                    $days = 0;
                    foreach ($fpC->where('kind', $kind)->where('day', '>=', $since)->groupBy('hash') as $h => $g) {
                        $days = max($days, count(array_intersect($daysP[$h] ?? [], $g->pluck('day')->map(fn ($d) => substr((string) $d, 0, 10))->all())));
                    }
                    if ($days >= 3 || $kind === 'REG_IP') {
                        $score += 1;
                        $signals[] = ['kind' => $kind, 'strength' => 'WEAK', 'days' => $days];
                    }
                }
            }
            if (! $strong && $score < 3) {
                continue;
            }
            [$a, $b] = $p < $c ? [$p, $c] : [$c, $p];
            $row = DB::table('ps_relations')->where('company_a', $a)->where('company_b', $b)->first();
            if ($row !== null && in_array($row->verdict, ['CONFIRMED'], true)) {
                continue;
            }
            if ($row !== null && $row->verdict === 'CLEARED' && $row->cleared_until && S::parse($row->cleared_until) > S::now()) {
                continue; // 人工排除后 180 天内同样信号不再提醒
            }
            $verdict = $strong ? 'AUTO' : 'SUSPECT';
            DB::table('ps_relations')->updateOrInsert(['company_a' => $a, 'company_b' => $b], [
                'signals' => S::json($signals), 'strength_score' => $strong ? 99 : $score, 'verdict' => $verdict,
                'first_seen' => $row->first_seen ?? now(), 'last_seen' => now(), 'updated_at' => now(), 'created_at' => $row->created_at ?? now(),
            ]);
            $changed++;
        }
        if ($changed > 0) {
            $this->memo = [];
            $this->discount();
        }

        return $changed;
    }

    /** 把关联企业的事实标 counted = 0、评价权重重算（数据只降权，不删） */
    public function discount(): void
    {
        foreach (DB::table('ps_relations')->whereIn('verdict', ['AUTO', 'CONFIRMED'])->get() as $r) {
            foreach ([[(int) $r->company_a, (int) $r->company_b], [(int) $r->company_b, (int) $r->company_a]] as [$p, $c]) {
                $sid = DB::table('pt_subjects')->where('company_id', $p)->value('id');
                if (! $sid) {
                    continue;
                }
                DB::table('ps_facts')->where('subject_id', $sid)->where('client_company_id', $c)->where('counted', true)
                    ->update(['counted' => false, 'discount_reason' => 'RELATED']);
                DB::table('ps_reviews')->where('subject_id', $sid)->where('client_company_id', $c)->update(['weight' => 0, 'updated_at' => now()]);
            }
        }
        foreach (DB::table('ps_relations')->where('verdict', 'SUSPECT')->get() as $r) {
            foreach ([[(int) $r->company_a, (int) $r->company_b], [(int) $r->company_b, (int) $r->company_a]] as [$p, $c]) {
                $sid = DB::table('pt_subjects')->where('company_id', $p)->value('id');
                if ($sid) {
                    DB::table('ps_reviews')->where('subject_id', $sid)->where('client_company_id', $c)->where('weight', '>', 0.3)->update(['weight' => 0.3, 'updated_at' => now()]);
                }
            }
        }
    }

    /** 人工裁定 */
    public function decide(int $id, bool $confirm, int $userId): object
    {
        $r = DB::table('ps_relations')->where('id', $id)->first();
        if ($r === null) {
            throw \App\Support\PartnerException::notFound('关联记录不存在');
        }
        DB::table('ps_relations')->where('id', $id)->update([
            'verdict' => $confirm ? 'CONFIRMED' : 'CLEARED', 'reviewed_by' => $userId,
            'cleared_until' => $confirm ? null : now()->addDays(180), 'updated_at' => now(),
        ]);
        $this->memo = [];
        if ($confirm) {
            $this->discount();
        } else {
            // 排除：恢复这两家之间被降权的数据
            foreach ([[(int) $r->company_a, (int) $r->company_b], [(int) $r->company_b, (int) $r->company_a]] as [$p, $c]) {
                $sid = DB::table('pt_subjects')->where('company_id', $p)->value('id');
                if ($sid) {
                    DB::table('ps_facts')->where('subject_id', $sid)->where('client_company_id', $c)->where('discount_reason', 'RELATED')->update(['counted' => true, 'discount_reason' => null]);
                    DB::table('ps_reviews')->where('subject_id', $sid)->where('client_company_id', $c)->update(['weight' => 1, 'updated_at' => now()]);
                }
            }
        }

        return DB::table('ps_relations')->where('id', $id)->first();
    }

    public function flush(): void
    {
        $this->memo = [];
    }
}
