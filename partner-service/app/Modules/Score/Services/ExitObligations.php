<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Services\PartnerLifecycle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 退出义务（A.md：监听 membership.exit_requested → registerObligation，结清后 resolveObligationByRef）。
 * E 登记三类：未结投诉 COMPLAINT、待审申诉 APPEAL、未结违约账单 PENALTY。
 * 为什么用「扫一遍」而不是在每个状态迁移点 resolve：迁移点分散在投诉/申诉/账单三个服务里，漏一个伙伴就永远退不掉；
 * sweep() 在每次迁移后与每 15 分钟的 SLA 任务里都跑，按对象当前状态判断是否已结清，幂等。
 */
final class ExitObligations
{
    public const OWNER = 'SCORE';

    public function register(int $mid, int $sid): void
    {
        foreach ($this->openItems($sid) as [$kind, $ref, $title]) {
            try {
                app(PartnerLifecycle::class)->registerObligation($mid, $kind, $ref, self::OWNER, $title);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** 结清已了结的义务；$sid 为空时扫所有退出中身份 */
    public function sweep(?int $sid = null): int
    {
        if (! DB::getSchemaBuilder()->hasTable('pt_exit_obligations')) {
            return 0;
        }
        $q = DB::table('pt_exit_obligations as o')->join('pt_memberships as m', 'm.id', '=', 'o.membership_id')
            ->where('o.owner', self::OWNER)->where('o.status', 'OPEN')->select('o.membership_id', 'o.kind', 'o.ref', 'm.subject_id');
        if ($sid !== null) {
            $q->where('m.subject_id', $sid);
        }
        $n = 0;
        foreach ($q->limit(500)->get() as $o) {
            if ($this->stillOpen((string) $o->kind, (string) $o->ref)) {
                continue;
            }
            try {
                app(PartnerLifecycle::class)->resolveObligationByRef((int) $o->membership_id, (string) $o->kind, (string) $o->ref, '评分模块：已了结');
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /** 给伙伴看的退出义务：平台还没受理（含受理前撤回、不予受理）的投诉不能露出来。义务照样登记，只是不显示 */
    public static function forPartner(Collection $rows): Collection
    {
        $no = static fn (object $o): string => substr((string) $o->ref, strlen('complaint:'));
        $mine = $rows->filter(static fn ($o) => $o->owner === self::OWNER && $o->kind === 'COMPLAINT');
        if ($mine->isEmpty()) {
            return $rows;
        }
        $open = DB::table('ps_complaints')->whereIn('complaint_no', $mine->map($no)->values()->all())->get()
            ->filter(static fn ($c) => Complaints::openToPartner($c))->pluck('complaint_no')->all();

        return $rows->reject(static fn ($o) => $o->owner === self::OWNER && $o->kind === 'COMPLAINT' && ! in_array($no($o), $open, true))->values();
    }

    /** @return list<array{0:string,1:string,2:string}> */
    private function openItems(int $sid): array
    {
        $out = [];
        foreach (DB::table('ps_complaints')->where('subject_id', $sid)->whereIn('status', Complaints::OPEN)->pluck('complaint_no') as $no) {
            $out[] = ['COMPLAINT', 'complaint:'.$no, '投诉 '.$no.' 未结'];
        }
        foreach (DB::table('ps_appeals')->where('subject_id', $sid)->where('status', 'PENDING')->pluck('appeal_no') as $no) {
            $out[] = ['APPEAL', 'appeal:'.$no, '申诉 '.$no.' 待审'];
        }
        foreach (DB::table('ps_penalty_bills')->where('subject_id', $sid)
            ->where(fn ($q) => $q->whereIn('status', PenaltyBills::OPEN)->orWhere(fn ($q2) => $q2->where('status', 'EXECUTED')->where('arrears_cents', '>', 0)))
            ->pluck('bill_no') as $no) {
            $out[] = ['PENALTY', 'bill:'.$no, '违约账单 '.$no.' 未结清'];
        }

        return $out;
    }

    private function stillOpen(string $kind, string $ref): bool
    {
        [, $no] = array_pad(explode(':', $ref, 2), 2, '');

        return match ($kind) {
            'COMPLAINT' => DB::table('ps_complaints')->where('complaint_no', $no)->whereIn('status', Complaints::OPEN)->exists(),
            'APPEAL' => DB::table('ps_appeals')->where('appeal_no', $no)->where('status', 'PENDING')->exists(),
            'PENALTY' => DB::table('ps_penalty_bills')->where('bill_no', $no)
                ->where(fn ($q) => $q->whereIn('status', PenaltyBills::OPEN)->orWhere(fn ($q2) => $q2->where('status', 'EXECUTED')->where('arrears_cents', '>', 0)))->exists(),
            default => true,
        };
    }
}
