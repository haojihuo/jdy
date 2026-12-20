<?php

namespace App\Modules\Referral\Admin;

use App\Modules\Core\Services\DualReview;
use App\Modules\Referral\Binding\BindingEngine;
use App\Modules\Referral\Codes\SubjectGate;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 推荐归属治理（PR3，product/18 §2.2「治理」、19 D4）：
 *   - 改绑 / 解绑：平台管理员发起（必须写原因）→ 另一位平台管理员复核通过才执行（DualReview::assertReviewers：两人不同）；全程审计；
 *   - 企业申请更换：企业超管提交（写原因，可选想换的服务商）→ 平台初审（定为改绑 / 解绑，初审人 = 第一人）→ 另一位平台管理员复核执行；
 *   - 同一企业同时只有一张待审单（open_key）。系统动作（服务商退出转孤儿）直接记 EXECUTED。
 */
class Governance
{
    public const ACTIONS = ['REBIND', 'UNBIND'];

    public function __construct(private readonly AuditLogger $audit, private readonly BindingEngine $engine) {}

    /** 平台发起改绑 / 解绑（发起人即第一审核人） */
    public function request(Request $r, int $adminId, int $companyId, string $action, ?int $toSubjectId, string $reason): array
    {
        $action = strtoupper($action);
        $this->validate($companyId, $action, $toSubjectId, $reason);
        DualReview::assertStaff($adminId);
        $b = DB::table('pr_bindings')->where('company_id', $companyId)->first();
        $id = $this->open([
            'company_id' => $companyId, 'binding_id' => $b?->id, 'action' => $action, 'from_subject_id' => $b?->subject_id, 'to_subject_id' => $action === 'REBIND' ? $toSubjectId : null,
            'reason' => mb_substr(trim($reason), 0, 500), 'source' => 'platform', 'requested_by' => $adminId, 'requested_company_id' => (int) $r->attributes->get('company_id', 0),
            'first_reviewer_id' => $adminId, 'first_reviewed_at' => now(),
        ]);
        $this->audit->log($r, 'referral.change_requested', 'company', $companyId, $b ? ['subject_id' => (int) $b->subject_id, 'status' => $b->status] : null,
            ['change_id' => $id, 'action' => $action, 'to_subject_id' => $toSubjectId], $adminId, 0, $reason);

        return $this->shape((int) $id);
    }

    /** 企业超管申请更换推荐服务商（不能自己直接解除归属） */
    public function companyRequest(Request $r, int $companyId, int $userId, string $reason, ?int $toSubjectId): array
    {
        if (mb_strlen(trim($reason)) < 4) {
            throw PartnerException::validation(['reason' => ['请写清楚申请原因（至少 4 个字）']]);
        }
        $b = DB::table('pr_bindings')->where('company_id', $companyId)->where('status', 'ACTIVE')->first();
        if ($b === null) {
            throw new PartnerException('REFERRAL_NOT_BOUND', '你的企业没有推荐服务商，不需要申请更换', 409);
        }
        if ($toSubjectId !== null && ($toSubjectId === (int) $b->subject_id || ! SubjectGate::valid($toSubjectId))) {
            throw PartnerException::validation(['to_subject_id' => ['想更换的服务商不可用']]);
        }
        $id = $this->open([
            'company_id' => $companyId, 'binding_id' => $b->id, 'action' => 'COMPANY_REQUEST', 'from_subject_id' => $b->subject_id, 'to_subject_id' => $toSubjectId,
            'reason' => mb_substr(trim($reason), 0, 500), 'source' => 'company', 'requested_by' => $userId, 'requested_company_id' => $companyId,
        ]);
        $this->audit->log($r, 'referral.company_change_requested', 'company', $companyId, ['subject_id' => (int) $b->subject_id], ['change_id' => $id, 'to_subject_id' => $toSubjectId], $userId, $companyId, $reason);

        return $this->shape((int) $id);
    }

