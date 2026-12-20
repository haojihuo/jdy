<?php

namespace App\Modules\Score\Http\Controllers;

use App\Modules\Score\Services\Appeals;
use App\Modules\Score\Services\Complaints;
use App\Modules\Score\Services\Models;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\Reviews;
use App\Modules\Score\Services\ScoreEngine;
use App\Modules\Score\Services\ScoreEvents;
use App\Modules\Score\Services\ScoreQuery;
use App\Modules\Score\Services\Tags;
use App\Modules\Score\Support\Ctx;
use App\Modules\Score\Support\S;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴端（/api/v1/partner/score/me/*）：我的评分、奖惩、标签、评价回复、被投诉申辩、处罚与申诉。
 * 读：超管 / 伙伴事务管理员 / 合作管理；写（申诉）：超管 / 伙伴事务管理员；回复与申辩：再加合作管理。
 */
class PartnerController
{
    public function memberships(Request $r): JsonResponse
    {
        $s = Ctx::partner($r);
        $rows = DB::table('pt_memberships as m')->join('pt_role_types as t', 't.id', '=', 'm.role_type_id')->where('m.subject_id', $s['id'])
            ->whereIn('m.status', ScoreEngine::LIVE)->whereNotNull('m.activated_at')->orderBy('m.id')->get(['m.id', 'm.role_type_code', 't.name']);

        return Api::ok($rows->map(fn ($m) => ['membership_id' => (int) $m->id, 'role_code' => $m->role_type_code, 'role_name' => $m->name])->all());
    }

    /**
     * J 的伙伴中心概览评分卡（J.md：GET /partner/score/summary）。
     * 形状与 ScoreQuery::scoreOf 一致，另给 score（= total，J 按 score 取）；无在世身份时 total/score 为 null。
     */
    public function summary(Request $r, ScoreQuery $q): JsonResponse
    {
        $s = Ctx::partner($r);
        $one = $q->scoreOf((int) $s['id']);
        if ($one === null) {
            return Api::ok(['score' => null, 'total' => null, 'tier' => null, 'tags' => [], 'tag_names' => [], 'stars' => null, 'review_count' => 0, 'in_protection' => false]);
        }

        return Api::ok(['score' => $one['total']] + $one);
    }

    public function score(Request $r, ScoreQuery $q): JsonResponse
    {
        $s = Ctx::partner($r);

        return Api::ok($q->view(Ctx::membership($r, $s)));
    }

    public function trend(Request $r): JsonResponse
    {
        $s = Ctx::partner($r);
        $m = Ctx::membership($r, $s);
        $days = min(365, max(7, (int) $r->input('days', 90)));
        $from = S::now()->subDays($days);
        $points = DB::table('ps_score_snapshots')->where('membership_id', $m->id)->where('stat_date', '>=', $from->toDateString())->orderBy('stat_date')
            ->get(['stat_date', 'total', 'band'])->map(fn ($x) => ['date' => (string) $x->stat_date, 'total' => (float) $x->total, 'band' => $x->band])->all();
        $events = DB::table('ps_score_events')->where('subject_id', $s['id'])->where(fn ($q) => $q->where('membership_id', $m->id)->orWhereNull('membership_id'))
            ->where('created_at', '>=', $from)->whereIn('status', ['ACTIVE', 'APPEALING'])->orderBy('created_at')->get(['created_at', 'type_code', 'points'])
            ->map(fn ($e) => ['date' => S::parse($e->created_at)->toDateString(), 'type_code' => $e->type_code, 'points' => (float) $e->points])->all();

        return Api::ok(['points' => $points, 'events' => $events]);
    }

    public function events(Request $r, ScoreEvents $svc): JsonResponse
    {
        $s = Ctx::partner($r);
        $m = Ctx::membership($r, $s);
        $q = DB::table('ps_score_events')->where('subject_id', $s['id'])->where(fn ($q) => $q->where('membership_id', $m->id)->orWhereNull('membership_id'))
            ->where('status', '!=', 'PENDING_APPROVAL')->orderByDesc('id')->limit(500);
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }

