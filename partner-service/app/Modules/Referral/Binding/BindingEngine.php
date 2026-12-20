<?php

namespace App\Modules\Referral\Binding;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Services\ReferralCooperations;
use App\Modules\Referral\Binding\Ports\CentralPort;
use App\Modules\Referral\Binding\Ports\CentralUnavailable;
use App\Modules\Referral\Codes\SubjectGate;
use App\Modules\Referral\Support\Ref;
use App\Modules\Referral\Tickets\TicketService;
use App\Support\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 绑定引擎（PR3，product/18 §2.2、19 D3）。
 *
 * 结果统一 {result, reason?}：
 *   bound     已绑定（含之前已经绑过：同一 company 多次调用结果相同）
 *   skipped   这次不处理，票据不消费（开关关闭 disabled、没有票据 no_ticket、只读库查不了 ro_unavailable、
 *             中心库还查不到用户 / 企业 user_not_found / company_not_found）——对账任务会再试
 *   rejected  判定不通过，票据消费掉（原因码见下）；同一 company 再调返回同一个原因
 *
 * 「第一家公司」判定（方案 §2.2 第 1–6 条，全部满足才绑定；每条一个原因码）：
 *   1 user_not_new          用户不是票据签发之后注册的（users.created_at < 票据签发时间）
 *   2 not_first_company     不是该用户作为创建人建的第一家，或用户名下已有别的公司（含别人拉他进去的）
 *   3 company_too_late      建企业晚于注册后 REFERRAL_COMPANY_WITHIN_DAYS 天
 *     ticket_expired        建企业时票据已过期（第 3 条后半）
 *   4 company_has_partner   公司已有推荐归属，或有非终态合作
 *   5 partner_inactive      码对应的服务商主体不是有效会员（ACTIVE / GRACE、未冻结 / 清退、未拉黑）
 *   6 self_referral         创建人是服务商员工 / 主体本人 / 手机号与服务商联系电话相同，或公司就是服务商自己
 * 另外：not_creator（这个用户不是这家公司的创建人）、ticket_invalid（伪造 / 不存在）、ticket_used（已消费 / 已挂别的用户 = 重放）、
 *       ticket_user_mismatch（票据挂的是别的用户）。
 */
class BindingEngine
{
    public const CRITERIA = [
        1 => 'user_not_new',
        2 => 'not_first_company',
        3 => 'company_too_late',
        4 => 'company_has_partner',
        5 => 'partner_inactive',
        6 => 'self_referral',
    ];

    public function __construct(
        private readonly TicketService $tickets,
        private readonly CentralPort $central,
        private readonly AuditLogger $audit,
    ) {}

    public static function out(string $result, ?string $reason = null, array $extra = []): array
    {
        return ['result' => $result, 'reason' => $reason] + $extra;
    }

    // ================================================================ attach-user

    /** 网关：注册成功后把新用户挂到票据上（只认这次请求新建的用户，由网关保证）。幂等 */
    public function attachUser(?string $raw, int $userId, ?string $ip = null, ?string $ua = null): array
    {
        if (! Ref::enabled()) {
            return self::out('skipped', 'disabled');
        }
        if ($userId <= 0) {
            return self::out('rejected', 'bad_request');
        }
        $t = $this->tickets->find($raw);
        if ($t === null) {
            return self::out('rejected', 'ticket_invalid');
        }
        if ($t->user_id !== null && (int) $t->user_id === $userId) {
            return self::out('attached', null, ['subject_id' => (int) $t->subject_id]);
        }
        if ($t->user_id !== null || $t->status !== 'NEW') {
            return self::out('rejected', $t->status === 'EXPIRED' ? 'ticket_expired' : 'ticket_used');
        }
        if (TicketService::expired($t)) {
            DB::table('pr_tickets')->where('id', $t->id)->where('status', 'NEW')->update(['status' => 'EXPIRED', 'updated_at' => now()]);

            return self::out('rejected', 'ticket_expired');
        }
        $n = DB::table('pr_tickets')->where('id', $t->id)->where('status', 'NEW')->whereNull('user_id')->update([
            'status' => 'ATTACHED', 'user_id' => $userId, 'attached_at' => now(),
            'reg_ip_hash' => Ref::hashOf($ip), 'reg_ua_hash' => Ref::hashOf($ua), 'updated_at' => now(),
        ]);
        if ($n === 0) {
            $t = DB::table('pr_tickets')->find($t->id);

            return $t !== null && (int) $t->user_id === $userId ? self::out('attached', null, ['subject_id' => (int) $t->subject_id]) : self::out('rejected', 'ticket_used');
        }

        return self::out('attached', null, ['subject_id' => (int) $t->subject_id]);
    }

