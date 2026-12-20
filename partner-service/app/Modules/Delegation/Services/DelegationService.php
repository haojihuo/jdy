<?php

namespace App\Modules\Delegation\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\CompanyDirectory;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Delegation\Support\ReviewComments;
use App\Modules\Delegation\Support\Scope;
use App\Modules\Delegation\Support\Status;
use App\Support\Clock;
use App\Support\PartnerException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 委托单的全部业务动作（P5 §4、§5）。控制器只做「谁在调、能不能看这张单」，规则都在这里。
 *
 * 安全要点：
 *  - 状态只经 transition() 改，按 Status::TRANSITIONS 校验 + 乐观锁（WHERE status = 旧状态），并发的两个动作只有一个成功；
 *  - 伙伴能指派的人只能是本伙伴企业团队里登记过的人（pt_company_staff）或伙伴超管本人，不能把任意 user_id 塞进客户企业；
 *  - 授权（token、影子成员）跟状态走，进入终态 / 暂停 / 访问到期一律收回（AccessSync）；网关每 30 秒还会经 delegate-context 复核状态。
 */
class DelegationService
{
    public function __construct(
        private readonly PartnerDirectory $directory,
        private readonly PartnerEntitlements $entitlements,
        private readonly Notifier $notifier,
        private readonly CompanyDirectory $companies,
        private readonly AccessSync $access,
        private readonly DesignLocks $locks,
        private readonly SandboxBridge $sandbox,
        private readonly Upstream $up,
        private readonly GatewaySignal $gateway,
    ) {}

    // ================================================================ 查询

    public function find(int $id): object
    {
        $d = DB::table('dlg_delegations')->where('id', $id)->first();
        if ($d === null) {
            throw new PartnerException('NOT_FOUND', '委托单不存在', 404);
        }

        return $d;
    }

    /** @return array<string, mixed> 前端用的委托单对象（交接单 §7 的字段） */
    public function shape(object $d, string $side, ?int $userId = null, array $extra = []): array
    {
        $types = Clock::decode($d->types);

        return [
            'id' => (int) $d->id,
            'no' => (string) $d->no,
            'status' => (string) $d->status,
            'flags' => array_values(Clock::decode($d->flags)),
            'types' => $types,
            'customer_company_id' => (int) $d->customer_company_id,
            'customer_name' => $d->customer_name,
            'partner_subject_id' => (int) $d->partner_subject_id,
            'partner_name' => $d->partner_name,
            'membership_id' => $d->membership_id !== null ? (int) $d->membership_id : null,
            'template_code' => $d->template_code,
            'scope' => Clock::decode($d->scope_json),
            'scope_version' => (int) $d->scope_version,
            'accept_by' => self::iso($d->accept_by),
            'first_enter_by' => self::iso($d->first_enter_by),
            'deliver_by' => self::iso($d->deliver_by),
            'access_expires_at' => self::iso($d->access_expires_at),
            'acceptance_until' => self::iso($d->acceptance_until),
            'gray_until' => self::iso($d->gray_until),
            'ai_payer' => (string) $d->ai_payer,
            'ai_cap_points' => $d->ai_cap_points !== null ? (int) $d->ai_cap_points : null,
            'max_staff' => $d->max_staff !== null ? (int) $d->max_staff : null,
            'reviewer_user_ids' => array_map('intval', Clock::decode($d->reviewer_user_ids)),
            'requirement_md' => (string) ($d->requirement_md ?? ''),
            'attachment_file_ids' => array_map('intval', Clock::decode($d->attachment_file_ids)),
            'milestones' => Clock::decode($d->milestones),
            'sandbox_company_id' => $d->sandbox_company_id !== null ? (int) $d->sandbox_company_id : null,
            'sandbox_state' => $d->sandbox_state,
            // 谁暂停的：平台 / 系统暂停的只能由平台恢复，前端据此给出提示（R3 P1-13）
            'paused_by' => $d->status === Status::PAUSED ? ((string) ($d->paused_by ?? '') ?: 'CUSTOMER') : null,
            'round' => (int) $d->round,
            'created_at' => self::iso($d->created_at),
            'sent_at' => self::iso($d->sent_at),
            'accepted_at' => self::iso($d->accepted_at),
            'first_entered_at' => self::iso($d->first_entered_at),
            'submitted_at' => self::iso($d->submitted_at),
            'published_at' => self::iso($d->published_at),
            'completed_at' => self::iso($d->completed_at),
            'closed_at' => self::iso($d->closed_at),
            'terminated_at' => self::iso($d->terminated_at),
            'terminated_reason' => $d->terminated_reason,
            'terminate_requested_at' => self::iso($d->terminate_requested_at),
            'terminate_request_reason' => $d->terminate_request_reason,
            'access_sync_error' => $side === 'partner' ? null : $d->access_sync_error,
            // W4：平台监管页要看的「发出 / 终止」时间、终止方、发布中卡了多久、待复核的终止单
            'terminated_by' => $side === 'partner' ? null : ($d->terminated_by ?? null),
            'terminate_deferred' => in_array(self::FLAG_TERMINATE_AFTER_PUBLISH, Clock::decode($d->flags), true),
            'publishing' => $side === 'platform' ? $this->publishingInfo($d) : null,
            'pending_review' => $side === 'platform' && $d->status === Status::PUBLISHING ? $this->pendingForceTerminate((int) $d->id) : null,
            'allowed_actions' => $this->allowedActions($d, $side, $userId),
        ] + $extra;
    }

    /** @return list<string> */
    public function allowedActions(object $d, string $side, ?int $userId = null): array
    {
        $s = (string) $d->status;
        $types = Clock::decode($d->types);
        $build = Scope::needsSandbox($types);
        $a = [];
        if ($side === 'customer') {
            if ($s === Status::DRAFT) {
                array_push($a, 'edit', 'send', 'cancel');
            }
            if ($s === Status::PENDING_ACCEPT) {
                $a[] = 'cancel';
            }
            if (in_array($s, Status::PAUSABLE, true)) {
                $a[] = 'pause';
            }
            if ($s === Status::PAUSED && in_array((string) $d->paused_by, ['CUSTOMER', ''], true)) {
                $a[] = 'resume';
            }
            if (in_array($s, Status::TERMINABLE, true)) {
                $a[] = 'terminate';
            }
            if (! Status::isFinal($s) && $s !== Status::DRAFT) {
                array_push($a, 'extend', 'ai-payer');
            }
            if ($s === Status::PREPARE_FAILED) {
                $a[] = 'retry-prepare';
            }
            if ($s === Status::SUBMITTED) {
                array_push($a, 'approve', 'reject');
            }
            if (in_array($s, [Status::APPROVED, Status::PUBLISH_FAILED], true) && $build) {
                $a[] = 'publish';
            }
            if ($s === Status::PUBLISHED) {
                $a[] = 'go-live';
            }
            if ($s === Status::ACCEPTANCE) {
                $a[] = 'accept';
                if ($build && ! $this->acceptanceOver($d)) {
                    $a[] = 'rollback';
                }
            }
            if (Scope::hasData($types) && $this->dataRollbackOpen($d)) {
                $a[] = 'data-rollback';
            }
            if ($build && in_array($s, Status::REVIEWER_PREVIEW, true) && $userId !== null
                && in_array($userId, array_map('intval', Clock::decode($d->reviewer_user_ids)), true)) {
                $a[] = 'preview-enter';
            }
        } elseif ($side === 'partner') {
            if ($s === Status::PENDING_ACCEPT) {
                array_push($a, 'accept', 'decline');
            }
            if (in_array($s, Status::OPEN, true)) {
                $a[] = 'staff';
            }
            if (in_array($s, Status::PARTNER_WORKING, true) && ! $this->accessExpired($d)) {
                if ($build && $d->sandbox_company_id) {
                    $a[] = 'enter-sandbox';
                }
                if (Scope::hasData($types)) {
                    $a[] = 'enter-production';
                }
                $a[] = 'progress';
            }
            if ($s === Status::IN_PROGRESS) {
                $a[] = 'submit';
            }
            if ($s === Status::SUBMITTED) {
                $a[] = 'withdraw';
            }
            if (in_array($s, Status::TERMINABLE, true) && $d->terminate_requested_at === null) {
                $a[] = 'request-terminate';
            }
        } else {
            if (in_array($s, Status::PAUSABLE, true)) {
                $a[] = 'admin-pause';
            }
            if ($s === Status::PAUSED) {
                // 平台能恢复任何来源的暂停（AdminController::resume）；平台 / 系统暂停的只有平台能恢复
                $a[] = 'admin-resume';
            }
            if (in_array($s, Status::PLATFORM_TERMINABLE, true)) {
                $a[] = 'admin-terminate';
            }
            if ($s === Status::PUBLISHING) {
                // W4（F §5 第 24 条）：卡在发布中的单子，发布任务结束或超时后可发起双人终止（是否已满足条件看 publishing.timed_out / 检查接口）
                $a[] = 'admin-force-terminate';
            }
        }

        return $a;
    }

    // ================================================================ 企业侧

