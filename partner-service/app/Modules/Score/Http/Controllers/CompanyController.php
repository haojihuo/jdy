<?php

namespace App\Modules\Score\Http\Controllers;

use App\Modules\Score\Services\Complaints;
use App\Modules\Score\Services\Reviews;
use App\Modules\Score\Services\ScoreQuery;
use App\Modules\Score\Services\ServiceLinks;
use App\Modules\Score\Support\Ctx;
use App\Modules\Score\Support\S;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 企业端（/api/v1/partner/score/*）：看伙伴信誉、评价、投诉。
 * 跨企业隔离：评价 / 投诉 / 待评价一律按当前 X-Company-Id 过滤，别家的单子一律 404。
 */
class CompanyController
{
    public function reputation(ScoreQuery $q, int $sid): JsonResponse
    {
        if (! DB::table('pt_subjects')->where('id', $sid)->exists()) {
            throw PartnerException::notFound('服务商不存在');
        }

        return Api::ok($q->reputation($sid));
    }

    public function partnerReviews(Request $r, Reviews $svc, int $sid): JsonResponse
    {
        $q = DB::table('ps_reviews')->where('subject_id', $sid)->where('status', 'PUBLISHED')->orderByDesc('id');
        if ($tag = $r->input('tag')) {
            $q->where('tags', 'like', '%'.str_replace(['%', '_'], '', (string) $tag).'%');
        }

        return Api::ok(Ctx::paged($q, $r, fn ($x) => $svc->view($x, 'public')));
    }

    public function tasks(Request $r, Reviews $svc): JsonResponse
    {
        $cid = Ctx::company($r);
        DB::table('ps_review_tasks')->where('client_company_id', $cid)->where('status', 'OPEN')->where('due_at', '<', now())->update(['status' => 'EXPIRED', 'updated_at' => now()]);
        $rows = DB::table('ps_review_tasks')->where('client_company_id', $cid)->where('status', 'OPEN')->orderBy('due_at')->limit(200)->get();

        return Api::ok($rows->map(fn ($t) => $svc->taskView($t))->all());
    }

    /** ?target=coop:<id>|delegation:<id>：D、F 的页面跳过来直接打开对应表单 */
    public function resolve(Request $r, Reviews $reviews): JsonResponse
    {
        $target = (string) $r->input('target', '');
        if (! preg_match('/^(coop|delegation):([\w\-]{1,64})$/', $target, $mm)) {
            throw PartnerException::validation(['target' => ['格式：coop:<id> 或 delegation:<id>']]);
        }
        $cid = Ctx::company($r);
        $link = ServiceLinks::find($mm[1], $mm[2]);
        if ($link === null || (int) $link->client_company_id !== $cid) {
            throw PartnerException::notFound('没有找到这条合作 / 委托');
        }
        $task = DB::table('ps_review_tasks')->where('link_id', $link->id)->where('client_company_id', $cid)->orderByDesc('id')->first();
        $existing = DB::table('ps_reviews')->where('client_company_id', $cid)->where('subject_id', $link->subject_id)
            ->where('trigger_ref', $link->ref_id)->orderByDesc('id')->value('id');
        $review = ['allowed' => false, 'reason' => null, 'task_id' => $task->id ?? null, 'existing_review_id' => $existing ? (int) $existing : null];
        if ($existing) {
            $review['reason'] = '已经评价过了';
        } elseif ($task === null) {
            $review['reason'] = $mm[1] === 'delegation' ? '委托验收通过后才能评价' : '合作结束（或长期合作满 180 天）后才能评价';
        } elseif ($task->status !== 'OPEN' || S::parse($task->due_at) < S::now()) {
            $review['reason'] = '评价已过期（触发后 30 天内可评）';
        } elseif (! Reviews::canAct(Ctx::role($r), Ctx::user($r), $link)) {
            $review['reason'] = '只有企业超管、管理员或对接人能评价';
        } else {
            [$ok, $why] = $reviews->eligible($link);
            $review['allowed'] = $ok;
            $review['reason'] = $why;
        }
        $open = DB::table('ps_complaints')->where('client_company_id', $cid)->where('subject_id', $link->subject_id)->whereIn('status', Complaints::OPEN)->orderByDesc('id')->value('complaint_no');
        $complainable = ServiceLinks::canComplain($link);
        $canAct = Complaints::canFile($link, Ctx::role($r), Ctx::user($r));

        return Api::ok([
            'target' => $target, 'kind' => $mm[1], 'ref_id' => $mm[2], 'subject_id' => (int) $link->subject_id, 'partner_name' => S::subjectName((int) $link->subject_id),
            'membership_id' => $link->membership_id ? (int) $link->membership_id : null, 'link_status' => $link->status, 'review' => $review,
            'complaint' => ['allowed' => $complainable && $canAct, 'reason' => ! $complainable ? '合作结束已超过 90 天，不能再投诉' : (! $canAct ? '只有企业超管、管理员或对接人能投诉' : null), 'open_complaint_no' => $open],
        ]);
    }