    // ================================================================ ticket-check

    /** 网关在 invite_only 模式下放行注册用：票据存在、未挂人、未过期、服务商有效 */
    public function ticketCheck(?string $raw): array
    {
        if (! Ref::enabled()) {
            return ['valid' => false, 'result' => 'skipped', 'reason' => 'disabled'];
        }
        $t = $this->tickets->find($raw);
        if ($t === null) {
            return ['valid' => false, 'reason' => 'ticket_invalid'];
        }
        if ($t->status !== 'NEW') {
            return ['valid' => false, 'reason' => $t->status === 'EXPIRED' ? 'ticket_expired' : 'ticket_used'];
        }
        if (TicketService::expired($t)) {
            return ['valid' => false, 'reason' => 'ticket_expired'];
        }
        if (! SubjectGate::valid((int) $t->subject_id)) {
            return ['valid' => false, 'reason' => 'partner_inactive'];
        }

        return ['valid' => true, 'partner_display_name' => SubjectGate::displayName((int) $t->subject_id), 'expires_at' => Carbon::parse((string) $t->expires_at)->toIso8601String()];
    }

    // ================================================================ bind

    /**
     * 网关：create-enterprise 成功后通知；对账任务补做时 $ticketId 指定票据。
     *
     * @param  array{ip?:?string, ua?:?string}  $client  网关可带上建企业请求的来源（只存哈希，异常看板用）
     */
    public function bind(int $userId, int $companyId, ?string $raw = null, string $source = 'notify', ?int $ticketId = null, array $client = []): array
    {
        if (! Ref::enabled()) {
            return self::out('skipped', 'disabled');
        }
        if ($userId <= 0 || $companyId <= 0) {
            return self::out('rejected', 'bad_request');
        }
        if (($done = $this->previous($companyId)) !== null) {
            return $done;
        }

        // —— 找票据：带了就用带的；没带就找这个用户最近挂上的（最后一次点击归因）
        if ($ticketId !== null) {
            $t = DB::table('pr_tickets')->find($ticketId);
        } elseif ($raw !== null && $raw !== '') {
            $t = $this->tickets->find($raw);
            if ($t === null) {
                return self::out('rejected', 'ticket_invalid');
            }
            // RP R-02：带来的票据没挂在这个用户身上（注册后又扫了别家的码 / 浏览器里残留的旧票据），而该用户注册时已挂上票据：
            // 以注册时挂上的为准。否则后扫的票据必被判 user_not_new，并把这家企业的结果永久记成 rejected，挤掉真正的推荐人。
            if ($t->user_id === null) {
                $attached = $this->attachedTicket($userId);
                if ($attached !== null) {
                    $t = $attached;
                }
            }
        } else {
            $t = $this->attachedTicket($userId);
        }
        if ($t === null) {
            return self::out('skipped', 'no_ticket');
        }
        if ($t->user_id !== null && (int) $t->user_id !== $userId) {
            return self::out('rejected', 'ticket_user_mismatch');
        }
        if (in_array($t->status, ['BOUND', 'REJECTED'], true)) {
            return self::out('rejected', 'ticket_used');
        }

        // —— 判定（要查中心只读库）
        try {
            $user = $this->central->user($userId);
            $company = $this->central->company($companyId);
            if ($user === null) {
                return self::out('skipped', 'user_not_found');
            }
            if ($company === null) {
                return self::out('skipped', 'company_not_found');
            }
            [$reason, $membershipId] = $this->judge($t, $user, $company);
        } catch (CentralUnavailable) {
            return self::out('skipped', 'ro_unavailable');
        }

        if ($reason !== null) {
            return $this->reject($t, $userId, $companyId, $reason);
        }

        return $this->commit($t, $userId, $companyId, (int) $membershipId, $source, $user, $client);
    }