        return Api::ok($q->get()->map(fn ($e) => $svc->view($e))->all());
    }

    public function model(Request $r, Models $models, ScoreEngine $engine): JsonResponse
    {
        $s = Ctx::partner($r);
        $m = Ctx::membership($r, $s);
        $active = $models->active((string) $m->role_type_code);
        $up = DB::table('ps_models')->whereIn('role_type_code', [$m->role_type_code, '*'])->where('status', 'SCHEDULED')->orderBy('effective_at')->first();
        $upcoming = null;
        if ($up) {
            $est = $engine->compute($m, $models->config($up), (int) $up->version);
            $upcoming = $models->view($up) + ['estimate_total' => $est['total']];
        }

        return Api::ok(['active' => $models->view($active), 'upcoming' => $upcoming]);
    }

    public function tags(Request $r, Tags $tags): JsonResponse
    {
        $s = Ctx::partner($r);
        $m = Ctx::membership($r, $s);

        return Api::ok(['tags' => $tags->of((int) $s['id'], 'PARTNER', (int) $m->id), 'next_tags' => $tags->gaps($m)]);
    }

    public function reviews(Request $r, Reviews $svc): JsonResponse
    {
        $s = Ctx::partner($r);

        return Api::ok(Ctx::paged(DB::table('ps_reviews')->where('subject_id', $s['id'])->orderByDesc('id'), $r, fn ($x) => $svc->view($x, 'partner')));
    }

    public function reply(Request $r, Reviews $svc, int $id): JsonResponse
    {
        $s = Ctx::partner($r);

        return Api::ok($svc->view($svc->reply((int) $s['id'], $id, (string) $r->input('content', '')), 'partner'));
    }

    public function complaints(Request $r, Complaints $svc): JsonResponse
    {
        $s = Ctx::partner($r);
        $q = Complaints::partnerQuery((int) $s['id'])->orderByDesc('id'); // 受理前的（含受理前撤回）伙伴看不到

        return Api::ok(Ctx::paged($q, $r, fn ($x) => $svc->view($x, 'partner')));
    }

    public function complaint(Request $r, Complaints $svc, string $no): JsonResponse
    {
        $s = Ctx::partner($r);
        $c = Complaints::partnerQuery((int) $s['id'])->where('complaint_no', $no)->first();
        if ($c === null) {
            throw \App\Support\PartnerException::notFound('投诉单不存在');
        }

        return Api::ok($svc->view($c, 'partner', true));
    }

    public function defense(Request $r, Complaints $svc, string $no): JsonResponse
    {
        $s = Ctx::partner($r);
        $c = $svc->defense((int) $s['id'], $no, Ctx::user($r), (string) $r->input('content', ''), array_values(array_map('strval', (array) $r->input('evidence', []))));

        return Api::ok($svc->view($c, 'partner', true));
    }

    public function penalties(Request $r, PenaltyBills $bills): JsonResponse
    {
        $s = Ctx::partner($r);
        $pen = DB::table('ps_penalties')->where('subject_id', $s['id'])->orderByDesc('id')->limit(200)->get()->map(fn ($p) => Complaints::penaltyView($p))->all();
        $b = DB::table('ps_penalty_bills')->where('subject_id', $s['id'])->whereNotIn('status', ['PENDING_REVIEW', 'REJECTED'])->orderByDesc('id')->limit(200)->get()
            ->map(fn ($x) => $bills->view($x))->all();

        return Api::ok(['penalties' => $pen, 'bills' => $b]);
    }

    public function appeal(Request $r, Appeals $svc): JsonResponse
    {
        $s = Ctx::partner($r, ['PARTNER_ADMIN']);

        return Api::ok($svc->view($svc->create((int) $s['id'], Ctx::company($r), Ctx::user($r), $r->all())));
    }

    public function appeals(Request $r, Appeals $svc): JsonResponse
    {
        $s = Ctx::partner($r);

        return Api::ok(DB::table('ps_appeals')->where('subject_id', $s['id'])->orderByDesc('id')->limit(200)->get()->map(fn ($a) => $svc->view($a))->all());
    }
}