    /**
     * 审核通过。企业申请的第一次通过 = 初审（必须给出 action，改绑还要 to_subject_id），之后再由另一位管理员复核执行；
     * 平台发起的单子由发起人以外的管理员复核执行。
     */
    public function approve(Request $r, int $changeId, int $reviewerId, ?string $note, ?string $action = null, ?int $toSubjectId = null): array
    {
        $res = DB::transaction(function () use ($r, $changeId, $reviewerId, $note, $action, $toSubjectId) {
            $c = DB::table('pr_binding_changes')->where('id', $changeId)->lockForUpdate()->first();
            if ($c === null) {
                throw new PartnerException('NOT_FOUND', '申请不存在', 404);
            }
            if ($c->status !== 'PENDING') {
                throw PartnerException::stateConflict((string) $c->status, ['PENDING'], '这张申请已经处理过了');
            }
            if ($c->action === 'COMPANY_REQUEST' && $c->first_reviewer_id === null) {
                DualReview::assertStaff($reviewerId, false);
                $act = strtoupper((string) $action);
                $to = $act === 'REBIND' ? ($toSubjectId ?? ($c->to_subject_id ? (int) $c->to_subject_id : null)) : null;
                $this->validate((int) $c->company_id, $act, $to, (string) $c->reason);
                DB::table('pr_binding_changes')->where('id', $changeId)->update(['action' => $act, 'to_subject_id' => $to, 'first_reviewer_id' => $reviewerId,
                    'first_reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'updated_at' => now()]);
                $this->audit->log($r, 'referral.change_first_review', 'company', (int) $c->company_id, null, ['change_id' => $changeId, 'action' => $act, 'to_subject_id' => $to], $reviewerId, 0, $note);

                return ['stage' => 'first_reviewed'];
            }
            DualReview::assertReviewers((int) $c->first_reviewer_id, $reviewerId, false);
            $this->validate((int) $c->company_id, (string) $c->action, $c->to_subject_id ? (int) $c->to_subject_id : null, (string) $c->reason);
            $before = DB::table('pr_bindings')->where('company_id', $c->company_id)->first();
            $bindingId = $this->execute($c, $reviewerId);
            DB::table('pr_binding_changes')->where('id', $changeId)->update(['status' => 'EXECUTED', 'second_reviewer_id' => $reviewerId, 'second_reviewed_at' => now(),
                'binding_id' => $bindingId, 'open_key' => null, 'review_note' => $note !== null ? mb_substr($note, 0, 500) : $c->review_note,
                'result' => json_encode(['binding_id' => $bindingId], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $after = DB::table('pr_bindings')->find($bindingId);
            $this->audit->log($r, 'referral.change_executed', 'company', (int) $c->company_id,
                $before ? ['subject_id' => (int) $before->subject_id, 'status' => $before->status] : null,
                ['subject_id' => (int) $after->subject_id, 'status' => $after->status, 'change_id' => $changeId, 'first_reviewer_id' => (int) $c->first_reviewer_id],
                $reviewerId, 0, (string) $c->reason);

            return ['stage' => 'executed', 'binding_id' => $bindingId, 'action' => (string) $c->action];
        });
        if (($res['stage'] ?? '') === 'executed' && $res['action'] === 'REBIND') {
            // 改绑后的联动放在事务外：自动建与新服务商的合作、关线索、发 referral.bound（uid 带新主体，不会和旧的冲突）
            $this->engine->afterBound((int) $res['binding_id'], 'rebind');
        }

        return $this->shape($changeId) + ['stage' => $res['stage']];
    }

    public function reject(Request $r, int $changeId, int $reviewerId, ?string $note): array
    {
        DB::transaction(function () use ($r, $changeId, $reviewerId, $note) {
            $c = DB::table('pr_binding_changes')->where('id', $changeId)->lockForUpdate()->first();
            if ($c === null) {
                throw new PartnerException('NOT_FOUND', '申请不存在', 404);
            }
            if ($c->status !== 'PENDING') {
                throw PartnerException::stateConflict((string) $c->status, ['PENDING'], '这张申请已经处理过了');
            }
            DB::table('pr_binding_changes')->where('id', $changeId)->update(['status' => 'REJECTED', 'open_key' => null, 'second_reviewer_id' => $reviewerId,
                'second_reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'updated_at' => now()]);
            $this->audit->log($r, 'referral.change_rejected', 'company', (int) $c->company_id, null, ['change_id' => $changeId], $reviewerId, 0, $note);
        });

        return $this->shape($changeId);
    }

    /** 执行（已在事务里、已校验两人）。返回 binding id */
    private function execute(object $c, int $reviewerId): int
    {
        $b = DB::table('pr_bindings')->where('company_id', $c->company_id)->lockForUpdate()->first();
        if ($c->action === 'UNBIND') {
            if ($b === null) {
                throw new PartnerException('REFERRAL_NOT_BOUND', '这家企业没有推荐归属', 409);
            }
            DB::table('pr_bindings')->where('id', $b->id)->update(['status' => 'UNBOUND', 'changed_reason' => mb_substr((string) $c->reason, 0, 500),
                'first_reviewer_id' => $c->first_reviewer_id, 'second_reviewer_id' => $reviewerId, 'updated_at' => now()]);

            return (int) $b->id;
        }
        $to = (int) $c->to_subject_id;
        $mid = SubjectGate::validMembership($to);
        $row = ['subject_id' => $to, 'membership_id' => $mid, 'code_id' => null, 's' => null, 'status' => 'ACTIVE', 'source' => 'platform', 'bound_at' => now(),
            'effective_at' => null, 'effective_basis' => null, 'cooperation_id' => null, 'changed_reason' => mb_substr((string) $c->reason, 0, 500),
            'first_reviewer_id' => $c->first_reviewer_id, 'second_reviewer_id' => $reviewerId, 'updated_at' => now()];
        if ($b !== null) {
            DB::table('pr_bindings')->where('id', $b->id)->update($row);

            return (int) $b->id;
        }

        return (int) DB::table('pr_bindings')->insertGetId($row + ['company_id' => $c->company_id, 'created_at' => now()]);
    }

    private function validate(int $companyId, string $action, ?int $toSubjectId, string $reason): void
    {
        if ($companyId <= 0) {
            throw PartnerException::validation(['company_id' => ['企业不对']]);
        }
        if (! in_array($action, self::ACTIONS, true)) {
            throw PartnerException::validation(['action' => ['只能是 REBIND（改绑）或 UNBIND（解绑）']]);
        }
        if (mb_strlen(trim($reason)) < 4) {
            throw PartnerException::validation(['reason' => ['请写清楚原因（至少 4 个字）']]);
        }
        $b = DB::table('pr_bindings')->where('company_id', $companyId)->first();
        if ($action === 'UNBIND') {
            if ($b === null || $b->status === 'UNBOUND') {
                throw new PartnerException('REFERRAL_NOT_BOUND', '这家企业没有可解除的推荐归属', 409);
            }

            return;
        }
        if (! $toSubjectId || ! SubjectGate::valid($toSubjectId)) {
            throw PartnerException::validation(['to_subject_id' => ['改绑的目标服务商必须是有效会员']]);
        }
        if ($b !== null && $b->status === 'ACTIVE' && (int) $b->subject_id === $toSubjectId) {
            throw PartnerException::validation(['to_subject_id' => ['已经归属这个服务商']]);
        }
        $sc = DB::table('pt_subjects')->where('id', $toSubjectId)->value('company_id');
        if ($sc !== null && (int) $sc === $companyId) {
            throw PartnerException::validation(['to_subject_id' => ['不能把企业归属给它自己']]);
        }
    }

    private function open(array $row): int
    {
        try {
            return (int) DB::table('pr_binding_changes')->insertGetId($row + ['status' => 'PENDING', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now()]);
        } catch (QueryException) {
            throw PartnerException::duplicate('这家企业已有一张待审核的归属变更申请，先处理完那一张');
        }
    }

    public function shape(int $changeId): array
    {
        $c = DB::table('pr_binding_changes')->find($changeId);
        if ($c === null) {
            return [];
        }

        return [
            'id' => (int) $c->id, 'company_id' => (int) $c->company_id, 'binding_id' => $c->binding_id ? (int) $c->binding_id : null, 'action' => $c->action,
            'from_subject_id' => $c->from_subject_id ? (int) $c->from_subject_id : null, 'from_subject_name' => $c->from_subject_id ? SubjectGate::displayName((int) $c->from_subject_id) : null,
            'to_subject_id' => $c->to_subject_id ? (int) $c->to_subject_id : null, 'to_subject_name' => $c->to_subject_id ? SubjectGate::displayName((int) $c->to_subject_id) : null,
            'reason' => $c->reason, 'source' => $c->source, 'status' => $c->status, 'requested_by' => (int) $c->requested_by,
            'first_reviewer_id' => $c->first_reviewer_id ? (int) $c->first_reviewer_id : null, 'first_reviewed_at' => $c->first_reviewed_at,
            'second_reviewer_id' => $c->second_reviewer_id ? (int) $c->second_reviewer_id : null, 'second_reviewed_at' => $c->second_reviewed_at,
            'review_note' => $c->review_note, 'created_at' => $c->created_at,
            'next_step' => $c->status !== 'PENDING' ? null : ($c->first_reviewer_id === null ? 'first_review' : 'second_review'),
        ];
    }
}