    /** 该用户注册时挂上、还没消费的票据（最近一张） */
    private function attachedTicket(int $userId): ?object
    {
        return DB::table('pr_tickets')->where('user_id', $userId)->whereIn('status', ['ATTACHED', 'EXPIRED'])
            ->orderByDesc('attached_at')->orderByDesc('id')->first();
    }

    /** 同一 company 之前的结果（幂等） */
    public function previous(int $companyId): ?array
    {
        $b = DB::table('pr_bindings')->where('company_id', $companyId)->first();
        if ($b !== null) {
            return self::out('bound', null, ['binding_id' => (int) $b->id, 'subject_id' => (int) $b->subject_id, 'status' => (string) $b->status]);
        }
        $t = DB::table('pr_tickets')->where('company_id', $companyId)->where('status', 'REJECTED')->orderByDesc('id')->first();
        if ($t !== null) {
            return self::out('rejected', (string) $t->reject_reason);
        }

        return null;
    }

    /**
     * 第 1–6 条判定。返回 [原因码|null, 身份 id|null]。
     *
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $company
     * @return array{0:?string, 1:?int}
     */
    public function judge(object $t, array $user, array $company): array
    {
        $userId = (int) $user['id'];
        $companyId = (int) $company['id'];
        $sid = (int) $t->subject_id;
        if ((int) ($company['creator_user_id'] ?? 0) !== $userId) {
            return ['not_creator', null];
        }
        $issued = Carbon::parse((string) $t->issued_at);
        $userAt = ! empty($user['created_at']) ? Carbon::parse((string) $user['created_at']) : null;
        $companyAt = ! empty($company['created_at']) ? Carbon::parse((string) $company['created_at']) : now();

        // 1 票据签发之后注册的新用户
        if ($userAt === null || $userAt->lessThan($issued)) {
            return [self::CRITERIA[1], null];
        }
        // 2 该用户作为创建人建的第一家公司，名下没有别的公司（包括别人拉他进去的）
        $created = $this->central->companiesCreatedBy($userId);
        if ($created === [] || (int) $created[0]['id'] !== $companyId) {
            return [self::CRITERIA[2], null];
        }
        $others = array_values(array_diff($this->central->memberCompanyIds($userId), [$companyId]));
        if ($others !== []) {
            return [self::CRITERIA[2], null];
        }
        // 3 注册后 N 天内建企业，且建企业时票据没过期
        if ($companyAt->greaterThan($userAt->copy()->addDays((int) config('referral.company_within_days', 7)))) {
            return [self::CRITERIA[3], null];
        }
        if ($companyAt->greaterThan(Carbon::parse((string) $t->expires_at))) {
            return ['ticket_expired', null];
        }
        // 4 公司还没有任何服务商归属：没有绑定，也没有非终态合作
        if (DB::table('pr_bindings')->where('company_id', $companyId)->exists()
            || DB::table('pd_cooperations')->where('company_id', $companyId)->whereNotNull('active_key')->exists()) {
            return [self::CRITERIA[4], null];
        }
        // 5 码对应的服务商主体仍是有效会员
        $mid = SubjectGate::validMembership($sid);
        if ($mid === null) {
            return [self::CRITERIA[5], null];
        }
        // 6 防自推
        if ($this->selfReferral($sid, $userId, $companyId, $user['mobile'] ?? null)) {
            return [self::CRITERIA[6], null];
        }

        return [null, $mid];
    }

