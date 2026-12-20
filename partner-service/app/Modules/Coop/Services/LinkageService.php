<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use Illuminate\Support\Facades\DB;

/**
 * 与其他模块的联动：伙伴冻结 / 退出 / 清退对合作的影响（A/E/F 调用或经事件触发）、企业合作偏好、文件访问判定（给 A 的文件代理）。
 */
final class LinkageService
{
    public function __construct(private PartnerPort $partners)
    {
    }

    public function freezeSubject(int $sid, string $reason): int
    {
        $n = 0;
        foreach (DB::table('pd_cooperations')->where('subject_id', $sid)->whereIn('status', ['accepted', 'disputed'])->pluck('id') as $id) {
            $n += app(CoopService::class)->freeze((int) $id, $reason, 'system') ? 1 : 0;
        }
        app(DirectoryService::class)->recompute($sid);

        return $n;
    }

    public function unfreezeSubject(int $sid): int
    {
        $n = 0;
        foreach (DB::table('pd_cooperations')->where('subject_id', $sid)->where('status', 'frozen')->pluck('id') as $id) {
            $n += app(CoopService::class)->unfreeze((int) $id, 'system') ? 1 : 0;
        }
        app(DirectoryService::class)->recompute($sid);

        return $n;
    }

    /** 伙伴已退出 / 被清退：所有非终态合作结束（待答复的撤回），邀约与领取作废 */
    public function endSubject(int $sid, string $reasonCode): int
    {
        $n = 0;
        foreach (DB::table('pd_cooperations')->where('subject_id', $sid)->whereNotNull('active_key')->pluck('id') as $id) {
            $n += app(CoopService::class)->systemClose((int) $id, $reasonCode) ? 1 : 0;
        }
        $this->closeOutreach($sid, $reasonCode);
        app(DirectoryService::class)->recompute($sid);

        return $n;
    }

    private function closeOutreach(int $sid, string $reason): void
    {
        foreach (DB::table('pd_outreaches')->where('subject_id', $sid)->whereIn('status', ['pending', 'intent'])->get() as $o) {
            DB::table('pd_outreaches')->where('id', $o->id)->update(['status' => 'closed', 'updated_at' => now()]);
            app(ChatService::class)->setStatus((int) $o->conversation_id, 'readonly');
        }
        foreach (DB::table('pd_lead_claims')->where('subject_id', $sid)->whereIn('status', ['claimed', 'followed', 'intent'])->pluck('id') as $cid) {
            app(PoolService::class)->releaseClaim((int) $cid, $reason);
        }
        DB::table('pd_nc_assignments')->where('subject_id', $sid)->whereIn('status', ['assigned', 'contacted'])
            ->update(['status' => 'recalled', 'ended_at' => now(), 'end_reason' => $reason, 'updated_at' => now()]);
    }