    /** @param array<string, mixed> $in */
    public function createDraft(int $companyId, int $userId, array $in): object
    {
        $fields = $this->draftFields($companyId, $in);
        if ((int) $fields['partner_subject_id'] > 0) {
            $this->assertPartnerSelectable($companyId, (int) $fields['partner_subject_id']);
        }
        $id = DB::transaction(function () use ($companyId, $userId, $fields) {
            $id = (int) DB::table('dlg_delegations')->insertGetId($fields + [
                'no' => 'TMP'.Str::random(20),
                'customer_company_id' => $companyId,
                'customer_name' => $this->companies->company($companyId)['name'] ?? null,
                'status' => Status::DRAFT,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('dlg_delegations')->where('id', $id)->update(['no' => 'DL'.Clock::now()->format('ymd').str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);

            return $id;
        });
        $d = $this->find($id);
        $this->log($d, 'created', 'customer', $userId, null, Status::DRAFT);

        return $d;
    }

    /** @param array<string, mixed> $in */
    public function updateDraft(object $d, array $in): object
    {
        $this->expect($d, [Status::DRAFT]);
        $fields = $this->draftFields((int) $d->customer_company_id, $in);
        if ((int) $fields['partner_subject_id'] > 0) {
            $this->assertPartnerSelectable((int) $d->customer_company_id, (int) $fields['partner_subject_id']);
        }
        $n = DB::table('dlg_delegations')->where('id', $d->id)->where('status', Status::DRAFT)->update($fields + ['updated_at' => now()]);
        if ($n === 0) {
            throw PartnerException::stateConflict((string) $this->find((int) $d->id)->status, [Status::DRAFT]);
        }

        return $this->find((int) $d->id);
    }

    /** 发送给伙伴：必须有效合作 + 身份有能力 + 未超同时委托数（12 §3.11） */
    public function send(object $d, int $userId): object
    {
        $this->expect($d, [Status::DRAFT]);
        $types = Clock::decode($d->types);
        if (Scope::needsSandbox($types) && ! (bool) config('partner.sandbox_enabled', false)) {
            throw PartnerException::featureDisabled('sandbox');
        }
        if ((int) $d->partner_subject_id <= 0) {
            throw PartnerException::validation(['partner_subject_id' => ['请选择服务商']]);
        }
        if ($d->deliver_by === null || CarbonImmutable::parse((string) $d->deliver_by, Clock::TZ)->lessThanOrEqualTo(Clock::now())) {
            throw PartnerException::validation(['deliver_by' => ['交付期限必须是将来的时间']]);
        }
        $rel = $this->assertPartnerSelectable((int) $d->customer_company_id, (int) $d->partner_subject_id);
        $membershipId = $this->resolveMembership((int) $d->partner_subject_id, $types, $d->membership_id !== null ? (int) $d->membership_id : ($rel['membership_id'] ?? null));
        $check = $this->entitlements->check((int) $d->partner_subject_id, 'p_concurrent_delegations');
        if (! $check['allowed']) {
            throw PartnerException::quotaExceeded('p_concurrent_delegations', (string) $check['name'], (int) $check['limit'], (int) $check['used']);
        }
        $subject = $this->directory->subject((int) $d->partner_subject_id);
        $now = Clock::now();
        $reviewers = array_map('intval', Clock::decode($d->reviewer_user_ids));
        if ($reviewers === []) {
            $reviewers = [(int) $d->created_by];
        }
        $d = $this->transition($d, Status::PENDING_ACCEPT, 'customer', $userId, [
            'membership_id' => $membershipId,
            'cooperation_id' => $rel['cooperation_id'] ?? null,
            'partner_company_id' => $subject['company_id'] ?? null,
            'partner_name' => $subject['name'] ?? $d->partner_name,
            'reviewer_user_ids' => json_encode($reviewers),
            'sent_at' => now(),
            'accept_by' => $now->addHours((int) $d->accept_hours)->format('Y-m-d H:i:s'),
            'access_expires_at' => $d->access_expires_at ?? CarbonImmutable::parse((string) $d->deliver_by, Clock::TZ)->addDays((int) config('delegation.access_grace_days', 14))->format('Y-m-d H:i:s'),
        ], 'sent');
        foreach ($reviewers as $uid) {
            DB::table('dlg_staff')->insertOrIgnore(['delegation_id' => $d->id, 'user_id' => $uid, 'side' => 'customer', 'role' => 'reviewer', 'status' => 'active', 'assigned_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->emit($d, 'delegation.created', ['deadline_at' => self::iso($d->deliver_by), 'seat_count' => 0, 'accept_by' => self::iso($d->accept_by)]);
        $this->notifyPartner($d, 'delegation.received', '收到新的委托 '.$d->no, '企业「'.($d->customer_name ?? '').'」向你发起委托，请在 '.self::iso($d->accept_by).' 前接受或拒绝');
        $this->notifier->todo('delegation_accept', (int) ($d->partner_company_id ?? 0), null, '处理委托 '.$d->no, $this->partnerLink($d), self::iso($d->accept_by), 'dlg:'.$d->id.':accept');

        return $d;
    }

    public function cancel(object $d, int $userId): object
    {
        $d = $this->transition($d, Status::CANCELLED, 'customer', $userId, [], 'cancelled');
        $this->notifier->resolveTodo('dlg:'.$d->id.':accept');
        $this->finalize($d);

        return $d;
    }

    public function pause(object $d, string $side, int $userId, string $by = 'CUSTOMER', string $reason = ''): object
    {
        $this->expect($d, Status::PAUSABLE);
        $d = $this->transition($d, Status::PAUSED, $side, $userId, ['paused_from' => $d->status, 'paused_by' => $by], 'paused', ['reason' => $reason, 'by' => $by]);
        $this->access->touch((int) $d->id);
        $this->notifyPartner($d, 'delegation.paused', '委托 '.$d->no.' 已暂停', $reason !== '' ? $reason : '客户暂停了委托，期间无法进入');

        return $this->find((int) $d->id);
    }

    public function resume(object $d, string $side, int $userId, array $allowedBy = ['CUSTOMER']): object
    {
        $this->expect($d, [Status::PAUSED]);
        if (! in_array((string) ($d->paused_by ?? 'CUSTOMER'), $allowedBy, true)) {
            throw new PartnerException('STATE_CONFLICT', '这次暂停是平台或系统发起的，只能由平台恢复', 409, ['state' => 'PAUSED', 'paused_by' => $d->paused_by, 'allowed' => []]);
        }
        $to = (string) ($d->paused_from ?: Status::IN_PROGRESS);
        $d = $this->transition($d, $to, $side, $userId, ['paused_from' => null, 'paused_by' => null], 'resumed');
        $this->access->touch((int) $d->id);

        return $this->find((int) $d->id);
    }

    public function terminate(object $d, string $side, int $userId, string $reason, bool $platform = false): object
    {
        $allowed = $platform ? array_merge(Status::TERMINABLE, [Status::PUBLISHED, Status::ACCEPTANCE, Status::PENDING_ACCEPT]) : Status::TERMINABLE;
        $this->expect($d, $allowed);
        $d = $this->transition($d, Status::TERMINATED, $side, $userId, [
            'terminated_at' => now(), 'terminated_by' => strtoupper($side), 'terminated_reason' => mb_substr($reason, 0, 255),
        ], 'terminated', ['reason' => $reason], true);
        $this->emit($d, 'delegation.terminated', ['by' => strtoupper($side), 'reason' => $reason]);
        $this->notifyPartner($d, 'delegation.terminated', '委托 '.$d->no.' 已终止', $reason);
        $this->finalize($d);

        return $this->find((int) $d->id);
    }

    /** @param array<string, mixed> $in */
    public function extend(object $d, int $userId, array $in): object
    {
        if (Status::isFinal((string) $d->status) || $d->status === Status::DRAFT) {
            throw PartnerException::stateConflict((string) $d->status, Status::OPEN);
        }
        $deliver = $this->parseTime($in['deliver_by'] ?? null, 'deliver_by');
        if ($deliver === null || $deliver->lessThanOrEqualTo(Clock::now())) {
            throw PartnerException::validation(['deliver_by' => ['新的交付期限必须是将来的时间']]);
        }
        $access = $this->parseTime($in['access_expires_at'] ?? null, 'access_expires_at') ?? $deliver->addDays((int) config('delegation.access_grace_days', 14));
        if ($access->lessThan($deliver)) {
            $access = $deliver->addDays((int) config('delegation.access_grace_days', 14));
        }
        $side = strtoupper((string) ($in['reason_side'] ?? 'CUSTOMER')) === 'PARTNER' ? 'PARTNER' : 'CUSTOMER';
        $flags = array_values(array_diff(Clock::decode($d->flags), ['overdue']));
        DB::table('dlg_delegations')->where('id', $d->id)->update([
            'deliver_by' => $deliver->format('Y-m-d H:i:s'), 'access_expires_at' => $access->format('Y-m-d H:i:s'),
            'flags' => json_encode($flags), 'access_revoked_at' => null, 'updated_at' => now(),
        ]);
        $d = $this->find((int) $d->id);
        $this->log($d, 'extended', 'customer', $userId, null, null, ['deliver_by' => self::iso($d->deliver_by), 'access_expires_at' => self::iso($d->access_expires_at), 'reason_side' => $side, 'reason' => (string) ($in['reason'] ?? '')]);
        $this->emit($d, 'delegation.extended', ['deadline_at' => self::iso($d->deliver_by), 'reason_side' => $side, 'extension_agreed' => true]);
        $this->access->touch((int) $d->id);

        return $d;
    }

    /** Z6：委托进行中企业可改 AI 点数付款方（改完 scope_version+1，网关 / billing 的 30 秒缓存随之换键） */
    public function setAiPayer(object $d, int $userId, string $payer, ?int $cap): object
    {
        if (Status::isFinal((string) $d->status)) {
            throw PartnerException::stateConflict((string) $d->status, Status::OPEN);
        }
        $payer = strtoupper($payer) === 'CUSTOMER' ? 'CUSTOMER' : 'PARTNER';
        $cap = $payer === 'CUSTOMER' ? ($cap !== null ? max(0, $cap) : (int) config('delegation.default_customer_ai_cap', 2000)) : null;
        DB::table('dlg_delegations')->where('id', $d->id)->update(['ai_payer' => $payer, 'ai_cap_points' => $cap, 'scope_version' => DB::raw('scope_version + 1'), 'updated_at' => now()]);
        $d = $this->find((int) $d->id);
        $this->log($d, 'ai_payer_changed', 'customer', $userId, null, null, ['ai_payer' => $payer, 'ai_cap_points' => $cap]);
        // scope_version 变了：网关的上下文缓存要换（W4：主动通知，30 秒复核兜底）
        $this->gateway->scopeChanged((int) $d->id);
        if ($d->status !== Status::DRAFT) {
            $this->notifyPartner($d, 'delegation.ai_payer_changed', '委托 '.$d->no.' 的 AI 点数付款方已调整', $payer === 'CUSTOMER' ? '改为客户付款，上限 '.$cap.' 点' : '改为服务商付款');
        }

        return $d;
    }

    public function retryPrepare(object $d, int $userId): object
    {
        $this->expect($d, [Status::PREPARE_FAILED]);
        $d = $this->transition($d, Status::PREPARING, 'customer', $userId, [], 'prepare_retried');
        $this->startSandbox($d);

        return $this->find((int) $d->id);
    }

    /** @param mixed $comments 控制器已规范成 {comment, items}（ReviewComments）；其它形状照原样落库 */
    public function review(object $d, int $submissionId, int $userId, bool $pass, mixed $comments): object
    {
        $this->expect($d, [Status::SUBMITTED]);
        $sub = DB::table('dlg_submissions')->where('id', $submissionId)->where('delegation_id', $d->id)->first();
        if ($sub === null || $sub->status !== 'pending') {
            throw PartnerException::stateConflict((string) ($sub->status ?? 'missing'), ['pending'], '这次提交已经处理过或已撤回');
        }
        $types = Clock::decode($d->types);
        $build = Scope::needsSandbox($types);
        // 审核结果和委托状态一起落库：抢输（别人先审了 / 委托同时被暂停、终止）时两边都不改，不留下「已通过」却没生效的记录
        $mark = function () use ($sub, $pass, $userId, $comments): void {
            $n = DB::table('dlg_submissions')->where('id', $sub->id)->where('status', 'pending')->update([
                'status' => $pass ? 'approved' : 'rejected', 'reviewer_user_id' => $userId,
                'comments_json' => Clock::json($comments), 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            if ($n === 0) {
                throw PartnerException::stateConflict((string) DB::table('dlg_submissions')->where('id', $sub->id)->value('status'), ['pending'], '这次提交已经处理过或已撤回');
            }
        };
        $round = (int) $sub->round;
        if ($pass) {
            $to = $build ? Status::APPROVED : Status::ACCEPTANCE;
            $extra = ['approved_at' => now(), 'round' => $round];
            if (! $build) {
                $extra['acceptance_until'] = Clock::now()->addDays((int) config('delegation.acceptance_days', 14))->format('Y-m-d H:i:s');
            }
            $d = DB::transaction(function () use ($d, $to, $userId, $extra, $round, $mark) {
                $mark();

                return $this->transition($d, $to, 'customer', $userId, $extra, 'approved', ['round' => $round]);
            });
            $this->emit($d, 'delegation.reviewed', ['round' => $round, 'result' => 'PASS', 'reason' => null]);
            $this->emit($d, 'delegation.accepted', ['accepted_at' => Clock::now()->toIso8601String(), 'round' => $round]);
            $this->notifyPartner($d, 'delegation.approved', '委托 '.$d->no.' 审核通过', $build ? '客户将择机发布' : '进入验收期');
        } else {
            $d = DB::transaction(function () use ($d, $userId, $round, $mark) {
                $mark();

                return $this->transition($d, Status::REJECTED, 'customer', $userId, ['round' => $round], 'rejected', ['round' => $round]);
            });
            $reason = ReviewComments::split($comments)['comment'];
            $this->emit($d, 'delegation.reviewed', ['round' => $round, 'result' => 'REJECT', 'reason' => $reason !== '' ? $reason : null]);
            $this->emit($d, 'delegation.submission_rejected', ['round' => $round]);
            $this->notifyPartner($d, 'delegation.rejected', '委托 '.$d->no.' 被驳回（第 '.$round.' 轮）', '请查看审核意见后继续修改');
        }
        $this->notifier->resolveTodo('dlg:'.$d->id.':review:'.$sub->id);
        $this->access->touch((int) $d->id);

        return $this->find((int) $d->id);
    }

    public function precheck(object $d): array
    {
        $this->expect($d, [Status::APPROVED, Status::PUBLISH_FAILED]);
        $sub = $this->lastApprovedSubmission($d);

        return (array) $this->sandbox->gateway()->precheckPublish((int) $d->id, (int) $sub->id);
    }

    /** @param array<string, mixed> $options */
    public function publish(object $d, int $userId, array $options): object
    {
        $this->expect($d, [Status::APPROVED, Status::PUBLISH_FAILED]);
        $sub = $this->lastApprovedSubmission($d);
        $gw = $this->sandbox->gateway();
        $pre = (array) $gw->precheckPublish((int) $d->id, (int) $sub->id);
        if (empty($pre['ok'])) {
            throw new PartnerException('PUBLISH_PRECHECK_FAILED', '发布预检没有通过', 409, ['quota_issues' => $pre['quota_issues'] ?? [], 'conflicts' => $pre['conflicts'] ?? []]);
        }
        if ($d->status === Status::PUBLISH_FAILED) {
            $d = $this->transition($d, Status::APPROVED, 'customer', $userId, [], 'publish_retry');
        }
        $opts = ['hidden_fields_mode' => (string) ($options['hidden_fields_mode'] ?? 'hide'), 'gray_release' => (bool) ($options['gray_release'] ?? true)];
        $d = $this->transition($d, Status::PUBLISHING, 'customer', $userId, [], 'publishing');
        try {
            $task = (array) $gw->publish((int) $d->id, (int) $sub->id, $opts);
        } catch (Throwable $e) {
            $this->transition($d, Status::PUBLISH_FAILED, 'system', null, [], 'publish_failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e instanceof PartnerException ? $e : PartnerException::upstream('sandbox');
        }
        DB::table('dlg_publishes')->insert([
            'delegation_id' => $d->id, 'submission_id' => $sub->id, 'installer_task_id' => isset($task['task_id']) ? (string) $task['task_id'] : null,
            'options_json' => json_encode($opts), 'conflicts_json' => Clock::json($pre['conflicts'] ?? []), 'status' => 'PUBLISHING',
            'published_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->find((int) $d->id);
    }

    public function goLive(object $d, int $userId): object
    {
        $this->expect($d, [Status::PUBLISHED]);

        return $this->transition($d, Status::ACCEPTANCE, 'customer', $userId, [
            'acceptance_until' => Clock::now()->addDays((int) config('delegation.acceptance_days', 14))->format('Y-m-d H:i:s'),
        ], 'went_live');
    }

    public function rollbackPublish(object $d, int $userId): object
    {
        $this->expect($d, [Status::ACCEPTANCE]);
        if (! Scope::needsSandbox(Clock::decode($d->types)) || $this->acceptanceOver($d)) {
            throw PartnerException::stateConflict((string) $d->status, [], '验收期已过或这张委托没有发布可回滚');
        }
        $task = (array) $this->sandbox->gateway()->rollback((int) $d->id);
        DB::table('dlg_publishes')->where('delegation_id', $d->id)->orderByDesc('id')->limit(1)->update(['rollback_task_id' => isset($task['task_id']) ? (string) $task['task_id'] : null, 'updated_at' => now()]);
        $d = $this->transition($d, Status::ROLLED_BACK, 'customer', $userId, [], 'rolled_back');
        $this->emit($d, 'delegation.rolled_back', ['round' => (int) $d->round]);
        // 回到「伙伴可返工」：修改已有系统要重新上设计锁
        $this->relock($d);
        $this->access->touch((int) $d->id);
        $this->notifyPartner($d, 'delegation.rolled_back', '委托 '.$d->no.' 的发布已被客户回滚', '可在有效期内继续修改');

        return $this->find((int) $d->id);
    }

    /** 验收（P5 §4.2 ACCEPTANCE → COMPLETED）；返回评价页（E 包） */
    public function complete(object $d, string $side, ?int $userId): object
    {
        $this->expect($d, [Status::ACCEPTANCE]);
        $d = $this->transition($d, Status::COMPLETED, $side, $userId, ['completed_at' => now()], 'completed', [], true);
        $this->emit($d, 'delegation.completed', ['completed_at' => Clock::now()->toIso8601String()]);
        $this->notifier->todo('delegation_rate', (int) $d->customer_company_id, (int) $d->created_by, '评价委托 '.$d->no, 'service-provider_feedback?target=delegation:'.$d->id, null, 'dlg:'.$d->id.':rate');
        $this->finalize($d);

        return $this->find((int) $d->id);
    }

    public function previewEnter(object $d, int $userId): array
    {
        if (! in_array((string) $d->status, Status::REVIEWER_PREVIEW, true) || ! $d->sandbox_company_id) {
            throw PartnerException::stateConflict((string) $d->status, Status::REVIEWER_PREVIEW);
        }
        if (! in_array($userId, array_map('intval', Clock::decode($d->reviewer_user_ids)), true)) {
            throw PartnerException::staffForbidden('只有本委托的审核人可以进沙箱试填');
        }
        $this->access->syncQuietly((int) $d->id);

        return $this->issueEnterCode($d, $userId, 'sandbox');
    }

    // ================================================================ 伙伴侧

    /** @param list<array{user_id:int, role:string}> $staff */
    public function accept(object $d, array $subject, int $userId, ?int $membershipId, array $staff, bool $aiPayerConfirmed): object
    {
        $this->expect($d, [Status::PENDING_ACCEPT]);
        if ($d->accept_by !== null && CarbonImmutable::parse((string) $d->accept_by, Clock::TZ)->lessThan(Clock::now())) {
            throw PartnerException::stateConflict(Status::EXPIRED, [], '已超过接受时限');
        }
        if (! $aiPayerConfirmed) {
            throw PartnerException::validation(['ai_payer_confirmed' => ['请确认 AI 点数由谁支付']]);
        }
        $types = Clock::decode($d->types);
        $build = Scope::needsSandbox($types);
        if ($build && ! $this->sandbox->available()) {
            throw PartnerException::featureDisabled('sandbox');
        }
        $membershipId = $this->resolveMembership((int) $subject['id'], $types, $membershipId ?? ($d->membership_id !== null ? (int) $d->membership_id : null));
        $staff = $this->validateStaff($d, $subject, $userId, $staff);

        $sid = (int) $subject['id'];
        $this->entitlements->acquire($sid, 'p_concurrent_delegations', 'dlg:'.$d->id);
        $acquired = [];
        try {
            foreach ($staff as $s) {
                $this->entitlements->acquire($sid, 'p_delegation_staff', 'dlg-staff:'.$s['user_id']);
                $acquired[] = $s['user_id'];
            }
        } catch (Throwable $e) {
            foreach ($acquired as $uid) {
                $this->releaseStaffSeat($sid, $uid, (int) $d->id);
            }
            $this->entitlements->release($sid, 'p_concurrent_delegations', 'dlg:'.$d->id);
            throw $e;
        }

        $now = Clock::now();
        try {
            $d = DB::transaction(function () use ($d, $staff, $userId, $membershipId, $build, $now) {
                // 先改状态（乐观锁，并发的另一个接受在 MySQL 上会等这行锁、然后拿到 0 行 → STATE_CONFLICT），再写人员：
                // 反过来的话，输家会先撞 dlg_staff 唯一键报 500（W4 MySQL 并发测试实测）
                $d = $this->transition($d, $build ? Status::PREPARING : Status::READY, 'partner', $userId, [
                    'membership_id' => $membershipId,
                    'accepted_at' => now(),
                    'first_enter_by' => $now->addHours((int) $d->first_enter_hours)->format('Y-m-d H:i:s'),
                    'sandbox_state' => $build ? 'CREATING' : null,
                ], 'accepted', ['staff' => count($staff)]);
                $this->replaceStaff((int) $d->id, $staff, $userId);

                return $d;
            });
        } catch (Throwable $e) {
            // W4（F §5 第 23 条）：权益已占、改状态却输了（企业同时取消 / 定时任务判超时）→ 把刚占的还回去，否则同时委托数永久少一个。
            // 若输给的是「另一个并发的接受」（同一幂等键、同一个槽），accepted_at 已有值，不能还（那是赢家的）。
            $this->releaseAfterLostAccept((int) $d->id, $sid, array_map(static fn ($s) => (int) $s['user_id'], $staff));
            throw $e;
        }
        $response = $d->sent_at !== null ? max(0, Clock::now()->getTimestamp() - CarbonImmutable::parse((string) $d->sent_at, Clock::TZ)->getTimestamp()) : null;
        $this->emit($d, 'delegation.confirmed', ['deadline_at' => self::iso($d->deliver_by), 'seat_count' => count($staff), 'response_seconds' => $response]);
        $this->notifier->resolveTodo('dlg:'.$d->id.':accept');
        $this->notifyCustomer($d, 'delegation.accepted_by_partner', '服务商已接受委托 '.$d->no, $build ? '正在准备沙箱' : '服务商可以开始数据维护');
        if ($build) {
            $this->startSandbox($d);
        }
        $this->access->touch((int) $d->id);

        return $this->find((int) $d->id);
    }

    public function decline(object $d, int $userId, string $reason): object
    {
        $d = $this->transition($d, Status::DECLINED, 'partner', $userId, [], 'declined', ['reason' => $reason]);
        $this->emit($d, 'delegation.declined', ['reason' => $reason]);
        $this->notifier->resolveTodo('dlg:'.$d->id.':accept');
        $this->notifyCustomer($d, 'delegation.declined', '服务商拒绝了委托 '.$d->no, $reason);
        $this->finalize($d);

        return $d;
    }

    /** @param list<array{user_id:int, role:string}> $staff */
    public function setStaff(object $d, array $subject, int $userId, array $staff): object
    {
        $this->expect($d, Status::OPEN);
        $staff = $this->validateStaff($d, $subject, $userId, $staff);
        $sid = (int) $subject['id'];
        $old = DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('status', 'active')->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $new = array_map(static fn ($s) => (int) $s['user_id'], $staff);
        $added = [];
        try {
            foreach (array_diff($new, $old) as $uid) {
                $this->entitlements->acquire($sid, 'p_delegation_staff', 'dlg-staff:'.$uid);
                $added[] = $uid;
            }
        } catch (Throwable $e) {
            foreach ($added as $uid) {
                $this->releaseStaffSeat($sid, $uid, (int) $d->id);
            }
            throw $e;
        }
        DB::transaction(fn () => $this->replaceStaff((int) $d->id, $staff, $userId));
        foreach (array_diff($old, $new) as $uid) {
            $this->releaseStaffSeat($sid, $uid, (int) $d->id);
        }
        $this->log($d, 'staff_changed', 'partner', $userId, null, null, ['staff' => $staff]);
        // 换人立即生效：被移出的人授权被撤（token 删除 + 网关缓存作废）
        $this->access->touch((int) $d->id);

        return $this->find((int) $d->id);
    }

    public function enter(object $d, int $userId, string $target): array
    {
        if (! in_array($target, ['sandbox', 'production'], true)) {
            throw PartnerException::validation(['target' => ['只能是 sandbox / production']]);
        }
        if (! in_array((string) $d->status, Status::PARTNER_WORKING, true)) {
            throw PartnerException::stateConflict((string) $d->status, Status::PARTNER_WORKING, '当前状态不能进入');
        }
        if ($this->accessExpired($d)) {
            throw PartnerException::stateConflict((string) $d->status, [], '访问有效期已过，请联系客户延期');
        }
        $types = Clock::decode($d->types);
        if ($target === 'production' && ! Scope::hasData($types)) {
            throw new PartnerException('DELEGATION_TARGET_DENIED', '这张委托不包含数据维护，不能进入客户企业', 403);
        }
        if ($target === 'sandbox' && (! Scope::needsSandbox($types) || ! $d->sandbox_company_id)) {
            throw new PartnerException('DELEGATION_TARGET_DENIED', '沙箱还没有准备好', 409);
        }
        $me = DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('user_id', $userId)->where('status', 'active')->first();
        if ($me === null || ! in_array($target, (array) (config('delegation.role_targets')[$me->role] ?? []), true)) {
            throw PartnerException::staffForbidden('你没有被指派进入这一侧');
        }
        // 授权有没同步成功的变更：先补一次（拿码之前 users-service 必须已有有效授权）
        if ((int) $d->access_version !== (int) $d->access_synced_version) {
            $this->access->syncQuietly((int) $d->id);
        }

        return $this->issueEnterCode($d, $userId, $target);
    }

    /** @param list<array<string, mixed>> $milestones */
    public function progress(object $d, int $userId, array $milestones): object
    {
        $this->expect($d, array_merge(Status::PARTNER_WORKING, [Status::SUBMITTED]));
        $clean = [];
        foreach (array_slice($milestones, 0, 50) as $m) {
            if (! is_array($m) || trim((string) ($m['title'] ?? '')) === '') {
                continue;
            }
            $clean[] = ['title' => mb_substr(trim((string) $m['title']), 0, 100), 'done' => (bool) ($m['done'] ?? false), 'note' => isset($m['note']) ? mb_substr((string) $m['note'], 0, 500) : null];
        }
        DB::table('dlg_delegations')->where('id', $d->id)->update(['milestones' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        $this->log($d, 'progress', 'partner', $userId, null, null, ['done' => count(array_filter($clean, static fn ($m) => $m['done'])), 'total' => count($clean)]);

        return $this->find((int) $d->id);
    }

    public function submit(object $d, int $userId, string $note): object
    {
        $this->expect($d, [Status::IN_PROGRESS]);
        $types = Clock::decode($d->types);
        $round = (int) $d->round + 1;
        $subId = (int) DB::table('dlg_submissions')->insertGetId([
            'delegation_id' => $d->id, 'round' => $round, 'submitted_by' => $userId, 'partner_note' => mb_substr($note, 0, 5000),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (Scope::needsSandbox($types)) {
            try {
                $snap = (array) $this->sandbox->gateway()->snapshotForReview((int) $d->id, $subId);
            } catch (Throwable $e) {
                DB::table('dlg_submissions')->where('id', $subId)->delete();
                throw $e instanceof PartnerException ? $e : PartnerException::upstream('sandbox');
            }
            DB::table('dlg_submissions')->where('id', $subId)->update([
                'diff_id' => isset($snap['diff_id']) ? (string) $snap['diff_id'] : null,
                'lint_json' => Clock::json($snap['lint'] ?? []), 'summary_json' => Clock::json($snap['summary'] ?? null), 'updated_at' => now(),
            ]);
        }
        try {
            $d = $this->transition($d, Status::SUBMITTED, 'partner', $userId, ['submitted_at' => now()], 'submitted', ['round' => $round, 'submission_id' => $subId]);
        } catch (PartnerException $e) {
            // 抢输（连点两次 / 客户同时暂停或终止）：删掉这条没生效的提交，免得审核列表里多出一条待审
            DB::table('dlg_submissions')->where('id', $subId)->where('status', 'pending')->delete();
            throw $e;
        }
        $this->emit($d, 'delegation.submitted', ['round' => $round, 'submitted_at' => Clock::now()->toIso8601String()]);
        foreach (array_map('intval', Clock::decode($d->reviewer_user_ids)) as $uid) {
            $this->notifier->todo('delegation_review', (int) $d->customer_company_id, $uid, '审核委托 '.$d->no.'（第 '.$round.' 轮）', $this->customerLink($d), null, 'dlg:'.$d->id.':review:'.$subId);
        }
        $this->notifyCustomer($d, 'delegation.submitted', '服务商提交了委托 '.$d->no.' 的成果', '请审核');
        // 提交后伙伴进入只读：撤伙伴的授权，开审核人的试填授权
        $this->access->touch((int) $d->id);

        return $this->find((int) $d->id);
    }

    public function withdraw(object $d, int $userId): object
    {
        $this->expect($d, [Status::SUBMITTED]);
        $sub = DB::table('dlg_submissions')->where('delegation_id', $d->id)->where('status', 'pending')->orderByDesc('id')->first();
        $d = DB::transaction(function () use ($d, $sub, $userId) {
            if ($sub !== null && DB::table('dlg_submissions')->where('id', $sub->id)->where('status', 'pending')->update(['status' => 'withdrawn', 'updated_at' => now()]) === 0) {
                throw PartnerException::stateConflict((string) DB::table('dlg_submissions')->where('id', $sub->id)->value('status'), ['pending'], '这次提交已经被审核，不能撤回');
            }

            return $this->transition($d, Status::IN_PROGRESS, 'partner', $userId, [], 'withdrawn');
        });
        if ($sub !== null) {
            $this->notifier->resolveTodo('dlg:'.$d->id.':review:'.$sub->id);
        }
        $this->access->touch((int) $d->id);

        return $this->find((int) $d->id);
    }

    public function requestTerminate(object $d, int $userId, string $reason): object
    {
        $this->expect($d, Status::TERMINABLE);
        DB::table('dlg_delegations')->where('id', $d->id)->update(['terminate_requested_at' => now(), 'terminate_request_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
        $d = $this->find((int) $d->id);
        $this->log($d, 'terminate_requested', 'partner', $userId, null, null, ['reason' => $reason]);
        $this->notifyCustomer($d, 'delegation.terminate_requested', '服务商申请终止委托 '.$d->no, $reason.'（需要你在委托详情里确认终止）');

        return $d;
    }

    // ================================================================ 系统回调

    /** users-service 报的会话进出（尽力而为；审计 ingest 也会兜底推进首次进入） */
    public function onSession(array $in): void
    {
        $d = DB::table('dlg_delegations')->where('id', (int) ($in['delegation_id'] ?? 0))->first();
        $uid = (int) ($in['user_id'] ?? 0);
        if ($d === null || $uid <= 0) {
            return;
        }
        $tokenId = (int) ($in['token_id'] ?? 0) ?: null;
        $kind = ($in['target_kind'] ?? '') === 'production' ? 'production' : 'sandbox';
        if (($in['event'] ?? '') === 'exited') {
            DB::table('dlg_sessions')->where('delegation_id', $d->id)->where('user_id', $uid)->where('token_id', $tokenId)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoke_reason' => 'exited', 'updated_at' => now()]);

            return;
        }
        DB::table('dlg_sessions')->where('delegation_id', $d->id)->where('user_id', $uid)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoke_reason' => 'replaced', 'updated_at' => now()]);
        DB::table('dlg_sessions')->insertOrIgnore([
            'delegation_id' => $d->id, 'user_id' => $uid, 'target_kind' => $kind, 'token_id' => $tokenId,
            'ip' => isset($in['ip']) ? mb_substr((string) $in['ip'], 0, 64) : null, 'ua' => isset($in['ua']) ? mb_substr((string) $in['ua'], 0, 255) : null,
            'issued_at' => now(), 'last_seen_at' => now(),
            'expires_at' => isset($in['expires_at']) ? $this->parseTime($in['expires_at'], 'expires_at')?->format('Y-m-d H:i:s') : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dlg_staff')->where('delegation_id', $d->id)->where('user_id', $uid)->whereNull('first_entered_at')->update(['first_entered_at' => now()]);
        $this->markEntered($d, $uid);
    }

    /** 伙伴员工真正进来过（会话或审计日志）：READY / 驳回 / 回滚后的首个请求把单子推到 IN_PROGRESS */
    public function markEntered(object $d, int $userId): void
    {
        $partnerStaff = DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('user_id', $userId)->exists();
        if (! $partnerStaff || ! in_array((string) $d->status, [Status::READY, Status::REJECTED, Status::ROLLED_BACK], true)) {
            return;
        }
        $extra = $d->first_entered_at === null ? ['first_entered_at' => now()] : [];
        try {
            $this->transition($d, Status::IN_PROGRESS, 'partner', $userId, $extra, $d->first_entered_at === null ? 'first_entered' : 'resumed_work');
        } catch (PartnerException) {
            return; // 并发下别的请求已经推过了
        }
        if ($d->status === Status::ROLLED_BACK) {
            $this->relock($d);
        }
    }

    /** 沙箱任务状态（定时任务轮询 G 的 status()，或 G 发 sandbox.* 事件时调） */
    public function syncSandboxState(object $d): void
    {
        if (! in_array((string) $d->status, [Status::PREPARING, Status::PUBLISHING], true)) {
            return;
        }
        try {
            $st = (array) $this->sandbox->gateway()->status((int) $d->id);
        } catch (Throwable $e) {
            Log::info('delegation.sandbox_status_unavailable', ['delegation_id' => $d->id, 'error' => $e->getMessage()]);

            return;
        }
        $state = strtoupper((string) ($st['state'] ?? ''));
        DB::table('dlg_delegations')->where('id', $d->id)->update(['sandbox_state' => $state ?: $d->sandbox_state]);
        if ($d->status === Status::PREPARING) {
            if ($state === 'READY') {
                $this->transition($d, Status::READY, 'system', null, [], 'sandbox_ready');
                $this->access->touch((int) $d->id);
                $this->notifyPartner($d, 'delegation.ready', '委托 '.$d->no.' 的沙箱已就绪', '可以进入沙箱开始搭建');
            } elseif ($state === 'FAILED') {
                $this->transition($d, Status::PREPARE_FAILED, 'system', null, [], 'sandbox_failed', ['error' => $st['error'] ?? null]);
                Log::error('delegation.sandbox_prepare_failed', ['delegation_id' => $d->id, 'error' => $st['error'] ?? null]);
            }

            return;
        }
        if ($state === 'PUBLISHED') {
            $d = $this->transition($d, Status::PUBLISHED, 'system', null, [
                'published_at' => now(), 'gray_until' => Clock::now()->addDays((int) config('delegation.gray_days', 7))->format('Y-m-d H:i:s'),
            ], 'published');
            DB::table('dlg_publishes')->where('delegation_id', $d->id)->where('status', 'PUBLISHING')->update(['status' => 'PUBLISHED', 'published_at' => now(),
                'rollback_until' => Clock::now()->addDays((int) config('delegation.acceptance_days', 14) + (int) config('delegation.gray_days', 7))->format('Y-m-d H:i:s'), 'updated_at' => now()]);
            $this->locks->unlock((int) $d->id);
            $scope = Clock::decode($d->scope_json);
            $this->emit($d, 'delegation.published', [
                'system_ids' => array_values(array_unique(array_map(static fn ($s) => (int) $s['system_id'], array_filter((array) ($scope['systems'] ?? []), static fn ($s) => in_array($s['mode'] ?? '', ['modify', 'new'], true))))),
                'form_ids' => array_values((array) ($st['form_ids'] ?? [])),
                'seat_count' => DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->count(),
                'published_at' => Clock::now()->toIso8601String(),
            ]);
            $this->notifyCustomer($d, 'delegation.published', '委托 '.$d->no.' 已发布（灰度）', '新内容目前只对审核人可见，确认无误后点「全员上线」');
            $this->runDeferredTerminate($d);
        } elseif (in_array($state, ['FAILED', 'READY', 'ROLLED_BACK'], true)) {
            $d = $this->transition($d, Status::PUBLISH_FAILED, 'system', null, [], 'publish_failed', ['error' => $st['error'] ?? null]);
            DB::table('dlg_publishes')->where('delegation_id', $d->id)->where('status', 'PUBLISHING')->update(['status' => 'FAILED', 'updated_at' => now()]);
            $this->notifyCustomer($d, 'delegation.publish_failed', '委托 '.$d->no.' 发布失败', '已自动回到发布前状态，可处理后重试');
            $this->runDeferredTerminate($d);
        }
    }

    // ================================================================ 卡在发布中（W4，F §5 第 24 条）

    /** 伙伴退出 / 清退 / 合作结束时单子正在发布：先记下「发布结束后终止」，发布一结束（成功或失败）由 syncSandboxState 自动补终止 */
    public const FLAG_TERMINATE_AFTER_PUBLISH = 'terminate_after_publish';

    /** 发布被平台放弃（任务可能仍在跑）：给运维 / 残留清理看 */
    public const FLAG_PUBLISH_ABANDONED = 'publish_abandoned';

    public const FORCE_TERMINATE_ACTION = 'DELEGATION_FORCE_TERMINATE';

    public function deferTerminate(object $d, string $side, string $reason): void
    {
        $flags = Clock::decode($d->flags);
        if (! in_array(self::FLAG_TERMINATE_AFTER_PUBLISH, $flags, true)) {
            $flags[] = self::FLAG_TERMINATE_AFTER_PUBLISH;
            DB::table('dlg_delegations')->where('id', $d->id)->update(['flags' => json_encode(array_values($flags)), 'updated_at' => now()]);
        }
        $this->log($d, 'terminate_deferred', $side, null, null, null, ['reason' => mb_substr($reason, 0, 255)]);
        Log::warning('delegation.terminate_deferred_until_publish_done', ['delegation_id' => $d->id, 'status' => $d->status, 'reason' => $reason]);
    }

    /** 发布刚结束：有「发布结束后终止」标记就终止（理由取登记时的那条） */
    private function runDeferredTerminate(object $d): void
    {
        $d = $this->find((int) $d->id);
        if (! in_array(self::FLAG_TERMINATE_AFTER_PUBLISH, Clock::decode($d->flags), true)) {
            return;
        }
        $ev = DB::table('dlg_events')->where('delegation_id', $d->id)->where('event', 'terminate_deferred')->orderByDesc('seq')->first();
        $reason = (string) (Clock::decode($ev->payload_json ?? null)['reason'] ?? '服务商身份或合作已结束');
        try {
            $this->terminate($d, 'system', 0, $reason, true);
        } catch (Throwable $e) {
            Log::error('delegation.deferred_terminate_failed', ['delegation_id' => $d->id, 'status' => $d->status, 'error' => $e->getMessage()]);

            return;
        }
        $this->dropFlag((int) $d->id, self::FLAG_TERMINATE_AFTER_PUBLISH);
    }

    private function dropFlag(int $id, string $flag): void
    {
        $flags = array_values(array_diff(Clock::decode(DB::table('dlg_delegations')->where('id', $id)->value('flags')), [$flag]));
        DB::table('dlg_delegations')->where('id', $id)->update(['flags' => json_encode($flags)]);
    }

    /** 发布中的单子：从什么时候开始、过了多久、超没超时（不调沙箱，列表 / 详情都可以用） */
    public function publishingInfo(object $d): ?array
    {
        if ($d->status !== Status::PUBLISHING) {
            return null;
        }
        $pub = DB::table('dlg_publishes')->where('delegation_id', $d->id)->where('status', 'PUBLISHING')->orderByDesc('id')->first();
        $since = $pub->created_at
            ?? DB::table('dlg_events')->where('delegation_id', $d->id)->where('to_status', Status::PUBLISHING)->orderByDesc('seq')->value('created_at')
            ?? $d->updated_at;
        $minutes = $since !== null ? max(0, intdiv(Clock::now()->getTimestamp() - CarbonImmutable::parse((string) $since, Clock::TZ)->getTimestamp(), 60)) : 0;
        $limit = (int) config('delegation.publishing_stuck_minutes', 120);

        return [
            'since' => self::iso($since), 'minutes' => $minutes, 'stuck_after_minutes' => $limit, 'timed_out' => $minutes >= $limit,
            'task_id' => $pub->installer_task_id ?? null, 'sandbox_state' => $d->sandbox_state,
        ];
    }

    /**
     * 能不能终止卡住的发布：发布任务已经结束（沙箱报的不再是 PUBLISHING），或者超过 publishing_stuck_minutes。
     * 任务还在正常跑、也没超时 → 不许（终止会让生产上发了一半的东西没人管）。
     *
     * @return array<string, mixed> publishingInfo + task_state（沙箱此刻报的状态；查不到为 UNKNOWN）、task_ended、allowed
     */
    public function forceTerminateCheck(object $d): array
    {
        $this->expect($d, [Status::PUBLISHING]);
        $info = (array) $this->publishingInfo($d);
        try {
            $state = strtoupper((string) (((array) $this->sandbox->gateway()->status((int) $d->id))['state'] ?? ''));
        } catch (Throwable) {
            $state = '';
        }
        $ended = $state !== '' && $state !== 'PUBLISHING';

        return $info + ['task_state' => $state !== '' ? $state : 'UNKNOWN', 'task_ended' => $ended, 'allowed' => $ended || $info['timed_out']];
    }

    public function pendingForceTerminate(int $delegationId): ?array
    {
        $r = DB::table('pt_admin_requests')->where('action', self::FORCE_TERMINATE_ACTION)->where('target_type', 'delegation')
            ->where('target_id', (string) $delegationId)->where('status', 'PENDING')->orderByDesc('id')->first();

        return $r !== null ? DualReview::shape($r) : null;
    }

    /** 平台发起「终止卡住的发布」（双人：发起人 ≠ 复核人，复核人在 /admin/reviews 或委托监管页通过后才执行） */
    public function requestForceTerminate(\Illuminate\Http\Request $r, object $d, string $reason): array
    {
        $check = $this->forceTerminateCheck($d);
        if (! $check['allowed']) {
            throw new PartnerException('PUBLISH_STILL_RUNNING', '发布任务还在进行，且未超过 '.$check['stuck_after_minutes'].' 分钟，请等发布结束或超时后再终止', 409, $check);
        }
        $rid = app(DualReview::class)->request($r, self::FORCE_TERMINATE_ACTION, 'delegation', (string) $d->id,
            ['delegation_id' => (int) $d->id, 'delegation_no' => (string) $d->no, 'reason' => $reason, 'task_state' => $check['task_state'], 'minutes' => $check['minutes']], $reason);
        $this->log($d, 'force_terminate_requested', 'platform', DualReview::realUser($r), null, null, ['reason' => $reason, 'review_id' => $rid, 'task_state' => $check['task_state'], 'minutes' => $check['minutes']]);

        return ['review' => DualReview::shape($rid), 'check' => $check];
    }

    /**
     * 双人复核通过后执行（DualReview 执行器 DELEGATION_FORCE_TERMINATE）：
     *  1. 先按沙箱最新状态同步一次——任务其实已结束的，按正常路径落到 PUBLISHED / PUBLISH_FAILED；
     *  2. 落到 PUBLISH_FAILED → 平台终止；落到 PUBLISHED / 验收 → 发布已成功，不替企业终止（返回 terminated=false，要终止请走普通终止）；
     *  3. 仍是 PUBLISHING 且已超时 → 放弃这次发布（dlg_publishes 记 ABANDONED、打 publish_abandoned 标记）并终止；没超时 → 409，单子保持待审。
     *
     * @return array<string, mixed>
     */
    public function forceTerminatePublishing(object $d, int $reviewer, int $requester, string $reason): array
    {
        DualReview::assertReviewers($requester, $reviewer, false);
        $this->syncSandboxState($d);
        $d = $this->find((int) $d->id);
        if ($d->status === Status::PUBLISH_FAILED) {
            $d = $this->terminate($d, 'platform', $reviewer, $reason, true);

            return ['terminated' => true, 'status' => (string) $d->status, 'path' => 'publish_failed'];
        }
        if ($d->status !== Status::PUBLISHING) {
            return ['terminated' => false, 'status' => (string) $d->status, 'message' => '发布已经结束（'.$d->status.'），不再是卡住的单子；如仍要终止请用普通「强制终止」'];
        }
        $check = $this->forceTerminateCheck($d);
        if (! $check['allowed']) {
            throw new PartnerException('PUBLISH_STILL_RUNNING', '发布任务还在进行，且未超过 '.$check['stuck_after_minutes'].' 分钟', 409, $check);
        }
        DB::table('dlg_publishes')->where('delegation_id', $d->id)->where('status', 'PUBLISHING')->update(['status' => 'ABANDONED', 'updated_at' => now()]);
        $flags = array_values(array_unique(array_merge(array_diff(Clock::decode($d->flags), [self::FLAG_TERMINATE_AFTER_PUBLISH]), [self::FLAG_PUBLISH_ABANDONED])));
        $d = $this->transition($d, Status::TERMINATED, 'platform', $reviewer, [
            'terminated_at' => now(), 'terminated_by' => 'PLATFORM', 'terminated_reason' => mb_substr($reason, 0, 255), 'flags' => json_encode($flags),
        ], 'terminated', ['reason' => $reason, 'publish_abandoned' => true, 'task_state' => $check['task_state'], 'minutes' => $check['minutes'], 'requested_by' => $requester], true);
        Log::warning('delegation.publish_abandoned', ['delegation_id' => $d->id, 'task_state' => $check['task_state'], 'minutes' => $check['minutes']]);
        $this->emit($d, 'delegation.terminated', ['by' => 'PLATFORM', 'reason' => $reason]);
        $this->notifyPartner($d, 'delegation.terminated', '委托 '.$d->no.' 已终止', $reason);
        $this->notifyCustomer($d, 'delegation.terminated', '委托 '.$d->no.' 已由平台终止', $reason.'（发布任务长时间未结束，已放弃这次发布；如生产上有发布了一半的内容，平台会联系你核对）');
        $this->finalize($d);

        return ['terminated' => true, 'status' => Status::TERMINATED, 'path' => 'abandoned', 'task_state' => $check['task_state']];
    }

    // ================================================================ 公共

    /**
     * 唯一的改状态入口：校验跳转表 + 乐观锁。$final=true 时同时登记退出义务结清。
     *
     * @param  array<string, mixed>  $extra
     */
    public function transition(object $d, string $to, string $side, ?int $userId, array $extra, string $event, array $payload = [], bool $final = false): object
    {
        $from = (string) $d->status;
        if (! Status::can($from, $to)) {
            throw PartnerException::stateConflict($from, Status::TRANSITIONS[$from] ?? []);
        }
        $n = DB::table('dlg_delegations')->where('id', $d->id)->where('status', $from)
            ->update($extra + ['status' => $to, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
        if ($n === 0) {
            $now = (string) DB::table('dlg_delegations')->where('id', $d->id)->value('status');
            throw PartnerException::stateConflict($now, Status::TRANSITIONS[$now] ?? [], '委托单状态刚刚被别人改了，请刷新');
        }
        $d = $this->find((int) $d->id);
        $this->log($d, $event, $side, $userId, $from, $to, $payload);
        // W4（契约 16 跨包）：状态一变就告诉网关（作废上下文缓存、更新「企业有生效委托」标记）；失败不影响业务
        $this->gateway->changed((int) $d->id, 'status:'.$to);

        return $d;
    }

    /** 进入终态后的收尾：释放权益、解设计锁、收回授权、结清退出义务。全部幂等 */
    public function finalize(object $d): void
    {
        $d = $this->find((int) $d->id);
        $sid = (int) $d->partner_subject_id;
        if ($d->accepted_at !== null) {
            try {
                $this->entitlements->release($sid, 'p_concurrent_delegations', 'dlg:'.$d->id);
                foreach (DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->pluck('user_id') as $uid) {
                    $this->releaseStaffSeat($sid, (int) $uid, (int) $d->id);
                }
            } catch (Throwable $e) {
                Log::warning('delegation.release_failed', ['delegation_id' => $d->id, 'error' => $e->getMessage()]);
            }
        }
        $this->locks->unlock((int) $d->id);
        $this->access->touch((int) $d->id);
        foreach (['accept', 'rate'] as $k) {
            if ($k !== 'rate') {
                $this->notifier->resolveTodo('dlg:'.$d->id.':'.$k);
            }
        }
        if ($d->membership_id !== null) {
            try {
                app(PartnerLifecycle::class)->resolveObligationByRef((int) $d->membership_id, 'DELEGATION', 'dlg:'.$d->id, '委托 '.$d->no.' 已'.$d->status);
            } catch (Throwable $e) {
                Log::info('delegation.obligation_resolve_skipped', ['delegation_id' => $d->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function accessExpired(object $d): bool
    {
        return $d->access_expires_at !== null && CarbonImmutable::parse((string) $d->access_expires_at, Clock::TZ)->lessThanOrEqualTo(Clock::now());
    }

    public function acceptanceOver(object $d): bool
    {
        return $d->acceptance_until !== null && CarbonImmutable::parse((string) $d->acceptance_until, Clock::TZ)->lessThanOrEqualTo(Clock::now());
    }

    public function dataRollbackOpen(object $d): bool
    {
        if (in_array((string) $d->status, Status::DATA_ROLLBACK, true)) {
            return ! ($d->status === Status::ACCEPTANCE && $this->acceptanceOver($d));
        }
        if ($d->status === Status::TERMINATED && $d->terminated_at !== null) {
            return CarbonImmutable::parse((string) $d->terminated_at, Clock::TZ)->addDays((int) config('delegation.data_rollback_after_terminate_days', 14))->greaterThan(Clock::now());
        }

        return false;
    }

    /** 时间线（dlg_events）+ P4 用的进程内事件 */
    public function log(object $d, string $event, string $side, ?int $userId, ?string $from = null, ?string $to = null, array $payload = []): void
    {
        for ($i = 0; $i < 3; $i++) {
            $seq = (int) DB::table('dlg_events')->where('delegation_id', $d->id)->max('seq') + 1;
            $n = DB::table('dlg_events')->insertOrIgnore([
                'delegation_id' => $d->id, 'seq' => $seq, 'actor_side' => $side, 'actor_user_id' => $userId, 'event' => mb_substr($event, 0, 48),
                'from_status' => $from, 'to_status' => $to, 'payload_json' => $payload !== [] ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null, 'created_at' => now(),
            ]);
            if ($n > 0) {
                return;
            }
        }
    }

    /** P4 §9 公共字段 + 业务字段；event_uid 由业务键拼出，重放不重复计分 */
    public function emit(object $d, string $name, array $extra, ?string $uidSuffix = null): void
    {
        $role = null;
        if ($d->membership_id !== null) {
            $role = DB::table('pt_memberships')->where('id', $d->membership_id)->value('role_type_code');
        }
        $uid = $name.':'.$d->id.($uidSuffix !== null ? ':'.$uidSuffix : (str_contains($name, 'reviewed') || str_contains($name, 'submitted') || str_contains($name, 'rejected') ? ':'.$d->round.':'.$d->version : ''));
        try {
            PartnerEvents::emit($name, [
                'event_uid' => $uid, 'event_name' => $name, 'occurred_at' => Clock::now()->toIso8601String(),
                'partner_id' => (int) $d->partner_subject_id, 'subject_id' => (int) $d->partner_subject_id, 'membership_id' => $d->membership_id !== null ? (int) $d->membership_id : null,
                'role_code' => $role, 'client_company_id' => (int) $d->customer_company_id, 'ref_type' => 'delegation', 'ref_id' => (int) $d->id,
                'delegation_id' => (int) $d->id, 'delegation_no' => (string) $d->no,
            ] + $extra, $uid);
        } catch (Throwable $e) {
            Log::warning('delegation.emit_failed', ['event' => $name, 'error' => $e->getMessage()]);
        }
    }

    public function customerLink(object $d): string
    {
        return 'service-provider_delegations?id='.$d->id;
    }

    public function partnerLink(object $d): string
    {
        return 'partner-center_delegations?id='.$d->id;
    }

    public function notifyPartner(object $d, string $event, string $title, string $content): void
    {
        if (! $d->partner_company_id) {
            return;
        }
        $vars = ['title' => $title, 'content' => $content, 'link' => $this->partnerLink($d), 'ref' => 'dlg:'.$d->id.':'.$event, 'no' => $d->no];
        $to = [['company_id' => (int) $d->partner_company_id, 'role' => 'PARTNER_ADMIN']];
        foreach (DB::table('dlg_staff')->where('delegation_id', $d->id)->where('side', 'partner')->where('role', 'lead')->pluck('user_id') as $uid) {
            $to[] = ['company_id' => (int) $d->partner_company_id, 'user_id' => (int) $uid];
        }
        $this->safeNotify($event, $to, $vars);
    }

    public function notifyCustomer(object $d, string $event, string $title, string $content): void
    {
        $vars = ['title' => $title, 'content' => $content, 'link' => $this->customerLink($d), 'ref' => 'dlg:'.$d->id.':'.$event, 'no' => $d->no];
        $to = [['company_id' => (int) $d->customer_company_id, 'user_id' => (int) $d->created_by]];
        $this->safeNotify($event, $to, $vars);
    }

    // ================================================================ 内部

    private function safeNotify(string $event, array $to, array $vars): void
    {
        try {
            $this->notifier->notify($event, $to, $vars, ['inbox']);
        } catch (Throwable $e) {
            Log::warning('delegation.notify_failed', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }

    private function issueEnterCode(object $d, int $userId, string $target): array
    {
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $code);
        $ttl = (int) config('delegation.enter_code_ttl', 60);
        $expires = Clock::now()->addSeconds($ttl);
        // 先登记到 users-service（换 token 只认那边），成功了才把码给前端；本地只存哈希
        $this->up->registerEnterCode((int) $d->id, $userId, $target, $hash, $ttl);
        DB::table('dlg_enter_codes')->insert([
            'code_hash' => $hash, 'delegation_id' => $d->id, 'user_id' => $userId, 'target_kind' => $target,
            'expires_at' => $expires->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($d, 'enter_code_issued', $target === 'sandbox' && DB::table('dlg_staff')->where('delegation_id', $d->id)->where('user_id', $userId)->where('side', 'customer')->exists() ? 'customer' : 'partner', $userId, null, null, ['target' => $target]);

        return ['code' => $code, 'expires_at' => $expires->toIso8601String(), 'target' => $target];
    }

    private function startSandbox(object $d): void
    {
        try {
            $r = (array) $this->sandbox->gateway()->create((int) $d->id, (int) $d->customer_company_id, Scope::modifySystemIds(Clock::decode($d->scope_json)), (bool) (Clock::decode($d->scope_json)['with_sample_data'] ?? false));
            DB::table('dlg_delegations')->where('id', $d->id)->update([
                'sandbox_company_id' => (int) ($r['sandbox_company_id'] ?? 0) ?: null,
                'sandbox_task_id' => isset($r['task_id']) ? (string) $r['task_id'] : null,
                'sandbox_state' => 'CREATING', 'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('delegation.sandbox_create_failed', ['delegation_id' => $d->id, 'error' => $e->getMessage()]);
            try {
                $this->transition($this->find((int) $d->id), Status::PREPARE_FAILED, 'system', null, ['sandbox_state' => 'FAILED'], 'sandbox_failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            } catch (Throwable) {
            }
        }
    }

    /** 返工时重新给「修改已有系统」上设计锁（发布时已解锁） */
    private function relock(object $d): void
    {
        $ids = Scope::modifySystemIds(Clock::decode($d->scope_json));
        if ($ids !== []) {
            $this->locks->lock((int) $d->id, (int) $d->customer_company_id, $ids);
        }
    }

    private function lastApprovedSubmission(object $d): object
    {
        $sub = DB::table('dlg_submissions')->where('delegation_id', $d->id)->where('status', 'approved')->orderByDesc('id')->first();
        if ($sub === null) {
            throw PartnerException::stateConflict((string) $d->status, [], '没有审核通过的提交');
        }

        return $sub;
    }

    /** @param list<string> $allowed */
    private function expect(object $d, array $allowed): void
    {
        if (! in_array((string) $d->status, $allowed, true)) {
            throw PartnerException::stateConflict((string) $d->status, $allowed);
        }
    }

    /** @return array<string, mixed> 合作关系（D 包）；没有有效合作 → 412 */
    public function assertPartnerSelectable(int $companyId, int $subjectId): array
    {
        $subject = $this->directory->subject($subjectId);
        if ($subject === null) {
            throw PartnerException::notFound('服务商不存在');
        }
        if ((int) ($subject['company_id'] ?? 0) === $companyId) {
            throw PartnerException::validation(['partner_subject_id' => ['不能委托给自己的企业']]);
        }
        $rel = app(Cooperations::class)->relation($companyId, $subjectId);
        if (empty($rel['active'])) {
            throw PartnerException::eligibilityNotMet([['key' => 'cooperation', 'name' => '与该服务商有生效中的合作', 'required' => true, 'actual' => false, 'passed' => false, 'guide_url' => '/service-provider/cooperations']]);
        }

        return $rel;
    }

    /** @param list<string> $types */
    private function resolveMembership(int $subjectId, array $types, ?int $membershipId): int
    {
        $caps = [];
        if (Scope::needsSandbox($types)) {
            $caps[] = 'CAP_DELEGATE_BUILD';
        }
        if (Scope::hasData($types)) {
            $caps[] = 'CAP_DELEGATE_DATA';
        }
        $candidates = [];
        foreach ($this->directory->memberships($subjectId) as $m) {
            $ok = true;
            foreach ($caps as $c) {
                $ok = $ok && in_array($c, $m['effective_capabilities'], true);
            }
            if ($ok) {
                $candidates[] = (int) $m['id'];
            }
        }
        if ($membershipId !== null && in_array($membershipId, $candidates, true)) {
            return $membershipId;
        }
        if ($membershipId !== null) {
            // 指定的身份不属于该伙伴或没有能力
            foreach ($caps as $c) {
                if (DB::table('pt_memberships')->where('id', $membershipId)->where('subject_id', $subjectId)->exists()) {
                    $this->directory->assertCan($membershipId, $c);
                }
            }
        }
        if ($candidates === []) {
            throw PartnerException::capabilityDenied($caps[0] ?? 'CAP_DELEGATE_BUILD', $membershipId, [], '该服务商没有可以接这类委托的身份（能力被关闭或身份受限）');
        }

        return $candidates[0];
    }

    /**
     * 伙伴能指派的人：本伙伴企业团队里登记过可接委托角色的人，或伙伴超管本人。
     *
     * @param  list<array<string, mixed>>  $staff
     * @return list<array{user_id:int, role:string, display_name:?string}>
     */
    private function validateStaff(object $d, array $subject, int $userId, array $staff): array
    {
        $companyId = (int) ($subject['company_id'] ?? 0);
        $roles = array_keys((array) config('delegation.role_targets', []));
        $out = [];
        foreach ($staff as $i => $s) {
            $uid = (int) (is_array($s) ? ($s['user_id'] ?? 0) : 0);
            $role = (string) (is_array($s) ? ($s['role'] ?? '') : '');
            if ($uid <= 0 || ! in_array($role, $roles, true)) {
                throw PartnerException::validation(["staff.$i" => ['成员或委托内角色不对']]);
            }
            $out[$uid] = ['user_id' => $uid, 'role' => $role, 'display_name' => null];
        }
        if ($out === []) {
            throw PartnerException::validation(['staff' => ['至少指派一个人']]);
        }
        if ($d->max_staff !== null && count($out) > (int) $d->max_staff) {
            throw PartnerException::validation(['staff' => ['客户限定最多 '.$d->max_staff.' 人进入']]);
        }
        $registered = DB::table('pt_company_staff')->where('company_id', $companyId)->whereIn('role', (array) config('delegation.assignable_roles', []))
            ->whereIn('user_id', array_keys($out))->get(['user_id', 'display_name']);
        $names = [];
        foreach ($registered as $r) {
            $names[(int) $r->user_id] = $r->display_name;
        }
        $selfSuper = in_array('SUPER_ADMIN', (array) request()->attributes->get('partner_staff_roles', []), true);
        foreach ($out as $uid => &$row) {
            if (! array_key_exists($uid, $names) && ! ($selfSuper && $uid === $userId)) {
                throw PartnerException::validation(['staff' => ['用户 '.$uid.' 不是本伙伴团队里可接委托的成员（请先在「团队分工」里指派）']]);
            }
            $row['display_name'] = $names[$uid] ?? null;
        }
        unset($row);

        return array_values($out);
    }

    /** @param list<array{user_id:int, role:string, display_name:?string}> $staff */
    private function replaceStaff(int $delegationId, array $staff, int $by): void
    {
        $keep = [];
        foreach ($staff as $s) {
            $keep[] = $s['user_id'];
            $exists = DB::table('dlg_staff')->where('delegation_id', $delegationId)->where('user_id', $s['user_id'])->where('side', 'partner')->first();
            if ($exists) {
                DB::table('dlg_staff')->where('id', $exists->id)->update(['role' => $s['role'], 'display_name' => $s['display_name'] ?? $exists->display_name, 'status' => 'active', 'assigned_by' => $by, 'updated_at' => now()]);
            } else {
                DB::table('dlg_staff')->insert(['delegation_id' => $delegationId, 'user_id' => $s['user_id'], 'side' => 'partner', 'role' => $s['role'],
                    'display_name' => $s['display_name'], 'status' => 'active', 'assigned_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('dlg_staff')->where('delegation_id', $delegationId)->where('side', 'partner')->whereNotIn('user_id', $keep ?: [0])
            ->update(['status' => 'removed', 'updated_at' => now()]);
    }

    /** @param list<int> $userIds 接受时改状态失败：除非别的并发请求已经接受成功，否则把这次占的同时委托数和席位还回去 */
    private function releaseAfterLostAccept(int $delegationId, int $subjectId, array $userIds): void
    {
        $now = DB::table('dlg_delegations')->where('id', $delegationId)->first(['accepted_at']);
        if ($now !== null && $now->accepted_at !== null) {
            return;
        }
        try {
            $this->entitlements->release($subjectId, 'p_concurrent_delegations', 'dlg:'.$delegationId);
            foreach ($userIds as $uid) {
                $this->releaseStaffSeat($subjectId, $uid, $delegationId);
            }
        } catch (Throwable $e) {
            Log::warning('delegation.release_after_lost_accept_failed', ['delegation_id' => $delegationId, 'error' => $e->getMessage()]);
        }
    }

    /** 席位按「人」计：这个人不在本伙伴任何在途委托里了才归还 */
    private function releaseStaffSeat(int $subjectId, int $userId, int $exceptDelegationId): void
    {
        $still = DB::table('dlg_staff as s')->join('dlg_delegations as d', 'd.id', '=', 's.delegation_id')
            ->where('d.partner_subject_id', $subjectId)->where('s.user_id', $userId)->where('s.side', 'partner')->where('s.status', 'active')
            ->where('d.id', '!=', $exceptDelegationId)->whereIn('d.status', Status::OPEN)->exists();
        if (! $still) {
            $this->entitlements->release($subjectId, 'p_delegation_staff', 'dlg-staff:'.$userId);
        }
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function draftFields(int $companyId, array $in): array
    {
        $types = array_values(array_intersect(Scope::TYPES, array_map('strval', (array) ($in['types'] ?? []))));
        if ($types === []) {
            throw PartnerException::validation(['types' => ['请选择委托类型']]);
        }
        if (Scope::needsSandbox($types) && ! (bool) config('partner.sandbox_enabled', false)) {
            throw PartnerException::featureDisabled('sandbox');
        }
        $scope = Scope::normalize($in['scope'] ?? [], $types);
        $deliver = $this->parseTime($in['deliver_by'] ?? null, 'deliver_by');
        $access = $this->parseTime($in['access_expires_at'] ?? null, 'access_expires_at');
        $payer = strtoupper((string) ($in['ai_payer'] ?? config('delegation.default_ai_payer', 'PARTNER'))) === 'CUSTOMER' ? 'CUSTOMER' : 'PARTNER';
        $cap = $payer === 'CUSTOMER' ? (isset($in['ai_cap_points']) && $in['ai_cap_points'] !== null ? max(0, (int) $in['ai_cap_points']) : (int) config('delegation.default_customer_ai_cap', 2000)) : null;
        $reviewers = array_values(array_unique(array_filter(array_map('intval', (array) ($in['reviewer_user_ids'] ?? [])), static fn ($v) => $v > 0)));
        if (count($reviewers) > 3) {
            throw PartnerException::validation(['reviewer_user_ids' => ['审核人最多 3 人']]);
        }
        $files = array_values(array_unique(array_filter(array_map('intval', (array) ($in['attachment_file_ids'] ?? [])), static fn ($v) => $v > 0)));

        return [
            'partner_subject_id' => max(0, (int) ($in['partner_subject_id'] ?? 0)),
            'membership_id' => isset($in['membership_id']) && (int) $in['membership_id'] > 0 ? (int) $in['membership_id'] : null,
            'template_code' => isset($in['template_code']) ? mb_substr((string) $in['template_code'], 0, 16) : null,
            'types' => json_encode($types),
            'scope_json' => json_encode($scope, JSON_UNESCAPED_UNICODE),
            'accept_hours' => max(1, min(168, (int) ($in['accept_hours'] ?? config('delegation.accept_hours', 24)))),
            'first_enter_hours' => max(1, min(336, (int) ($in['first_enter_hours'] ?? config('delegation.first_enter_hours', 48)))),
            'deliver_by' => $deliver?->format('Y-m-d H:i:s'),
            'access_expires_at' => $access?->format('Y-m-d H:i:s'),
            'ai_payer' => $payer,
            'ai_cap_points' => $cap,
            'max_staff' => isset($in['max_staff']) && (int) $in['max_staff'] > 0 ? min(200, (int) $in['max_staff']) : null,
            'reviewer_user_ids' => json_encode($reviewers),
            'requirement_md' => mb_substr((string) ($in['requirement_md'] ?? ''), 0, 20000),
            'attachment_file_ids' => json_encode(array_slice($files, 0, 20)),
        ];
    }

    private function parseTime(mixed $v, string $field): ?CarbonImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v, Clock::TZ)->setTimezone(Clock::TZ);
        } catch (Throwable) {
            throw PartnerException::validation([$field => ['时间格式不对']]);
        }
    }

    public static function iso(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : CarbonImmutable::parse((string) $v, Clock::TZ)->toIso8601String();
    }
}
