<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\CoopFiles;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Mask;
use App\Modules\Coop\Support\Sensitive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 需求单与合作状态机（P3 §3）。
 *
 *   draft ─提交→ pending ─同意/企业确认→ accepted ─结束→ ended
 *                 │ ├─需补充信息→ need_info ─企业补充→ pending（重新给完整时限）
 *                 │ ├─拒绝→ rejected     ├─撤回→ withdrawn     └─超时/到期→ expired
 *   accepted ─争议→ disputed ─平台裁决→ accepted / ended
 *   accepted ─冻结→ frozen ─解冻→ accepted；frozen 30 天或清退→ ended
 *
 * 同一「企业 × 伙伴」同时只有一条非终态合作：active_key 唯一索引兜底（并发建单时第二条直接撞唯一约束）。
 * 时限只考核伙伴（企业发起时的答复）；伙伴发起的申请企业 7 天不确认就过期，不扣任何人分。
 */
final class CoopService
{
    public const TERMINAL = ['rejected', 'expired', 'withdrawn', 'ended'];

    public const LIVE = ['accepted', 'frozen', 'disputed'];

    /** 状态机：from => [action => to] */
    public const MACHINE = [
        'draft' => ['submit' => 'pending', 'delete' => null],
        'pending' => ['accept' => 'accepted', 'confirm' => 'accepted', 'reject' => 'rejected', 'decline' => 'rejected', 'need_info' => 'need_info', 'withdraw' => 'withdrawn', 'expire' => 'expired', 'partner_exit' => 'withdrawn'],
        'need_info' => ['supply' => 'pending', 'withdraw' => 'withdrawn', 'expire' => 'expired', 'partner_exit' => 'withdrawn'],
        'accepted' => ['end' => 'ended', 'dispute' => 'disputed', 'freeze' => 'frozen', 'partner_exit' => 'ended'],
        'disputed' => ['resolve_continue' => 'accepted', 'resolve_end' => 'ended', 'freeze' => 'frozen', 'partner_exit' => 'ended'],
        'frozen' => ['unfreeze' => null /* 回到冻结前状态 */, 'end' => 'ended', 'auto_end' => 'ended', 'partner_exit' => 'ended'],
    ];

    public function __construct(private PartnerPort $partners)
    {
    }

    // ───────────────────────── 企业发起 ─────────────────────────

    /**
     * 建需求单：定向（partner_subject_ids ≤ 3）或公开发布（进公海池）。submit=false 只存草稿。
     *
     * @param array<string, mixed> $d
     */
    public function createDemand(Ctx $ctx, array $d): array
    {
        $ctx->requireCompanyManage();
        $errors = [];
        $type = (string) ($d['type_code'] ?? '');
        if (! DB::table('pd_dicts')->where('kind', 'demand_type')->where('code', $type)->exists()) {
            $errors['type_code'][] = '请选择需求类型';
        }
        $budget = (string) ($d['budget_band'] ?? '');
        if ($budget === '' || ! DB::table('pd_dicts')->where('kind', 'price_band')->where('code', $budget)->exists()) {
            $errors['budget_band'][] = '请选择预算区间';
        }
        $desc = trim((string) ($d['description'] ?? ''));
        if (mb_strlen($desc) < 20 || mb_strlen($desc) > 2000) {
            $errors['description'][] = '描述 20–2000 字';
        }
        $files = array_values(array_map('strval', (array) ($d['attachment_file_ids'] ?? [])));
        if (count($files) > 5) {
            $errors['attachment_file_ids'][] = '附件最多 5 个';
        }
        $visibility = ($d['visibility'] ?? 'directed') === 'public' ? 'public' : 'directed';
        $targets = array_values(array_unique(array_map('intval', (array) ($d['partner_subject_ids'] ?? []))));
        $max = Cfg::int('max_partners_per_demand');
        if (count($targets) > $max) {
            $errors['partner_subject_ids'][] = "一张需求单最多同时发给 {$max} 家";
        }
        $submit = (bool) ($d['submit'] ?? true);
        if ($submit && $visibility === 'directed' && ! $targets) {
            $errors['partner_subject_ids'][] = '请选择服务商，或改为公开发布';
        }
        $email = isset($d['contact_email']) ? trim((string) $d['contact_email']) : null;
        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['contact_email'][] = '邮箱格式不对';
        }
        if ($errors) {
            throw CoopException::invalid($errors);
        }