    private function selfReferral(int $sid, int $userId, int $companyId, ?string $mobile): bool
    {
        $p = SubjectGate::profile($sid);
        $partnerCompany = $p['company_id'];
        if ($partnerCompany !== null && $partnerCompany === $companyId) {
            return true;
        }
        if ($p['user_id'] !== null && $p['user_id'] === $userId) {
            return true;
        }
        $staffIds = [];
        if ($partnerCompany !== null) {
            $staffIds = DB::table('pt_company_staff')->where('company_id', $partnerCompany)->pluck('user_id')->map(fn ($v) => (int) $v)->all();
            if (in_array($userId, $staffIds, true) || in_array($userId, $this->central->companyMemberUserIds($partnerCompany), true)) {
                return true;
            }
        }
        $digits = substr((string) preg_replace('/\D/', '', (string) $mobile), -11);
        if (strlen($digits) < 7) {
            return false;
        }
        $phones = [];
        if ($p['user_id'] !== null) {
            $staffIds[] = $p['user_id'];
        }
        foreach ($this->central->users(array_values(array_unique($staffIds))) as $u) {
            $phones[] = (string) ($u['mobile'] ?? '');
        }
        $phones[] = (string) DB::table('pd_profiles')->where('subject_id', $sid)->value('contact_mobile');
        // PV 的推广设置（对外电话）；表 / 列不存在就跳过
        if (Schema::hasTable('pv_partner_settings')) {
            foreach (['phone', 'contact_phone', 'partner_phone'] as $col) {
                if (Schema::hasColumn('pv_partner_settings', $col)) {
                    $phones[] = (string) DB::table('pv_partner_settings')->where('subject_id', $sid)->value($col);
                }
            }
        }
        foreach ($phones as $ph) {
            $d = substr((string) preg_replace('/\D/', '', $ph), -11);
            if ($d !== '' && $d === $digits) {
                return true;
            }
        }

        return false;
    }

    private function reject(object $t, int $userId, int $companyId, string $reason): array
    {
        $n = DB::table('pr_tickets')->where('id', $t->id)->whereIn('status', ['NEW', 'ATTACHED', 'EXPIRED'])->update([
            'status' => 'REJECTED', 'reject_reason' => $reason, 'company_id' => $companyId,
            'user_id' => $t->user_id ?? $userId, 'attached_at' => $t->attached_at ?? now(), 'consumed_at' => now(), 'updated_at' => now(),
        ]);
        if ($n === 0) {
            return $this->previous($companyId) ?? self::out('rejected', 'ticket_used');
        }
        Log::info('referral.rejected', ['ticket_id' => (int) $t->id, 'company_id' => $companyId, 'reason' => $reason]);

        return self::out('rejected', $reason);
    }

