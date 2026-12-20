<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\S;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 伙伴 ↔ 客户企业的服务关系。来源：D 的 coop.established / coop.ended、F 的 delegation.* 事件（EventIngest 写 ps_service_links）。
 * 另外兜底查 D 的 pd_cooperations（同库只读），这样 E 上线前已经存在的合作也能投诉 / 评价。
 */
final class ServiceLinks
{
    /** 合作结束后多少天内还能投诉 */
    public const COMPLAIN_DAYS = 90;

    /** 合作期间的对话轮数：优先 D 的 pd_messages（按发言方切换计一轮），没有就用事件里累积的 chat_rounds */
    public static function rounds(object $link): int
    {
        if ($link->ref_type !== 'COOP' || ! Schema::hasTable('pd_conversations') || ! Schema::hasTable('pd_messages')) {
            return (int) $link->chat_rounds;
        }
        $conv = DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', (int) $link->ref_id)->value('id');
        if (! $conv) {
            return (int) $link->chat_rounds;
        }
        $sides = DB::table('pd_messages')->where('conversation_id', $conv)->whereIn('sender_side', ['company', 'partner'])->orderBy('id')->limit(500)->pluck('sender_side')->all();
        $rounds = 0;
        $prev = null;
        foreach ($sides as $s) {
            if ($prev === 'company' && $s === 'partner') {
                $rounds++;
            }
            $prev = $s;
        }

        return max($rounds, (int) $link->chat_rounds);
    }

    /** 按 target（coop:<id> | delegation:<id>）找关系；找不到时尝试从 D 的合作表补建 */
    public static function find(string $kind, string $refId): ?object
    {
        $type = $kind === 'delegation' ? 'DELEGATION' : 'COOP';
        $link = DB::table('ps_service_links')->where('ref_type', $type)->where('ref_id', $refId)->first();
        if ($link === null && $type === 'COOP') {
            $link = self::syncCoop((int) $refId);
        }

        return $link;
    }

    /** 从 D 的 pd_cooperations 补建（只认已成立过的合作：accepted / ended / frozen） */
    public static function syncCoop(int $coopId): ?object
    {
        if (! Schema::hasTable('pd_cooperations')) {
            return null;
        }
        $c = DB::table('pd_cooperations')->where('id', $coopId)->first();
        if ($c === null || $c->accepted_at === null) {
            return null;
        }
        self::upsert((int) $c->subject_id, $c->membership_id ? (int) $c->membership_id : null, $c->role_code, (int) $c->company_id, 'COOP', (string) $c->id,
            $c->ended_at ? 'ENDED' : 'ACTIVE', $c->accepted_at, $c->ended_at, $c->company_user_id ? (int) $c->company_user_id : null);

        return DB::table('ps_service_links')->where('ref_type', 'COOP')->where('ref_id', (string) $c->id)->first();
    }

    public static function upsert(int $sid, ?int $mid, ?string $role, int $clientCompanyId, string $type, string $refId, string $status, mixed $startedAt, mixed $endedAt = null, ?int $contactUserId = null): int
    {
        $row = DB::table('ps_service_links')->where('ref_type', $type)->where('ref_id', $refId)->first();
        $data = array_filter([
            'subject_id' => $sid, 'membership_id' => $mid, 'role_code' => $role, 'client_company_id' => $clientCompanyId, 'status' => $status,
            'started_at' => $startedAt, 'ended_at' => $endedAt, 'contact_user_id' => $contactUserId,
        ], fn ($v) => $v !== null);
        if ($row === null) {
            return (int) DB::table('ps_service_links')->insertGetId($data + ['ref_type' => $type, 'ref_id' => $refId, 'created_at' => now(), 'updated_at' => now()]);
        }
        if (($row->status ?? '') === 'ENDED') {
            unset($data['status']); // 结束了就不再被晚到的事件改回 ACTIVE
        }
        DB::table('ps_service_links')->where('id', $row->id)->update($data + ['updated_at' => now()]);

        return (int) $row->id;
    }

    /** 这条关系现在还能不能投诉：委托记录、合作中、或结束不满 90 天（P4 §5.3）。列表、提交、直达链接都用这一个判断 */
    public static function canComplain(object $link): bool
    {
        return $link->ref_type === 'DELEGATION' || $link->status === 'ACTIVE' || ($link->ended_at && S::parse($link->ended_at)->addDays(self::COMPLAIN_DAYS) >= S::now());
    }

    /** 本企业与所有伙伴的关系（先把还没登记的合作补上），新的在前 */
    public static function ofCompany(int $companyId): \Illuminate\Support\Collection
    {
        if (Schema::hasTable('pd_cooperations')) {
            $known = DB::table('ps_service_links')->where('client_company_id', $companyId)->where('ref_type', 'COOP')->pluck('ref_id')->map(fn ($v) => (int) $v)->all();
            foreach (DB::table('pd_cooperations')->where('company_id', $companyId)->whereNotNull('accepted_at')->whereNotIn('id', $known ?: [0])->orderByDesc('id')->limit(200)->pluck('id') as $id) {
                self::syncCoop((int) $id);
            }
        }

        return DB::table('ps_service_links')->where('client_company_id', $companyId)->orderByDesc('started_at')->orderByDesc('id')->limit(500)->get();
    }

    /** 企业与伙伴之间是否有可投诉的关系：合作中、结束不满 90 天，或有委托记录（P4 §5.3） */
    public static function complainable(int $companyId, int $sid): ?object
    {
        if (Schema::hasTable('pd_cooperations')) {
            foreach (DB::table('pd_cooperations')->where('company_id', $companyId)->where('subject_id', $sid)->whereNotNull('accepted_at')->pluck('id') as $cid) {
                self::syncCoop((int) $cid);
            }
        }

        return DB::table('ps_service_links')->where('client_company_id', $companyId)->where('subject_id', $sid)
            ->where(fn ($q) => $q->where('ref_type', 'DELEGATION')->orWhere('status', 'ACTIVE')->orWhere('ended_at', '>=', now()->subDays(self::COMPLAIN_DAYS)))
            ->orderByDesc('id')->first();
    }
}