        return DB::transaction(function () use ($ctx, $d, $type, $budget, $desc, $files, $visibility, $targets, $submit, $email) {
            $poolDays = max(1, min(90, (int) ($d['pool_days'] ?? Cfg::int('public_demand_days'))));
            $demandId = DB::table('pd_demands')->insertGetId([
                'company_id' => $ctx->companyId, 'creator_user_id' => $ctx->userId, 'type_code' => $type,
                'title' => isset($d['title']) ? mb_substr((string) $d['title'], 0, 100) : null,
                'related_ref_json' => Bus::json(array_slice((array) ($d['related_refs'] ?? []), 0, 10)),
                'budget_band' => $budget, 'expect_start' => $d['expect_start'] ?? null, 'expect_end' => $d['expect_end'] ?? null,
                'description' => $desc, 'attachment_file_ids_json' => Bus::json($files),
                'contact_name' => isset($d['contact_name']) ? mb_substr((string) $d['contact_name'], 0, 64) : null,
                'contact_mobile' => isset($d['contact_mobile']) ? mb_substr((string) $d['contact_mobile'], 0, 32) : null,
                'share_contact_on_accept' => (bool) ($d['share_contact_on_accept'] ?? true),
                'contact_email' => $email ?: null,
                'visibility' => $visibility,
                'pool_expire_at' => $visibility === 'public' ? Clock::now()->addDays($poolDays) : null,
                'status' => $submit ? 'open' : 'draft',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $created = [];
            if ($submit) {
                $created = $this->dispatchDemand($ctx, $demandId, $targets);
                if ($visibility === 'public') {
                    app(PoolService::class)->publishDemand($demandId);
                }
            }
            // 需求描述里有联系方式：提示但不拦（企业自己的联系方式由企业决定，P3 §2.5）
            return ['demand_id' => $demandId, 'cooperations' => $created, 'contact_hint' => Sensitive::hasContact($desc)];
        });
    }

    /** 提交草稿需求单 */
    public function submitDemand(Ctx $ctx, int $demandId, array $targets): array
    {
        $ctx->requireCompanyManage();

        return DB::transaction(function () use ($ctx, $demandId, $targets) {
            $dm = DB::table('pd_demands')->where('id', $demandId)->where('company_id', $ctx->companyId)->lockForUpdate()->first();
            if (! $dm) {
                throw CoopException::notFound();
            }
            if ($dm->status !== 'draft') {
                throw CoopException::state($dm->status, ['draft']);
            }
            $targets = array_values(array_unique(array_map('intval', $targets)));
            if (count($targets) > Cfg::int('max_partners_per_demand')) {
                throw CoopException::invalid(['partner_subject_ids' => ['一张需求单最多同时发给 '.Cfg::int('max_partners_per_demand').' 家']]);
            }
            if (! $targets && $dm->visibility !== 'public') {
                throw CoopException::invalid(['partner_subject_ids' => ['请选择服务商']]);
            }
            DB::table('pd_demands')->where('id', $demandId)->update(['status' => 'open', 'updated_at' => now()]);
            $created = $this->dispatchDemand($ctx, $demandId, $targets);
            if ($dm->visibility === 'public') {
                app(PoolService::class)->publishDemand($demandId);
            }

            return ['demand_id' => $demandId, 'cooperations' => $created];
        });
    }

    /** 给每家生成一条待答复的合作（各自计时）；已有非终态合作的改为追加需求单 */
    private function dispatchDemand(Ctx $ctx, int $demandId, array $targets): array
    {
        if (! $targets) {
            return [];
        }
        // 锁企业偏好行：同一企业并发发起时串行，保证「同时待答复 ≤ 10」
        $this->lockCompany($ctx->companyId);
        $pending = DB::table('pd_cooperations')->where('company_id', $ctx->companyId)->where('initiator_side', 'company')
            ->whereIn('status', ['pending', 'need_info'])->count();
        $out = [];
        $newCount = 0;
        foreach ($targets as $sid) {
            $existing = DB::table('pd_cooperations')->where('company_id', $ctx->companyId)->where('subject_id', $sid)->whereNotNull('active_key')->first();
            if ($existing) {
                if (in_array($existing->status, ['frozen'], true)) {
                    throw CoopException::rule('COOP_FROZEN', '与该服务商的合作已冻结，暂不能追加需求', ['subject_id' => $sid]);
                }
                DB::table('pd_coop_demands')->insertOrIgnore(['cooperation_id' => $existing->id, 'demand_id' => $demandId, 'created_at' => now()]);
                $this->log((int) $existing->id, 'demand_added', $existing->status, $existing->status, 'company', $ctx->userId, ['demand_id' => $demandId]);
                CoopFiles::share(Bus::arr(DB::table('pd_demands')->where('id', $demandId)->value('attachment_file_ids_json')), $ctx->companyId, CoopFiles::partnerCompany($sid), 'coop_demand', $demandId, $sid, $ctx->userId);
                $out[] = ['subject_id' => $sid, 'cooperation_id' => (int) $existing->id, 'appended' => true];

                continue;
            }
            $this->assertCanRequest($ctx->companyId, $sid);
            if ($pending + $newCount >= Cfg::int('max_pending_per_company')) {
                throw CoopException::quota('max_pending_per_company', '同时待答复的合作申请', Cfg::int('max_pending_per_company'), $pending + $newCount);
            }
            $mid = $this->partners->pickMembership($sid, 'CAP_RECEIVE_COLLAB');
            if (! $mid || ! $this->partners->can($mid, 'CAP_RECEIVE_COLLAB')) {
                throw CoopException::rule('PARTNER_NOT_RECEIVING', '该服务商当前不接收合作申请', ['subject_id' => $sid]);
            }
            $role = collect($this->partners->memberships($sid))->firstWhere('id', $mid)['role_type_code'] ?? null;
            $hours = $this->slaHours($sid, $role);
            $now = Clock::now();
            $due = Clock::addSeconds($now, $hours * 3600, (bool) Cfg::get('sla_skip_weekend'));
            $id = DB::table('pd_cooperations')->insertGetId([
                'company_id' => $ctx->companyId, 'subject_id' => $sid, 'membership_id' => $mid, 'role_code' => $role,
                'origin' => 'company', 'initiator_side' => 'company', 'status' => 'pending', 'active_key' => $ctx->companyId.':'.$sid,
                'sla_hours' => $hours, 'sla_started_at' => $now, 'sla_due_at' => $due,
                'created_by' => $ctx->userId, 'company_user_id' => $ctx->userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $newCount++;
            DB::table('pd_coop_demands')->insert(['cooperation_id' => $id, 'demand_id' => $demandId, 'created_at' => now()]);
            $this->log($id, 'submitted', 'draft', 'pending', 'company', $ctx->userId, ['demand_id' => $demandId, 'sla_due_at' => Clock::fmt($due)]);
            app(ChatService::class)->openFor('cooperation', $id, $ctx->companyId, $sid, $ctx->userId, null, 'open');
            Bus::emit('coop.requested', 'coop.requested:'.$id, $sid, $role, $ctx->companyId, 'cooperation', $id,
                ['request_id' => $id, 'initiator' => 'ENTERPRISE', 'source' => 'DIRECTORY', 'sla_due_at' => $due->toIso8601String(), 'sla_minutes' => $hours * 60]);
            $dm = DB::table('pd_demands')->find($demandId);
            CoopFiles::share(Bus::arr($dm->attachment_file_ids_json), $ctx->companyId, CoopFiles::partnerCompany($sid), 'coop_demand', $demandId, $sid, $ctx->userId);
            // 用户主动发起的短信计发起企业的 sms（裁定 3.9）
            Bus::toPartner($sid, null, 'coop.request_received', ['cooperation_id' => $id, 'company_name' => $this->companyName($ctx->companyId),
                'demand_type' => $dm->type_code, 'budget_band' => $dm->budget_band, 'due_at' => Clock::fmt($due), 'bill_company_id' => $ctx->companyId], ['inbox', 'email', 'sms']);
            $this->todoPartner($sid, 'coop.respond', '有新的合作申请待答复', $id, $due);
            $out[] = ['subject_id' => $sid, 'cooperation_id' => $id, 'appended' => false, 'sla_due_at' => Clock::fmt($due)];
        }

        return $out;
    }

    /** 企业 → 伙伴发起前的规则：在名录、没拉黑、冷却期 */
    private function assertCanRequest(int $companyId, int $sid): void
    {
        $l = DB::table('pd_listings')->where('subject_id', $sid)->first();
        if (! $l || ! $l->listed) {
            throw CoopException::rule('PARTNER_NOT_LISTED', '该服务商当前不在名录中', ['subject_id' => $sid]);
        }
        if ((int) $l->company_id === $companyId) {
            throw CoopException::rule('SELF', '不能向自己发起合作');
        }
        if (DB::table('pd_blocks')->where('company_id', $companyId)->where('subject_id', $sid)->exists()) {
            throw CoopException::rule('BLOCKED', '你与该服务商之间存在拉黑关系，不能发起合作', ['subject_id' => $sid]);
        }
        $days = Cfg::int('coop_reject_cooldown_days');
        $last = DB::table('pd_cooperations')->where('company_id', $companyId)->where('subject_id', $sid)->where('status', 'rejected')
            ->where('initiator_side', 'company')->where('updated_at', '>=', Clock::now()->subDays($days))->orderByDesc('updated_at')->first();
        if ($last) {
            $until = Clock::parse((string) $last->updated_at)->addDays($days);
            throw CoopException::rule('COOLDOWN', '该服务商拒绝过你的申请，'.$until->format('Y-m-d').' 后才能再次发起', ['subject_id' => $sid, 'until' => $until->format('Y-m-d H:i:s')]);
        }
    }

    public function slaHours(int $sid, ?string $role): int
    {
        $ov = $this->partners->entitlement($sid, 'p_collab_response_hours');
        if (is_numeric($ov) && (int) $ov > 0) {
            return (int) $ov;
        }
        $byRole = (array) Cfg::get('sla_hours_by_role');
        if ($role && isset($byRole[$role]) && (int) $byRole[$role] > 0) {
            return (int) $byRole[$role];
        }

        return max(1, Cfg::int('sla_hours_default'));
    }

    // ───────────────────────── 状态迁移 ─────────────────────────

    /** 锁行 + 检查状态机，返回合作行 */
    private function lockFor(int $id, string $action): object
    {
        $c = DB::table('pd_cooperations')->where('id', $id)->lockForUpdate()->first();
        if (! $c) {
            throw CoopException::notFound();
        }
        $allowed = array_keys(self::MACHINE[$c->status] ?? []);
        if (! in_array($action, $allowed, true)) {
            $who = array_keys(array_filter(self::MACHINE, fn ($acts) => array_key_exists($action, $acts)));
            throw CoopException::state($c->status, $who);
        }

        return $c;
    }

    private function move(object $c, string $to, array $extra, string $event, string $side, ?int $userId, array $payload = []): void
    {
        $upd = $extra + ['status' => $to, 'version' => (int) $c->version + 1, 'updated_at' => now()];
        if (in_array($to, self::TERMINAL, true)) {
            $upd['active_key'] = null;
        }
        // 乐观版本号：并发两边同时操作时第二个更新 0 行 → 冲突
        $n = DB::table('pd_cooperations')->where('id', $c->id)->where('version', $c->version)->update($upd);
        if ($n !== 1) {
            throw CoopException::state($c->status, [], '合作状态刚刚被更新，请刷新后重试');
        }
        $this->log((int) $c->id, $event, $c->status, $to, $side, $userId, $payload);
        app(ChatService::class)->syncWithCooperation((int) $c->id, $to);
    }

    /** 伙伴答复企业发起的申请：accept / reject / need_info */
    public function partnerRespond(Ctx $ctx, int $id, string $action, array $d): array
    {
        $sid = $ctx->requirePartnerCoop();
        if (! in_array($action, ['accept', 'reject', 'need_info'], true)) {
            throw CoopException::invalid(['action' => ['不支持的操作']]);
        }

        return DB::transaction(function () use ($ctx, $sid, $id, $action, $d) {
            $c = $this->lockFor($id, $action);
            if ((int) $c->subject_id !== $sid) {
                throw CoopException::notFound();
            }
            if ($c->initiator_side !== 'company') {
                throw CoopException::state($c->status, [], '这是你方发起的申请，需等企业确认');
            }
            if ($action === 'accept' && ! $this->partners->can((int) $c->membership_id, 'CAP_RECEIVE_COLLAB')) {
                throw CoopException::capability('CAP_RECEIVE_COLLAB', (int) $c->membership_id);
            }
            $now = Clock::now();
            $first = $c->responded_at === null;
            $extra = ['responded_at' => $c->responded_at ?? $now];
            $payload = [];
            if ($action === 'reject') {
                $code = (string) ($d['reason_code'] ?? '');
                if (! DB::table('pd_dicts')->where('kind', 'reject_reason')->where('code', $code)->exists()) {
                    throw CoopException::invalid(['reason_code' => ['请选择拒绝原因']]);
                }
                $extra += ['reason_code' => $code, 'reason_text' => mb_substr((string) ($d['reason_text'] ?? ''), 0, 500)];
                $payload = ['reason_code' => $code];
            } elseif ($action === 'need_info') {
                $q = trim((string) ($d['question'] ?? ''));
                if ($q === '') {
                    throw CoopException::invalid(['question' => ['请写明需要企业补充的问题']]);
                }
                Sensitive::assertClean(['question' => $q]);
                // 计时暂停：清掉时限，给企业 7 天补充
                $extra += ['need_info_question' => mb_substr($q, 0, 1000), 'sla_due_at' => null, 'expire_at' => $now->addDays(Cfg::int('need_info_days'))];
                $payload = ['question' => $q];
            } else {
                $extra += ['accepted_at' => $now, 'sla_due_at' => null, 'expire_at' => null];
            }
            $to = self::MACHINE[$c->status][$action];
            $this->move($c, $to, $extra, $action === 'accept' ? 'accepted' : ($action === 'reject' ? 'rejected' : 'need_info'), 'partner', $ctx->userId, $payload);

            $withinSla = $c->sla_due_at === null || $now <= Clock::parse((string) $c->sla_due_at);
            $skip = (bool) Cfg::get('sla_skip_weekend');
            $respMin = $c->sla_started_at ? intdiv(Clock::workSecondsBetween(Clock::parse((string) $c->sla_started_at), $now, $skip), 60) : null;
            $result = ['accept' => 'ACCEPT', 'reject' => 'REJECT', 'need_info' => 'TALK'][$action];
            Bus::emit('coop.responded', 'coop.responded:'.$id.':'.$c->version, $sid, $c->role_code, (int) $c->company_id, 'cooperation', $id, [
                'request_id' => $id, 'result' => $result, 'response' => strtolower($result), 'responded_at' => $now->toIso8601String(),
                'within_sla' => $withinSla, 'response_minutes' => $respMin, 'sla_minutes' => (int) $c->sla_hours * 60, 'first_response' => $first,
            ]);
            if ($action === 'reject') {
                Bus::emit('coop.rejected', 'coop.rejected:'.$id, $sid, $c->role_code, (int) $c->company_id, 'cooperation', $id, ['reason_code' => $payload['reason_code']]);
            }
            if ($action === 'accept') {
                $this->onAccepted($c);
            }
            app(NotifyPort::class)->resolveTodo('coop:respond:'.$id);
            $evt = ['accept' => 'coop.accepted', 'reject' => 'coop.rejected', 'need_info' => 'coop.need_info'][$action];
            Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, $evt,
                ['cooperation_id' => $id, 'partner_name' => $this->partnerName((int) $c->subject_id)] + $payload, ['inbox', 'email'], $this->demandEmail($id));

            return $this->detailFor('partner', $sid, $id);
        });
    }

    /** 企业补充信息 → 回到待答复，伙伴重新获得完整时限（P3 Q14） */
    public function companySupply(Ctx $ctx, int $id, array $d): array
    {
        $ctx->requireCompanyManage();

        return DB::transaction(function () use ($ctx, $id, $d) {
            $c = $this->lockFor($id, 'supply');
            $this->assertCompany($c, $ctx);
            $text = trim((string) ($d['content'] ?? ''));
            if ($text === '') {
                throw CoopException::invalid(['content' => ['请填写补充内容']]);
            }
            $now = Clock::now();
            $due = Clock::addSeconds($now, (int) $c->sla_hours * 3600, (bool) Cfg::get('sla_skip_weekend'));
            $this->move($c, 'pending', ['sla_started_at' => $now, 'sla_due_at' => $due, 'expire_at' => null, 'overdue_at' => null, 'reminded_half_at' => null, 'reminded_2h_at' => null],
                'info_supplied', 'company', $ctx->userId, ['content' => mb_substr($text, 0, 2000), 'file_ids' => array_slice((array) ($d['file_ids'] ?? []), 0, 5)]);
            CoopFiles::share(array_slice((array) ($d['file_ids'] ?? []), 0, 5), $ctx->companyId, CoopFiles::partnerCompany((int) $c->subject_id), 'cooperation', $id, (int) $c->subject_id, $ctx->userId);
            Bus::toPartner((int) $c->subject_id, null, 'coop.info_supplied', ['cooperation_id' => $id, 'due_at' => Clock::fmt($due)], ['inbox', 'email']);
            $this->todoPartner((int) $c->subject_id, 'coop.respond', '企业已补充信息，请答复', $id, $due);

            return $this->detailFor('company', $ctx->companyId, $id);
        });
    }

    /** 企业确认 / 拒绝伙伴发起的合作申请 */
    public function companyDecide(Ctx $ctx, int $id, bool $confirm, array $d): array
    {
        $ctx->requireCompanyManage();

        return DB::transaction(function () use ($ctx, $id, $confirm, $d) {
            $c = $this->lockFor($id, $confirm ? 'confirm' : 'decline');
            $this->assertCompany($c, $ctx);
            if ($c->initiator_side !== 'partner') {
                throw CoopException::state($c->status, [], '这是你发起的申请，需等服务商答复');
            }
            if ($confirm) {
                $this->move($c, 'accepted', ['accepted_at' => now(), 'expire_at' => null, 'company_user_id' => $c->company_user_id ?? $ctx->userId], 'confirmed', 'company', $ctx->userId);
                $this->onAccepted($c);
            } else {
                $this->move($c, 'rejected', ['expire_at' => null, 'reason_code' => 'company_declined', 'reason_text' => mb_substr((string) ($d['reason_text'] ?? ''), 0, 500)], 'declined', 'company', $ctx->userId);
                app(PoolService::class)->onCooperationClosed($c);
            }
            app(NotifyPort::class)->resolveTodo('coop:confirm:'.$id);
            Bus::toPartner((int) $c->subject_id, null, $confirm ? 'coop.confirmed' : 'coop.declined', ['cooperation_id' => $id, 'company_name' => $this->companyName((int) $c->company_id)], ['inbox', 'email']);

            return $this->detailFor('company', $ctx->companyId, $id);
        });
    }

    /** 撤回：只有发起方，在待答复 / 待补充时 */
    public function withdraw(Ctx $ctx, string $side, int $id): array
    {
        $side === 'company' ? $ctx->requireCompanyManage() : $ctx->requirePartnerCoop();

        return DB::transaction(function () use ($ctx, $side, $id) {
            $c = $this->lockFor($id, 'withdraw');
            $side === 'company' ? $this->assertCompany($c, $ctx) : $this->assertPartner($c, $ctx);
            if ($c->initiator_side !== $side) {
                throw CoopException::state($c->status, [], '只有发起方可以撤回');
            }
            $this->move($c, 'withdrawn', ['expire_at' => null, 'sla_due_at' => null], 'withdrawn', $side, $ctx->userId);
            app(NotifyPort::class)->resolveTodo('coop:respond:'.$id);
            app(NotifyPort::class)->resolveTodo('coop:confirm:'.$id);
            app(PoolService::class)->onCooperationClosed($c);

            return $this->detailFor($side, $side === 'company' ? $ctx->companyId : (int) $c->subject_id, $id);
        });
    }

    /** 结束合作（任一方，必选原因）。结束前通知委托模块收回授权（F 订阅 coop.ending，失败会抛异常阻止结束） */
    public function end(Ctx $ctx, string $side, int $id, array $d): array
    {
        $side === 'company' ? $ctx->requireCompanyManage() : $ctx->requirePartnerCoop();
        $code = (string) ($d['reason_code'] ?? '');
        if (! DB::table('pd_dicts')->where('kind', 'end_reason')->where('code', $code)->exists()) {
            throw CoopException::invalid(['reason_code' => ['请选择结束原因']]);
        }

        return DB::transaction(function () use ($ctx, $side, $id, $d, $code) {
            $c = $this->lockFor($id, 'end');
            $side === 'company' ? $this->assertCompany($c, $ctx) : $this->assertPartner($c, $ctx);
            if ($c->status === 'frozen' && $side !== 'company') {
                throw CoopException::state('frozen', [], '合作已冻结，只有企业可以直接结束');
            }
            $this->finish($c, $code, mb_substr((string) ($d['reason_text'] ?? ''), 0, 500), $side, $ctx->userId, (bool) ($d['allow_case'] ?? false));

            return $this->detailFor($side, $side === 'company' ? $ctx->companyId : (int) $c->subject_id, $id);
        });
    }

    /** 结束（含系统结束）：发 coop.ending 让委托模块先收回授权，再落状态 */
    private function finish(object $c, string $code, string $text, string $side, ?int $userId, bool $allowCase = false, string $action = 'end'): void
    {
        Bus::emit('coop.ending', 'coop.ending:'.$c->id.':'.$c->version, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', (int) $c->id, ['reason_code' => $code]);
        $now = Clock::now();
        $this->move($c, 'ended', ['ended_at' => $now, 'ended_by_side' => $side, 'reason_code' => $code, 'reason_text' => $text, 'expire_at' => null], 'ended', $side, $userId,
            ['reason_code' => $code, 'allow_case' => $allowCase]);
        $days = $c->accepted_at ? (int) Clock::parse((string) $c->accepted_at)->diffInDays($now) : 0;
        Bus::emit('coop.ended', 'coop.ended:'.$c->id, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', (int) $c->id, [
            'coop_id' => (int) $c->id, 'start_at' => $c->accepted_at ? Clock::parse((string) $c->accepted_at)->toIso8601String() : null, 'end_at' => $now->toIso8601String(),
            'initiator' => $c->initiator_side === 'company' ? 'ENTERPRISE' : 'PARTNER', 'reason' => $code, 'reason_code' => $code, 'ended_by_side' => $side, 'duration_days' => $days,
        ]);
        Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.ended', ['cooperation_id' => (int) $c->id, 'reason_code' => $code, 'partner_name' => $this->partnerName((int) $c->subject_id)], ['inbox', 'email']);
        Bus::toPartner((int) $c->subject_id, null, 'coop.ended', ['cooperation_id' => (int) $c->id, 'reason_code' => $code], ['inbox', 'email']);
        app(DirectoryService::class)->recompute((int) $c->subject_id);
    }

    public function dispute(Ctx $ctx, string $side, int $id, array $d): array
    {
        $side === 'company' ? $ctx->requireCompanyManage() : $ctx->requirePartnerCoop();
        $desc = trim((string) ($d['description'] ?? ''));
        if ($desc === '' || empty($d['type'])) {
            throw CoopException::invalid(['description' => ['请选择争议类型并描述']]);
        }

        return DB::transaction(function () use ($ctx, $side, $id, $d, $desc) {
            $c = $this->lockFor($id, 'dispute');
            $side === 'company' ? $this->assertCompany($c, $ctx) : $this->assertPartner($c, $ctx);
            $this->move($c, 'disputed', [], 'disputed', $side, $ctx->userId, ['type' => (string) $d['type'], 'description' => mb_substr($desc, 0, 2000), 'file_ids' => array_slice((array) ($d['file_ids'] ?? []), 0, 9)]);
            Bus::emit('coop.disputed', 'coop.disputed:'.$id.':'.$c->version, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id, ['by_side' => $side, 'type' => (string) $d['type']]);
            foreach (config('coop.platform_company_ids') as $pc) {
                app(NotifyPort::class)->todo('coop.dispute', (int) $pc, null, '合作争议待处理', config('coop.links.admin_coop').'?id='.$id, Clock::now()->addDays(Cfg::int('disputed_sla_days'))->format('Y-m-d H:i:s'), 'coop:dispute:'.$id);
            }
            $side === 'company'
                ? Bus::toPartner((int) $c->subject_id, null, 'coop.disputed', ['cooperation_id' => $id], ['inbox', 'email'])
                : Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.disputed', ['cooperation_id' => $id], ['inbox', 'email']);

            return $this->detailFor($side, $side === 'company' ? $ctx->companyId : (int) $c->subject_id, $id);
        });
    }

    /** 平台裁决争议：result = partner_fault | company_fault | no_fault；continue = 继续合作，否则结束 */
    public function resolveDispute(int $id, string $result, bool $continue, string $note, int $adminId): array
    {
        if (! in_array($result, ['partner_fault', 'company_fault', 'no_fault'], true)) {
            throw CoopException::invalid(['result' => ['裁决结果不对']]);
        }

        return DB::transaction(function () use ($id, $result, $continue, $note, $adminId) {
            $c = $this->lockFor($id, $continue ? 'resolve_continue' : 'resolve_end');
            if ($continue) {
                $this->move($c, 'accepted', [], 'dispute_resolved', 'platform', $adminId, ['result' => $result, 'note' => $note, 'continue' => true]);
            } else {
                $c->status = 'disputed';
                $this->finish($c, 'dispute_ruling', $note, 'platform', $adminId, false, 'resolve_end');
            }
            Bus::emit('coop.dispute_resolved', 'coop.dispute_resolved:'.$id.':'.$c->version, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id, ['result' => $result, 'continue' => $continue]);
            app(NotifyPort::class)->resolveTodo('coop:dispute:'.$id);
            Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.dispute_resolved', ['cooperation_id' => $id, 'result' => $result], ['inbox', 'email']);
            Bus::toPartner((int) $c->subject_id, null, 'coop.dispute_resolved', ['cooperation_id' => $id, 'result' => $result], ['inbox', 'email']);

            return ['id' => $id, 'status' => $continue ? 'accepted' : 'ended'];
        });
    }

    /** 冻结（平台风控 / 伙伴被冻结，供 A/E/F 调用）。只冻 accepted / disputed */
    public function freeze(int $id, string $reason, string $side = 'platform', ?int $userId = null): bool
    {
        return DB::transaction(function () use ($id, $reason, $side, $userId) {
            $c = DB::table('pd_cooperations')->where('id', $id)->lockForUpdate()->first();
            if (! $c || ! isset(self::MACHINE[$c->status]['freeze'])) {
                return false;
            }
            $this->move($c, 'frozen', ['frozen_at' => now(), 'pre_freeze_status' => $c->status], 'frozen', $side, $userId, ['reason' => $reason]);
            Bus::emit('coop.frozen', 'coop.frozen:'.$id.':'.$c->version, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id, ['reason' => $reason]);
            Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.frozen', ['cooperation_id' => $id, 'reason' => $reason], ['inbox', 'email']);
            Bus::toPartner((int) $c->subject_id, null, 'coop.frozen', ['cooperation_id' => $id, 'reason' => $reason], ['inbox', 'email']);

            return true;
        });
    }

    public function unfreeze(int $id, string $side = 'platform', ?int $userId = null): bool
    {
        return DB::transaction(function () use ($id, $side, $userId) {
            $c = DB::table('pd_cooperations')->where('id', $id)->lockForUpdate()->first();
            if (! $c || $c->status !== 'frozen') {
                return false;
            }
            $this->move($c, $c->pre_freeze_status ?: 'accepted', ['frozen_at' => null, 'pre_freeze_status' => null], 'unfrozen', $side, $userId);
            Bus::emit('coop.unfrozen', 'coop.unfrozen:'.$id.':'.$c->version, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id);

            return true;
        });
    }

    /** 系统结束（伙伴退出 / 清退 / 企业注销 / 冻结超 30 天）；待答复的改为撤回 */
    public function systemClose(int $id, string $reasonCode, string $action = 'partner_exit'): bool
    {
        return DB::transaction(function () use ($id, $reasonCode, $action) {
            $c = DB::table('pd_cooperations')->where('id', $id)->lockForUpdate()->first();
            if (! $c || ! isset(self::MACHINE[$c->status][$action])) {
                return false;
            }
            $to = self::MACHINE[$c->status][$action];
            if ($to === 'ended') {
                $this->finish($c, $reasonCode, '', 'system', null, false, $action);
            } else {
                $this->move($c, $to, ['reason_code' => $reasonCode, 'expire_at' => null, 'sla_due_at' => null], 'system_closed', 'system', null, ['reason_code' => $reasonCode]);
                app(NotifyPort::class)->resolveTodo('coop:respond:'.$id);
                Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.closed_by_system', ['cooperation_id' => $id, 'reason_code' => $reasonCode], ['inbox']);
            }

            return true;
        });
    }

    /** 合作成立后的联动：线索转化、需求单、通知 */
    private function onAccepted(object $c): void
    {
        $id = (int) $c->id;
        Bus::emit('coop.established', 'coop.established:'.$id, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id, [
            'coop_id' => $id, 'start_at' => Clock::now()->toIso8601String(), 'initiator' => $c->initiator_side === 'company' ? 'ENTERPRISE' : 'PARTNER',
            'origin' => $c->origin, 'reason' => null,
        ]);
        Bus::emit('coop.accepted', 'coop.accepted:'.$id, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id, ['origin' => $c->origin]);
        app(PoolService::class)->onCooperationAccepted($c);
        app(NewLeadService::class)->onCooperationAccepted((int) $c->company_id, (int) $c->subject_id);
        app(DirectoryService::class)->recompute((int) $c->subject_id);
    }

    // ───────────────────────── 合同 ─────────────────────────

    public function addContract(Ctx $ctx, string $side, int $id, array $d): array
    {
        $side === 'company' ? $ctx->requireCompanyManage() : $ctx->requirePartnerCoop();
        $c = DB::table('pd_cooperations')->find($id);
        if (! $c) {
            throw CoopException::notFound();
        }
        $side === 'company' ? $this->assertCompany($c, $ctx) : $this->assertPartner($c, $ctx);
        if ($c->status !== 'accepted') {
            throw CoopException::state($c->status, ['accepted']);
        }
        $files = array_values(array_map('strval', (array) ($d['file_ids'] ?? [])));
        if (! $files) {
            throw CoopException::invalid(['file_ids' => ['请上传合同附件']]);
        }
        if (DB::table('pd_contracts')->where('cooperation_id', $id)->count() >= 5) {
            throw CoopException::quota('contracts', '线下合同附件', 5, 5);
        }
        $cid = DB::table('pd_contracts')->insertGetId([
            'cooperation_id' => $id, 'uploader_side' => $side, 'uploader_user_id' => $ctx->userId, 'file_ids_json' => Bus::json(array_slice($files, 0, 5)),
            'signed_at' => $d['signed_at'] ?? null, 'amount_cents' => isset($d['amount_cents']) ? max(0, (int) $d['amount_cents']) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($id, 'contract_uploaded', $c->status, $c->status, $side, $ctx->userId, ['contract_id' => $cid]);
        // 合同附件给对方看（双方都能看到对方上传的合同）
        $partnerCompany = CoopFiles::partnerCompany((int) $c->subject_id);
        if ($side === 'company') {
            CoopFiles::share($files, (int) $c->company_id, $partnerCompany, 'coop_contract', $cid, (int) $c->subject_id, $ctx->userId);
        } else {
            CoopFiles::share($files, $partnerCompany, (int) $c->company_id, 'coop_contract', $cid, (int) $c->subject_id, $ctx->userId);
        }

        return ['id' => $cid];
    }

    public function confirmContract(Ctx $ctx, string $side, int $contractId): array
    {
        $k = DB::table('pd_contracts')->find($contractId);
        if (! $k) {
            throw CoopException::notFound();
        }
        $c = DB::table('pd_cooperations')->find($k->cooperation_id);
        $side === 'company' ? $this->assertCompany($c, $ctx) : $this->assertPartner($c, $ctx);
        if ($k->uploader_side === $side) {
            throw CoopException::state('own', [], '只能确认对方上传的合同');
        }
        DB::table('pd_contracts')->where('id', $contractId)->update(['confirmed_by_other_at' => now(), 'updated_at' => now()]);

        return ['id' => $contractId, 'confirmed' => true];
    }

    // ───────────────────────── 查询 ─────────────────────────

    public function listFor(string $side, int $ownerId, array $q): array
    {
        $qb = DB::table('pd_cooperations')->where($side === 'company' ? 'company_id' : 'subject_id', $ownerId);
        if (! empty($q['status'])) {
            $qb->whereIn('status', explode(',', (string) $q['status']));
        }
        if (! empty($q['initiator'])) {
            $qb->where('initiator_side', $q['initiator']);
        }
        $total = (clone $qb)->count();
        $page = max(1, (int) ($q['page'] ?? 1));
        $size = max(1, min(100, (int) ($q['page_size'] ?? 20)));
        $rows = $qb->orderByDesc('updated_at')->offset(($page - 1) * $size)->limit($size)->get();

        return ['items' => $rows->map(fn ($c) => $this->summary($c, $side))->all(), 'total' => $total, 'page' => $page, 'page_size' => $size];
    }

    public function summary(object $c, string $side): array
    {
        $demand = DB::table('pd_coop_demands')->join('pd_demands', 'pd_demands.id', '=', 'pd_coop_demands.demand_id')
            ->where('pd_coop_demands.cooperation_id', $c->id)->orderBy('pd_demands.id')->first(['pd_demands.type_code', 'pd_demands.budget_band', 'pd_demands.title']);
        $conv = DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', $c->id)->first(['id', 'company_last_read_id', 'partner_last_read_id', 'last_message_id']);

        return [
            'id' => (int) $c->id, 'status' => $c->status, 'origin' => $c->origin, 'initiator_side' => $c->initiator_side, 'role_code' => $c->role_code,
            'subject_id' => (int) $c->subject_id, 'partner_name' => $this->partnerName((int) $c->subject_id),
            'company_id' => $side === 'company' || $c->status !== 'draft' ? (int) $c->company_id : null,
            'company_name' => $side === 'partner' ? $this->companyName((int) $c->company_id) : null,
            'demand' => $demand ? (array) $demand : null,
            'sla_due_at' => $c->sla_due_at, 'expire_at' => $c->expire_at, 'overdue' => (bool) $c->overdue_at,
            'reason_code' => $c->reason_code, 'accepted_at' => $c->accepted_at, 'ended_at' => $c->ended_at, 'updated_at' => $c->updated_at,
            'conversation_id' => $conv->id ?? null,
            'unread' => $conv ? (int) ($conv->last_message_id ?? 0) > (int) ($side === 'company' ? $conv->company_last_read_id : $conv->partner_last_read_id) : false,
        ];
    }

    /**
     * 详情。伙伴看企业：企业全称、对接人姓名；手机 / 邮箱只在合作中且企业同意公开时显示，否则打码；
     * 合作结束 30 天后不再显示联系方式（P3 §3.5、R7）。伙伴看不到企业成员、业务数据、套餐与其他服务商。
     */
    public function detailFor(string $side, int $ownerId, int $id): array
    {
        $c = DB::table('pd_cooperations')->find($id);
        if (! $c || (int) ($side === 'company' ? $c->company_id : $c->subject_id) !== $ownerId) {
            throw CoopException::notFound();
        }
        $demands = DB::table('pd_coop_demands')->join('pd_demands', 'pd_demands.id', '=', 'pd_coop_demands.demand_id')
            ->where('pd_coop_demands.cooperation_id', $id)->orderBy('pd_demands.id')->get(['pd_demands.*']);
        $showContact = $side === 'company' || (in_array($c->status, self::LIVE, true))
            || ($c->status === 'ended' && $c->ended_at && Clock::parse((string) $c->ended_at)->addDays(30) > Clock::now());
        $showContact = $showContact && $c->accepted_at !== null;
        $fileUrl = fn ($f) => ['file_id' => $f, 'url' => config('coop.file_url').'/'.rawurlencode((string) $f)];

        $out = $this->summary($c, $side) + [
            'need_info_question' => $c->need_info_question,
            'reason_text' => $c->reason_text,
            'proposal' => Bus::arr($c->proposal_json),
            'responded_at' => $c->responded_at, 'frozen_at' => $c->frozen_at, 'ended_by_side' => $c->ended_by_side,
            'demands' => $demands->map(function ($d) use ($side, $showContact, $fileUrl) {
                $share = (bool) $d->share_contact_on_accept;
                $partnerSees = $side === 'partner';

                return [
                    'id' => (int) $d->id, 'type_code' => $d->type_code, 'title' => $d->title, 'budget_band' => $d->budget_band,
                    'expect_start' => $d->expect_start, 'expect_end' => $d->expect_end, 'description' => $d->description,
                    'related_refs' => Bus::arr($d->related_ref_json),
                    'attachments' => array_map($fileUrl, Bus::arr($d->attachment_file_ids_json)),
                    'contact_name' => $d->contact_name,
                    'contact_mobile' => ! $partnerSees ? $d->contact_mobile : ($showContact && $share ? $d->contact_mobile : Mask::mobile($d->contact_mobile)),
                    'contact_email' => ! $partnerSees ? $d->contact_email : ($showContact && $share ? $d->contact_email : Mask::email($d->contact_email)),
                    'share_contact_on_accept' => $share, 'visibility' => $d->visibility, 'created_at' => $d->created_at,
                ];
            })->all(),
            'timeline' => DB::table('pd_coop_events')->where('cooperation_id', $id)->orderBy('id')->get()
                ->map(fn ($e) => ['type' => $e->event_type, 'from' => $e->from_status, 'to' => $e->to_status, 'side' => $e->actor_side, 'at' => $e->created_at,
                    'payload' => array_intersect_key(Bus::arr($e->payload_json), array_flip(['reason_code', 'question', 'content', 'demand_id', 'result', 'type', 'description', 'sla_due_at', 'reason']))])->all(),
            'contracts' => DB::table('pd_contracts')->where('cooperation_id', $id)->orderBy('id')->get()
                ->map(fn ($k) => ['id' => (int) $k->id, 'uploader_side' => $k->uploader_side, 'files' => array_map($fileUrl, Bus::arr($k->file_ids_json)),
                    'signed_at' => $k->signed_at, 'amount_cents' => $k->amount_cents, 'confirmed' => (bool) $k->confirmed_by_other_at, 'created_at' => $k->created_at])->all(),
            'actions' => $this->actionsFor($c, $side),
        ];
        if ($side === 'company') {
            $l = DB::table('pd_listings')->where('subject_id', $c->subject_id)->first();
            $out['partner'] = $l ? app(DirectoryService::class)->card($l) : ['subject_id' => (int) $c->subject_id, 'name' => $this->partnerName((int) $c->subject_id)];
        } else {
            $pref = DB::table('pd_prefs')->where('company_id', $c->company_id)->first();
            $out['customer'] = [
                'company_id' => (int) $c->company_id, 'name' => $this->companyName((int) $c->company_id),
                'industry_code' => $pref->industry_code ?? null, 'region_code' => $pref->region_code ?? null,
                'contact_email' => $showContact && $pref && $pref->contact_email_verified_at ? $pref->contact_email : null,
            ];
        }

        return $out;
    }

    /** 当前一方能做的操作（前端按钮显示用；后端每个接口仍各自校验） */
    private function actionsFor(object $c, string $side): array
    {
        $acts = array_keys(self::MACHINE[$c->status] ?? []);
        $mine = [];
        foreach ($acts as $a) {
            $ok = match ($a) {
                'accept', 'reject', 'need_info' => $side === 'partner' && $c->initiator_side === 'company',
                'confirm', 'decline' => $side === 'company' && $c->initiator_side === 'partner',
                'supply' => $side === 'company',
                'withdraw' => $c->initiator_side === $side,
                'end' => $c->status !== 'frozen' || $side === 'company',
                'dispute' => true,
                default => false,
            };
            if ($ok) {
                $mine[] = $a;
            }
        }
        if ($c->status === 'accepted') {
            $mine[] = 'contract';
        }

        return $mine;
    }

    /** 内部：企业与伙伴是否有生效合作（F 发起委托前查） */
    public function relation(int $companyId, int $subjectId): array
    {
        $c = DB::table('pd_cooperations')->where('company_id', $companyId)->where('subject_id', $subjectId)->whereNotNull('active_key')->first();
        $active = $c && $c->status === 'accepted';

        return [
            'active' => $active, 'cooperation_id' => $c ? (int) $c->id : null, 'status' => $c->status ?? null,
            'membership_id' => $c && $c->membership_id ? (int) $c->membership_id : null, 'role_code' => $c->role_code ?? null,
            'accepted_at' => $c->accepted_at ?? null,
        ];
    }

    // ───────────────────────── 定时 ─────────────────────────

    /** 每分钟：提醒（剩 50% / 剩 2 小时）、超时（−2 事件）、到期关闭（−3 事件）、待补充 / 待确认过期、冻结满 30 天结束 */
    public function tick(): array
    {
        $now = Clock::now();
        $skip = (bool) Cfg::get('sla_skip_weekend');
        $n = ['half' => 0, '2h' => 0, 'overdue' => 0, 'expired' => 0, 'auto_end' => 0];
        $rows = DB::table('pd_cooperations')->where('status', 'pending')->where('initiator_side', 'company')->whereNotNull('sla_due_at')->limit(500)->get();
        foreach ($rows as $c) {
            $start = Clock::parse((string) $c->sla_started_at);
            $due = Clock::parse((string) $c->sla_due_at);
            $total = Clock::workSecondsBetween($start, $due, $skip);
            $left = Clock::workSecondsBetween($now, $due, $skip);
            if ($c->overdue_at === null && $now >= $due) {
                $this->markOverdue($c);
                $n['overdue']++;

                continue;
            }
            if ($c->reminded_half_at === null && $left <= $total / 2 && $left > 0) {
                DB::table('pd_cooperations')->where('id', $c->id)->update(['reminded_half_at' => now()]);
                Bus::toPartner((int) $c->subject_id, null, 'coop.response_reminder', ['cooperation_id' => (int) $c->id, 'due_at' => Clock::fmt($due), 'stage' => 'half'], ['inbox', 'email']);
                $n['half']++;
            }
            if ($c->reminded_2h_at === null && $left <= 7200 && $left > 0) {
                DB::table('pd_cooperations')->where('id', $c->id)->update(['reminded_2h_at' => now()]);
                // 系统时限提醒：平台出，不计企业额度（裁定 3.9）
                Bus::toPartner((int) $c->subject_id, null, 'coop.response_reminder', ['cooperation_id' => (int) $c->id, 'due_at' => Clock::fmt($due), 'stage' => '2h'], ['inbox', 'sms']);
                $n['2h']++;
            }
        }
        $exp = DB::table('pd_cooperations')->whereIn('status', ['pending', 'need_info'])->whereNotNull('expire_at')->where('expire_at', '<=', $now)->limit(500)->pluck('id');
        foreach ($exp as $id) {
            if ($this->expire((int) $id)) {
                $n['expired']++;
            }
        }
        $frozen = DB::table('pd_cooperations')->where('status', 'frozen')->where('frozen_at', '<=', $now->subDays(Cfg::int('frozen_auto_end_days')))->limit(200)->pluck('id');
        foreach ($frozen as $id) {
            if ($this->systemClose((int) $id, 'frozen_timeout', 'auto_end')) {
                $n['auto_end']++;
            }
        }

        return $n;
    }

    /** 超时：发 coop.response_overdue（E 扣 −2），不关单，再给 overdue_to_expire_hours 后到期关闭 */
    private function markOverdue(object $c): void
    {
        $ok = DB::table('pd_cooperations')->where('id', $c->id)->where('status', 'pending')->whereNull('overdue_at')
            ->update(['overdue_at' => now(), 'expire_at' => Clock::now()->addHours(Cfg::int('overdue_to_expire_hours'))]);
        if (! $ok) {
            return;
        }
        $this->log((int) $c->id, 'overdue', 'pending', 'pending', 'system', null, []);
        Bus::emit('coop.response_overdue', 'coop.response_overdue:'.$c->id.':'.$c->sla_due_at, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', (int) $c->id,
            ['request_id' => (int) $c->id, 'sla_due_at' => Clock::parse((string) $c->sla_due_at)->toIso8601String(), 'sla_minutes' => (int) $c->sla_hours * 60]);
        Bus::toPartner((int) $c->subject_id, null, 'coop.response_overdue', ['cooperation_id' => (int) $c->id], ['inbox']);
    }

    private function expire(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $c = DB::table('pd_cooperations')->where('id', $id)->lockForUpdate()->first();
            if (! $c || ! in_array($c->status, ['pending', 'need_info'], true) || ! $c->expire_at || Clock::parse((string) $c->expire_at) > Clock::now()) {
                return false;
            }
            $this->move($c, 'expired', ['expire_at' => null, 'sla_due_at' => null], 'expired', 'system', null, []);
            app(NotifyPort::class)->resolveTodo('coop:respond:'.$id);
            app(NotifyPort::class)->resolveTodo('coop:confirm:'.$id);
            // 只有「企业发起、伙伴没答复」才算伙伴超时关闭（E 扣 −3）；待补充是企业没补、伙伴发起是企业没确认，都不扣分
            if ($c->status === 'pending' && $c->initiator_side === 'company') {
                Bus::emit('coop.request_expired', 'coop.request_expired:'.$id, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id,
                    ['request_id' => $id, 'sla_minutes' => (int) $c->sla_hours * 60]);
                Bus::emit('coop.response_timeout', 'coop.response_timeout:'.$id, (int) $c->subject_id, $c->role_code, (int) $c->company_id, 'cooperation', $id,
                    ['cooperation_id' => $id, 'sla_minutes' => (int) $c->sla_hours * 60]);
            }
            app(PoolService::class)->onCooperationClosed($c);
            Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'coop.expired', ['cooperation_id' => $id, 'partner_name' => $this->partnerName((int) $c->subject_id)], ['inbox', 'email']);
            Bus::toPartner((int) $c->subject_id, null, 'coop.expired', ['cooperation_id' => $id], ['inbox']);

            return true;
        });
    }

    // ───────────────────────── 工具 ─────────────────────────

    public function log(int $coopId, string $type, ?string $from, ?string $to, string $side, ?int $userId, array $payload): void
    {
        DB::table('pd_coop_events')->insert(['cooperation_id' => $coopId, 'event_type' => $type, 'from_status' => $from, 'to_status' => $to,
            'actor_side' => $side, 'actor_user_id' => $userId, 'payload_json' => Bus::json($payload), 'created_at' => now()]);
    }

    private function assertCompany(?object $c, Ctx $ctx): void
    {
        if (! $c || (int) $c->company_id !== $ctx->companyId) {
            throw CoopException::notFound();
        }
    }

    private function assertPartner(?object $c, Ctx $ctx): void
    {
        if (! $c || (int) $c->subject_id !== $ctx->subjectId()) {
            throw CoopException::notFound();
        }
    }

    public function lockCompany(int $companyId): void
    {
        DB::table('pd_prefs')->insertOrIgnore(['company_id' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pd_prefs')->where('company_id', $companyId)->lockForUpdate()->first();
    }

    public function companyName(int $companyId): string
    {
        static $memo = [];
        if (isset($memo[$companyId]) && ! app()->runningUnitTests()) {
            return $memo[$companyId];
        }
        $name = null;
        try {
            $name = app(\App\Modules\Coop\Ports\CompanyPort::class)->companies([$companyId])[$companyId]['name'] ?? null;
        } catch (\Throwable) {
            $name = null;
        }
        $name ??= DB::table('pd_prefs')->where('company_id', $companyId)->value('display_name');

        return $memo[$companyId] = (string) ($name ?? ('企业 #'.$companyId));
    }

    public function partnerName(int $subjectId): string
    {
        $n = DB::table('pd_listings')->where('subject_id', $subjectId)->value('name');

        return (string) ($n ?: ($this->partners->subject($subjectId)['name'] ?? '服务商 #'.$subjectId));
    }

    private function todoPartner(int $sid, string $kind, string $title, int $coopId, CarbonImmutable $due): void
    {
        $s = $this->partners->subject($sid);
        if (! empty($s['company_id'])) {
            app(NotifyPort::class)->todo($kind, (int) $s['company_id'], null, $title, config('coop.links.partner_customers').'?id='.$coopId, $due->format('Y-m-d H:i:s'), 'coop:respond:'.$coopId);
        }
    }

    /** 企业侧合作邮件只发到「合作偏好」里已验证的联系邮箱（P3 §4.2：没验证就不发） */
    private function demandEmail(int $coopId): ?string
    {
        $cid = DB::table('pd_cooperations')->where('id', $coopId)->value('company_id');
        $p = $cid ? DB::table('pd_prefs')->where('company_id', $cid)->first(['contact_email', 'contact_email_verified_at']) : null;

        return $p && $p->contact_email && $p->contact_email_verified_at ? $p->contact_email : null;
    }
}
