<?php

namespace App\Modules\Referral\Http\Controllers;

use App\Modules\Referral\Admin\Governance;
use App\Modules\Referral\Codes\SubjectGate;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 企业端（「我的服务商」页顶部）：看推荐服务商；超管可以「申请更换」（进平台审核，企业不能自己解除归属，D4）。
 *   GET  /api/v1/partner/referral/company
 *   POST /api/v1/partner/referral/company/change-request {reason, to_subject_id?}
 */
final class CompanyController
{
    public function show(Request $r): JsonResponse
    {
        $cid = (int) $r->attributes->get('company_id', 0);
        $b = $cid > 0 ? DB::table('pr_bindings')->where('company_id', $cid)->where('status', 'ACTIVE')->first() : null;
        $pending = $cid > 0 ? DB::table('pr_binding_changes')->where('company_id', $cid)->where('status', 'PENDING')->first() : null;
        $last = $cid > 0 ? DB::table('pr_binding_changes')->where('company_id', $cid)->where('source', 'company')->whereIn('status', ['EXECUTED', 'REJECTED'])
            ->orderByDesc('id')->first(['status', 'review_note', 'second_reviewed_at']) : null;

        return Api::ok([
            'binding' => $b ? [
                'subject_id' => (int) $b->subject_id,
                'partner_name' => SubjectGate::displayName((int) $b->subject_id),
                'bound_at' => $b->bound_at,
                'cooperation_id' => $b->cooperation_id ? (int) $b->cooperation_id : null,
            ] : null,
            'pending_request' => $pending ? ['id' => (int) $pending->id, 'created_at' => $pending->created_at, 'source' => $pending->source, 'reason' => $pending->source === 'company' ? $pending->reason : null] : null,
            'last_request' => $last ? ['status' => $last->status, 'note' => $last->review_note, 'at' => $last->second_reviewed_at] : null,
            'can_request' => $b !== null && $pending === null && $this->isSuper($r),
        ]);
    }

    public function changeRequest(Request $r, Governance $gov): JsonResponse
    {
        if (! $this->isSuper($r)) {
            throw PartnerException::staffForbidden('只有企业超级管理员可以申请更换推荐服务商');
        }
        $to = $r->input('to_subject_id');

        return Api::ok($gov->companyRequest($r, (int) $r->attributes->get('company_id', 0), (int) $r->attributes->get('user_id', 0),
            (string) $r->input('reason', ''), $to !== null && $to !== '' ? (int) $to : null));
    }

    private function isSuper(Request $r): bool
    {
        return $r->attributes->get('role') === 'super_admin' || in_array('SUPER_ADMIN', (array) $r->attributes->get('partner_staff_roles', []), true);
    }
}
