<?php

namespace App\Modules\Referral\Http\Controllers;

use App\Modules\Core\Services\DualReview;
use App\Modules\Coop\Support\Mask;
use App\Modules\Referral\Admin\Anomalies;
use App\Modules\Referral\Admin\Governance;
use App\Modules\Referral\Binding\Ports\CentralPort;
use App\Modules\Referral\Codes\SubjectGate;
use App\Modules\Referral\Contracts\ReferralStats;
use App\Modules\Referral\Stats\ReferralStatsService;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 平台端「推荐归属」（partner.admin：网关只转发平台企业管理员）：
 *   按企业 / 按服务商查归属；改绑 / 解绑申请与双人复核（含企业的更换申请）；异常看板（只标记）；某服务商的漏斗。
 */
final class AdminController
{
    public function __construct(private readonly Governance $gov) {}

    public function bindings(Request $r, CentralPort $central): JsonResponse
    {
        $size = max(1, min(100, (int) $r->query('page_size', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $q = DB::table('pr_bindings')
            ->when($r->query('company_id'), fn ($x, $v) => $x->where('company_id', (int) $v))
            ->when($r->query('subject_id'), fn ($x, $v) => $x->where('subject_id', (int) $v))
            ->when($r->query('status'), fn ($x, $v) => $x->whereIn('status', explode(',', strtoupper((string) $v))));
        if ($kw = trim((string) $r->query('partner_keyword', ''))) {
            $q->whereIn('subject_id', $this->subjectIdsLike($kw));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('bound_at')->forPage($page, $size)->get();
        $names = $this->companyNames($central, $rows->pluck('company_id')->map(fn ($v) => (int) $v)->all());

        return Api::ok(['items' => $rows->map(fn ($b) => $this->row($b, $names))->all(), 'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    public function binding(Request $r, CentralPort $central, int $companyId): JsonResponse
    {
        $b = DB::table('pr_bindings')->where('company_id', $companyId)->first();
        $names = $this->companyNames($central, [$companyId]);
        $user = null;
        if ($b && $b->user_id) {
            try {
                $u = $central->user((int) $b->user_id);
                $user = $u ? ['id' => (int) $u['id'], 'name' => $u['name'], 'mobile' => Mask::mobile($u['mobile']), 'created_at' => $u['created_at']] : null;
            } catch (Throwable) {
                $user = ['id' => (int) $b->user_id];
            }
        }
        $ticket = $b && $b->ticket_id ? DB::table('pr_tickets')->where('id', $b->ticket_id)->first(['issued_at', 'attached_at', 'consumed_at', 's', 'code_id']) : null;
        $changes = DB::table('pr_binding_changes')->where('company_id', $companyId)->orderByDesc('id')->limit(50)->pluck('id')
            ->map(fn ($id) => $this->gov->shape((int) $id))->all();
        $rejected = DB::table('pr_tickets')->where('company_id', $companyId)->where('status', 'REJECTED')->orderByDesc('id')->limit(10)
            ->get(['id', 'subject_id', 'reject_reason', 'consumed_at'])->map(fn ($t) => ['ticket_id' => (int) $t->id, 'subject_id' => (int) $t->subject_id,
                'subject_name' => SubjectGate::displayName((int) $t->subject_id), 'reason' => $t->reject_reason, 'at' => $t->consumed_at])->all();

        return Api::ok([
            'company_id' => $companyId, 'company_name' => $names[$companyId] ?? ('企业 #'.$companyId),
            'binding' => $b ? $this->row($b, $names) : null, 'creator' => $user,
            'ticket' => $ticket ? ['issued_at' => $ticket->issued_at, 'attached_at' => $ticket->attached_at, 'consumed_at' => $ticket->consumed_at, 's' => $ticket->s,
                'code' => DB::table('pr_codes')->where('id', $ticket->code_id)->value('code')] : null,
            'changes' => $changes, 'rejections' => $rejected,
        ]);
    }

    public function changes(Request $r, CentralPort $central): JsonResponse
    {
        $q = DB::table('pr_binding_changes')->whereIn('source', ['platform', 'company'])
            ->when($r->query('status'), fn ($x, $v) => $x->whereIn('status', explode(',', strtoupper((string) $v))))
            ->when($r->query('company_id'), fn ($x, $v) => $x->where('company_id', (int) $v));
        $total = (clone $q)->count();
        $size = max(1, min(100, (int) $r->query('page_size', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $ids = $q->orderByDesc('id')->forPage($page, $size)->pluck('id');
        $items = $ids->map(fn ($id) => $this->gov->shape((int) $id))->all();
        $names = $this->companyNames($central, array_map(fn ($i) => (int) $i['company_id'], $items));
        foreach ($items as &$i) {
            $i['company_name'] = $names[$i['company_id']] ?? ('企业 #'.$i['company_id']);
            $i['can_review'] = $i['status'] === 'PENDING';
        }
        unset($i);

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $size, 'me' => DualReview::realUser($r)]);
    }

    public function request(Request $r): JsonResponse
    {
        $to = $r->input('to_subject_id');

        return Api::ok($this->gov->request($r, DualReview::realUser($r), (int) $r->input('company_id', 0), (string) $r->input('action', ''),
            $to !== null && $to !== '' ? (int) $to : null, (string) $r->input('reason', '')));
    }

    public function approve(Request $r, int $id): JsonResponse
    {
        $to = $r->input('to_subject_id');

        return Api::ok($this->gov->approve($r, $id, DualReview::realUser($r), $r->input('note') !== null ? (string) $r->input('note') : null,
            $r->input('action') !== null ? (string) $r->input('action') : null, $to !== null && $to !== '' ? (int) $to : null));
    }

    public function reject(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->gov->reject($r, $id, DualReview::realUser($r), $r->input('note') !== null ? (string) $r->input('note') : null));
    }

    public function anomalies(Request $r, Anomalies $a): JsonResponse
    {
        return Api::ok(['days' => (int) $r->query('days', 7), 'items' => $a->list((int) $r->query('days', 7))]);
    }

    public function funnel(Request $r, ReferralStats $stats): JsonResponse
    {
        $sid = (int) $r->query('subject_id', 0);
        $from = (string) $r->query('from', now()->subDays(29)->toDateString());
        $to = (string) $r->query('to', now()->toDateString());
        [$f, $t] = ReferralStatsService::range($from, $to);

        return Api::ok(['subject_id' => $sid, 'from' => $f->toDateString(), 'to' => $t->toDateString()] + $stats->funnel($sid, $from, $to, $r->query('s') ? (string) $r->query('s') : null));
    }

    /** 改绑目标：按名称找有效会员的服务商 */
    public function subjects(Request $r): JsonResponse
    {
        $kw = trim((string) $r->query('keyword', ''));
        $ids = $kw === '' ? DB::table('pt_subjects')->where('status', '!=', 'BLACKLISTED')->orderByDesc('id')->limit(50)->pluck('id')->all() : $this->subjectIdsLike($kw);
        $out = [];
        foreach ($ids as $id) {
            if (SubjectGate::valid((int) $id)) {
                $out[] = ['subject_id' => (int) $id, 'name' => SubjectGate::displayName((int) $id)];
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return Api::ok($out);
    }

    /** @return list<int> */
    private function subjectIdsLike(string $kw): array
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $kw).'%';

        return DB::table('pt_subjects')->where('display_name', 'like', $like)->limit(200)->pluck('id')
            ->merge(DB::table('pd_listings')->where('name', 'like', $like)->limit(200)->pluck('subject_id'))
            ->merge(ctype_digit($kw) ? [(int) $kw] : [])
            ->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** @param list<int> $ids @return array<int, string> */
    private function companyNames(CentralPort $central, array $ids): array
    {
        $out = [];
        try {
            foreach ($central->companies($ids) as $id => $c) {
                $out[(int) $id] = (string) $c['name'];
            }
        } catch (Throwable) {
            // 只读库不可用：退回企业名缓存
        }
        foreach ($ids as $id) {
            $out[$id] ??= (string) (DB::table('pd_prefs')->where('company_id', $id)->value('display_name') ?: '企业 #'.$id);
        }

        return $out;
    }

    private function row(object $b, array $names): array
    {
        return [
            'id' => (int) $b->id, 'company_id' => (int) $b->company_id, 'company_name' => $names[(int) $b->company_id] ?? ('企业 #'.$b->company_id),
            'subject_id' => (int) $b->subject_id, 'partner_name' => SubjectGate::displayName((int) $b->subject_id),
            'status' => $b->status, 'source' => $b->source, 'bound_at' => $b->bound_at, 's' => $b->s,
            'effective' => $b->effective_at !== null, 'effective_at' => $b->effective_at, 'effective_basis' => $b->effective_basis,
            'cooperation_id' => $b->cooperation_id ? (int) $b->cooperation_id : null, 'changed_reason' => $b->changed_reason,
            'first_reviewer_id' => $b->first_reviewer_id ? (int) $b->first_reviewer_id : null, 'second_reviewer_id' => $b->second_reviewer_id ? (int) $b->second_reviewer_id : null,
        ];
    }
}