    /**
     * 退出申请（membership.exit_requested）的合作类义务（P1 §6 退出：在途合作 → 通知到相关企业，标记「伙伴已退出」→ 通知发出即结清）：
     * 撤回待答复的申请、作废邀约与线索、通知每个合作中的企业，然后回报义务已结清。
     */
    public function exitRequested(int $membershipId, ?int $sid): array
    {
        if (! $sid) {
            return ['settled' => false];
        }
        // 先向 A 登记合作类义务（A 的身份此时是 EXITING；幂等），处理完再按 ref 回报结清，A 在全部义务结清后转 EXITED
        $lc = $this->lifecycle();
        if ($lc !== null) {
            try {
                $lc->registerObligation($membershipId, 'COLLAB', 'coop', 'P3', '在途合作通知相关企业');
            } catch (\Throwable $e) {
                report($e);
            }
        }
        // 只有一个身份退出、其他身份仍可接合作时，不动合作（义务直接结清）
        $notified = 0;
        if (! $this->hasOtherCollabMembership($sid, $membershipId)) {
            foreach (DB::table('pd_cooperations')->where('subject_id', $sid)->whereIn('status', ['pending', 'need_info'])->pluck('id') as $id) {
                app(CoopService::class)->systemClose((int) $id, 'partner_exiting');
            }
            $this->closeOutreach($sid, 'partner_exiting');
            foreach (DB::table('pd_cooperations')->where('subject_id', $sid)->whereIn('status', CoopService::LIVE)->get() as $c) {
                app(CoopService::class)->log((int) $c->id, 'partner_exiting', $c->status, $c->status, 'system', null, ['membership_id' => $membershipId]);
                Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.partner_exiting',
                    ['cooperation_id' => (int) $c->id, 'partner_name' => app(CoopService::class)->partnerName($sid)], ['inbox', 'email']);
                $notified++;
            }
        }
        app(DirectoryService::class)->recompute($sid);
        Bus::emit('coop.obligation_settled', 'coop.obligation_settled:'.$membershipId, $sid, null, null, 'membership', $membershipId,
            ['membership_id' => $membershipId, 'kind' => 'COLLAB', 'notified_companies' => $notified]);
        if ($lc !== null) {
            try {
                $lc->resolveObligationByRef($membershipId, 'COLLAB', 'coop', '已通知 '.$notified.' 家合作中企业');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['settled' => true, 'notified' => $notified];
    }

    /** 同一主体是否还有别的在用身份能接合作（某个身份退出 / 到期时，不连带结束合作） */
    public function hasOtherCollabMembership(int $sid, ?int $exceptMembershipId): bool
    {
        return collect($this->partners->memberships($sid))->contains(fn ($m) => (int) $m['id'] !== (int) $exceptMembershipId
            && in_array($m['status'], ['ACTIVE', 'GRACE'], true)
            && in_array('CAP_RECEIVE_COLLAB', (array) ($m['effective_capabilities'] ?? $m['capabilities'] ?? []), true));
    }

    /** A 的 PartnerLifecycle（义务登记 / 回报）；A 未交付或测试里没有时返回 null */
    private function lifecycle(): ?object
    {
        $cls = 'App\\Modules\\Core\\Services\\PartnerLifecycle';
        if (! class_exists($cls) || ! method_exists($cls, 'registerObligation') || ! method_exists($cls, 'resolveObligationByRef')) {
            return null;
        }
        try {
            return app($cls);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    // ───────────── 企业合作偏好 ─────────────

    public function prefs(int $companyId): array
    {
        $p = DB::table('pd_prefs')->where('company_id', $companyId)->first();

        return [
            'allow_outreach' => $p ? (bool) $p->allow_outreach : true,
            'in_pool' => $p ? (bool) $p->in_pool : false,
            'sms_notify' => $p ? (bool) $p->sms_notify : false,
            'allow_new_lead' => $p ? (bool) $p->allow_new_lead : true,
            'contact_email' => $p->contact_email ?? null,
            'contact_email_verified' => (bool) ($p->contact_email_verified_at ?? false),
            'industry_code' => $p->industry_code ?? null, 'region_code' => $p->region_code ?? null, 'size_band' => $p->size_band ?? null,
        ];
    }

    public function savePrefs(Ctx $ctx, array $d): array
    {
        $ctx->requireSuperAdmin();
        $old = DB::table('pd_prefs')->where('company_id', $ctx->companyId)->first();
        $email = array_key_exists('contact_email', $d) ? (trim((string) $d['contact_email']) ?: null) : ($old->contact_email ?? null);
        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw CoopException::invalid(['contact_email' => ['邮箱格式不对']]);
        }
        $row = [];
        foreach (['allow_outreach', 'in_pool', 'sms_notify', 'allow_new_lead'] as $k) {
            if (array_key_exists($k, $d)) {
                $row[$k] = (bool) $d[$k];
            }
        }
        foreach (['industry_code', 'region_code', 'size_band'] as $k) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $d[$k] !== null && $d[$k] !== '' ? mb_substr((string) $d[$k], 0, 64) : null;
            }
        }
        $row['contact_email'] = $email;
        if (! $old || $email !== $old->contact_email) {
            $row['contact_email_verified_at'] = null;
            $row['email_verify_token'] = null;
        }
        DB::table('pd_prefs')->updateOrInsert(['company_id' => $ctx->companyId], $row + ['updated_at' => now(), 'created_at' => $old->created_at ?? now()]);
        app(PoolService::class)->syncProfileLead($ctx->companyId);
        if (array_key_exists('allow_new_lead', $row) && ! $row['allow_new_lead']) {
            app(NewLeadService::class)->closeForCompany($ctx->companyId, 'company_opt_out');
        }
        if (array_key_exists('allow_outreach', $row) && ! $row['allow_outreach']) {
            // 关闭主动联系：还没表态的邀约作废（已表示有意向的不动）
            foreach (DB::table('pd_outreaches')->where('company_id', $ctx->companyId)->where('status', 'pending')->get() as $o) {
                DB::table('pd_outreaches')->where('id', $o->id)->update(['status' => 'declined', 'decided_at' => now(), 'updated_at' => now()]);
                app(ChatService::class)->setStatus((int) $o->conversation_id, 'readonly');
                app(PoolService::class)->releaseClaimOf($o, 'company_closed');
            }
        }

        return $this->prefs($ctx->companyId);
    }