    public function createReview(Request $r, Reviews $svc): JsonResponse
    {
        $row = $svc->create(Ctx::company($r), Ctx::user($r), Ctx::role($r), $r->all());

        return Api::ok($svc->view($row, 'company', self::viewer($r)));
    }

    public function updateReview(Request $r, Reviews $svc, int $id): JsonResponse
    {
        return Api::ok($svc->view($svc->update(Ctx::company($r), Ctx::user($r), Ctx::role($r), $id, $r->all()), 'company', self::viewer($r)));
    }

    public function appendReview(Request $r, Reviews $svc, int $id): JsonResponse
    {
        return Api::ok($svc->view($svc->append(Ctx::company($r), $id, (string) $r->input('content', ''), Ctx::user($r), Ctx::role($r)), 'company', self::viewer($r)));
    }

    public function myReviews(Request $r, Reviews $svc): JsonResponse
    {
        $q = DB::table('ps_reviews')->where('client_company_id', Ctx::company($r))->orderByDesc('id');

        $viewer = self::viewer($r);

        return Api::ok(Ctx::paged($q, $r, fn ($x) => $svc->view($x, 'company', $viewer)));
    }

    /** 发起投诉时可选的对象：本企业合作过 / 委托过的服务商 */
    public function complaintTargets(Request $r, Complaints $svc): JsonResponse
    {
        return Api::ok($svc->targets(Ctx::company($r), Ctx::user($r), Ctx::role($r)));
    }

    public function createComplaint(Request $r, Complaints $svc): JsonResponse
    {
        return Api::ok($svc->view($svc->create(Ctx::company($r), Ctx::user($r), Ctx::role($r), $r->all()), 'company', true, self::viewer($r)));
    }

    public function complaints(Request $r, Complaints $svc): JsonResponse
    {
        $q = DB::table('ps_complaints')->where('client_company_id', Ctx::company($r))->orderByDesc('id');
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }

        $viewer = self::viewer($r);

        return Api::ok(Ctx::paged($q, $r, fn ($x) => $svc->view($x, 'company', false, $viewer)));
    }

    public function complaint(Request $r, Complaints $svc, string $no): JsonResponse
    {
        return Api::ok($svc->view($svc->ownedByCompany(Ctx::company($r), $no), 'company', true, self::viewer($r)));
    }

    public function complaintAct(Request $r, Complaints $svc, string $no, string $action): JsonResponse
    {
        $cid = Ctx::company($r);
        $uid = Ctx::user($r);
        $role = Ctx::role($r);
        // 角色校验在服务层：发起人本人或企业超管 / 管理员（R1 P1-2）
        $c = match ($action) {
            'supplement' => $svc->supplement($cid, $no, $uid, (string) $r->input('content', ''), (array) $r->input('evidence', []), $role),
            'withdraw' => $svc->withdraw($cid, $no, $uid, $r->input('reason'), $role),
            'mediation-accept' => $svc->mediationAccept($cid, $no, $uid, $role),
        };
        // 伙伴在退出中时，投诉了结即结清 E 登记的退出义务
        app(\App\Modules\Score\Services\ExitObligations::class)->sweep((int) $c->subject_id);

        return Api::ok($svc->view($c, 'company', true, self::viewer($r)));
    }

    /** @return array{0:string,1:int} */
    private static function viewer(Request $r): array
    {
        return [Ctx::role($r), Ctx::user($r)];
    }
}