    /** @param array<string, mixed> $user */
    private function commit(object $t, int $userId, int $companyId, int $membershipId, string $source, array $user, array $client): array
    {
        $ticketId = (int) $t->id;
        try {
            $bindingId = DB::transaction(function () use ($ticketId, $userId, $companyId, $membershipId, $source, $user, $client) {
                $tt = DB::table('pr_tickets')->where('id', $ticketId)->lockForUpdate()->first();
                if ($tt === null || ! in_array($tt->status, ['NEW', 'ATTACHED', 'EXPIRED'], true)) {
                    return null;
                }
                if (DB::table('pr_bindings')->where('company_id', $companyId)->exists()) {
                    return null;
                }
                try {
                    $id = (int) DB::table('pr_bindings')->insertGetId([
                        'company_id' => $companyId, 'subject_id' => $tt->subject_id, 'membership_id' => $membershipId, 'code_id' => $tt->code_id,
                        'ticket_id' => $tt->id, 's' => $tt->s, 'user_id' => $userId, 'status' => 'ACTIVE', 'source' => $source, 'bound_at' => now(),
                        'reg_ip_hash' => Ref::hashOf($client['ip'] ?? null) ?? $tt->reg_ip_hash ?? $tt->ip_hash,
                        'reg_ua_hash' => Ref::hashOf($client['ua'] ?? null) ?? $tt->reg_ua_hash ?? $tt->ua_hash,
                        'mobile_prefix' => Ref::mobilePrefix($user['mobile'] ?? null),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                } catch (QueryException) {
                    return null; // company_id 唯一：并发时另一个请求先绑上了
                }
                DB::table('pr_tickets')->where('id', $tt->id)->update([
                    'status' => 'BOUND', 'company_id' => $companyId, 'user_id' => $tt->user_id ?? $userId, 'attached_at' => $tt->attached_at ?? now(),
                    'consumed_at' => now(), 'updated_at' => now(),
                ]);

                return $id;
            }, 3);
        } catch (Throwable $e) {
            if (($done = $this->previous($companyId)) !== null) {
                return $done;
            }
            throw $e;
        }
        if ($bindingId === null) {
            return $this->previous($companyId) ?? self::out('rejected', 'ticket_used');
        }
        $this->afterBound((int) $bindingId);
        $b = DB::table('pr_bindings')->find($bindingId);

        return self::out('bound', null, ['binding_id' => (int) $bindingId, 'subject_id' => (int) $b->subject_id, 'status' => (string) $b->status]);
    }

    /** 绑定成功后的联动：自动建合作（origin=referral）、关新客线索、发 referral.bound、审计。任何一步失败只记日志，不影响归属 */
    public function afterBound(int $bindingId, string $ref = 'binding'): void
    {
        $b = DB::table('pr_bindings')->find($bindingId);
        if ($b === null) {
            return;
        }
        $this->ensureCooperation($b, $ref);
        try {
            app(NewLeadService::class)->closeForCompany((int) $b->company_id, 'referral_bound');
        } catch (Throwable $e) {
            Log::warning('referral.lead_close_failed', ['binding_id' => $bindingId, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
        $role = $b->membership_id ? DB::table('pt_memberships')->where('id', $b->membership_id)->value('role_type_code') : null;
        try {
            PartnerEvents::emit('referral.bound', [
                'event_uid' => 'referral.bound:'.$bindingId.':'.$b->subject_id,
                'event_name' => 'referral.bound',
                'occurred_at' => now()->toIso8601String(),
                'partner_id' => (int) $b->subject_id,
                'subject_id' => (int) $b->subject_id,
                'membership_id' => $b->membership_id ? (int) $b->membership_id : null,
                'role_code' => $role,
                'client_company_id' => (int) $b->company_id,
                'ref_type' => 'referral_binding',
                'ref_id' => (string) $bindingId,
                'binding_id' => $bindingId,
                'code_id' => $b->code_id ? (int) $b->code_id : null,
                's' => $b->s,
                'user_id' => $b->user_id ? (int) $b->user_id : null,
                'source' => (string) $b->source,
            ], 'referral.bound:'.$bindingId.':'.$b->subject_id);
        } catch (Throwable $e) {
            report($e);
        }
        $this->audit->log(null, 'referral.bound', 'company', (int) $b->company_id, null,
            ['binding_id' => $bindingId, 'subject_id' => (int) $b->subject_id, 'source' => (string) $b->source, 'ticket_id' => $b->ticket_id ? (int) $b->ticket_id : null], (int) ($b->user_id ?? 0), (int) $b->company_id);
    }

    /** 给归属补上合作（幂等）。失败只记日志，cooperation_id 留空，由 reconcile 再补 */
    private function ensureCooperation(object $b, string $ref): bool
    {
        try {
            $r = app(ReferralCooperations::class)->ensure((int) $b->company_id, (int) $b->subject_id, $b->membership_id ? (int) $b->membership_id : null, $ref.':'.$b->id, $b->user_id ? (int) $b->user_id : null);
            DB::table('pr_bindings')->where('id', $b->id)->update(['cooperation_id' => $r['cooperation_id'], 'updated_at' => now()]);

            return true;
        } catch (Throwable $e) {
            Log::warning('referral.coop_failed', ['binding_id' => (int) $b->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return false;
        }
    }

    /**
     * 归属已生效但合作没建成（建合作那一步出过错）：补建，否则客户永远不出现在服务商的客户列表里。
     * 服务商此刻不是有效会员的不补；客户自己结束过的合作 cooperation_id 有值，不会被重建。
     */
    private function repairCooperations(int $pageSize): int
    {
        $n = 0;
        DB::table('pr_bindings')->where('status', 'ACTIVE')->whereNull('cooperation_id')->chunkById($pageSize, function ($rows) use (&$n) {
            foreach ($rows as $b) {
                if (SubjectGate::valid((int) $b->subject_id) && $this->ensureCooperation($b, 'reconcile')) {
                    $n++;
                }
            }
        });

        return $n;
    }

    // ================================================================ 对账

    /**
     * 每 10 分钟：已挂用户、未消费、未过期的票据，经 central_ro 找该用户作为创建人的第一家公司，补做绑定。
     * 换设备建企业、网关通知丢失、建企业请求漏带票据都靠这里补上。只读库查不了时整轮停下（下一轮再来）。
     * 按 id 分页走完全部待处理票据（$limit 是每页条数）：只取前一页的话，一直没建企业的用户会把后面的人挡住。
     * 另外补建「归属已生效、合作没建成」的合作。
     *
     * @return array<string, int>
     */
    public function reconcile(int $limit = 500): array
    {
        $stat = ['checked' => 0, 'bound' => 0, 'rejected' => 0, 'skipped' => 0, 'waiting' => 0, 'coop_repaired' => 0];
        if (! Ref::enabled()) {
            return $stat + ['disabled' => 1];
        }
        $stat['coop_repaired'] = $this->repairCooperations($limit);
        $lastId = 0;
        do {
            $rows = DB::table('pr_tickets')->where('status', 'ATTACHED')->whereNotNull('user_id')->where('expires_at', '>', now())
                ->where('id', '>', $lastId)->orderBy('id')->limit($limit)->get(['id', 'user_id']);
            foreach ($rows as $t) {
                $lastId = (int) $t->id;
                $stat['checked']++;
                try {
                    $created = $this->central->companiesCreatedBy((int) $t->user_id);
                } catch (CentralUnavailable) {
                    $stat['skipped']++;
                    $stat['ro_unavailable'] = 1;
                    break 2;
                }
                if ($created === []) {
                    $stat['waiting']++;

                    continue;
                }
                $r = $this->bind((int) $t->user_id, (int) $created[0]['id'], null, 'reconcile', (int) $t->id);
                $key = in_array($r['result'], ['bound', 'rejected', 'skipped'], true) ? $r['result'] : 'skipped';
                $stat[$key]++;
                if ($key !== 'skipped') {
                    // 这家公司已经由别的票据判过（绑上 / 拒绝）：本票据作废，不再每轮重查（不写 company_id，免得改了该公司的幂等结果）
                    DB::table('pr_tickets')->where('id', $t->id)->where('status', 'ATTACHED')
                        ->update(['status' => 'REJECTED', 'reject_reason' => 'superseded', 'consumed_at' => now(), 'updated_at' => now()]);
                }
                if (($r['reason'] ?? null) === 'ro_unavailable') {
                    $stat['ro_unavailable'] = 1;
                    break 2;
                }
            }
        } while ($rows->count() === $limit);

        return $stat;
    }
}