    // ───────────── 文件访问（A 的文件代理回调） ─────────────

    /**
     * 判断某企业用户能否看某个文件、要不要加水印。A 的 /api/v1/partner/files/{id} 在校验归属时调用。
     *  - 平台管理员：可看原图；
     *  - 伙伴自己：自己主页各版本里的文件、自己参与的合作附件；
     *  - 企业：已上架伙伴当前通过版本里的 Logo / 资质 / 案例图（资质、案例加水印）；自己参与的合作附件、会话文件。
     *
     * @return array{allowed:bool, watermark:bool}
     */
    public function fileAccess(string $fileId, int $companyId, bool $platformAdmin): array
    {
        if ($platformAdmin) {
            return ['allowed' => true, 'watermark' => false];
        }
        $like = '%"'.str_replace(['%', '_', '"'], ['\\%', '\\_', ''], $fileId).'"%';
        $sub = $this->partners->subjectByCompany($companyId);
        if ($sub) {
            $own = DB::table('pd_profile_versions')->where('subject_id', $sub['id'])
                ->where(fn ($q) => $q->where('logo_file_id', $fileId)->orWhere('quals_json', 'like', $like)->orWhere('cases_json', 'like', $like))->exists();
            if ($own) {
                return ['allowed' => true, 'watermark' => false];
            }
        }
        // 名录公开文件
        $live = DB::table('pd_profiles')->join('pd_listings', 'pd_listings.subject_id', '=', 'pd_profiles.subject_id')
            ->join('pd_profile_versions', 'pd_profile_versions.id', '=', 'pd_profiles.live_version_id')->where('pd_listings.listed', true)
            ->where(fn ($q) => $q->where('pd_profile_versions.logo_file_id', $fileId)->orWhere('pd_profile_versions.quals_json', 'like', $like)->orWhere('pd_profile_versions.cases_json', 'like', $like))
            ->first(['pd_profile_versions.logo_file_id']);
        if ($live) {
            return ['allowed' => true, 'watermark' => $live->logo_file_id !== $fileId];
        }
        // 合作相关：需求单附件、合同、伙伴申请附件、会话文件 —— 只给合作双方
        $coopIds = DB::table('pd_cooperations')->where(fn ($q) => $q->where('company_id', $companyId)->orWhere('subject_id', $sub['id'] ?? 0))->pluck('id');
        if ($coopIds->isNotEmpty()) {
            $hit = DB::table('pd_contracts')->whereIn('cooperation_id', $coopIds)->where('file_ids_json', 'like', $like)->exists()
                || DB::table('pd_cooperations')->whereIn('id', $coopIds)->where('proposal_json', 'like', $like)->exists()
                || DB::table('pd_coop_demands')->join('pd_demands', 'pd_demands.id', '=', 'pd_coop_demands.demand_id')->whereIn('pd_coop_demands.cooperation_id', $coopIds)
                    ->where('pd_demands.attachment_file_ids_json', 'like', $like)->exists()
                || DB::table('pd_coop_events')->whereIn('cooperation_id', $coopIds)->where('payload_json', 'like', $like)->exists();
            if ($hit) {
                return ['allowed' => true, 'watermark' => false];
            }
        }
        $conv = DB::table('pd_messages')->join('pd_conversations', 'pd_conversations.id', '=', 'pd_messages.conversation_id')->where('pd_messages.file_id', $fileId)
            ->where(fn ($q) => $q->where('pd_conversations.company_id', $companyId)->orWhere('pd_conversations.subject_id', $sub['id'] ?? 0))->exists();
        if ($conv) {
            return ['allowed' => true, 'watermark' => false];
        }
        // 企业自己需求单的附件（还没发出也能看）
        if (DB::table('pd_demands')->where('company_id', $companyId)->where('attachment_file_ids_json', 'like', $like)->exists()) {
            return ['allowed' => true, 'watermark' => false];
        }

        return ['allowed' => false, 'watermark' => true];
    }
}
