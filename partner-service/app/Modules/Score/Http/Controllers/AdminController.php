<?php

namespace App\Modules\Score\Http\Controllers;

use App\Modules\Core\Services\NewPages;
use App\Modules\Core\Services\Notifier;
use App\Modules\Score\Services\Appeals;
use App\Modules\Score\Services\Complaints;
use App\Modules\Score\Services\Models;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\PenaltyGate;
use App\Modules\Score\Services\Relations;
use App\Modules\Score\Services\Reviews;
use App\Modules\Score\Services\Rules;
use App\Modules\Score\Services\ScoreEngine;
use App\Modules\Score\Services\ScoreEvents;
use App\Modules\Score\Services\ScoreQuery;
use App\Modules\Score\Services\Settings;
use App\Modules\Score\Services\Tags;
use App\Modules\Score\Support\Ctx;
use App\Modules\Score\Support\S;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端（/api/v1/partner/admin/score/*，platform.admin）：模型、处罚规则、标签、全局设置、分数、投诉工作台、申诉复核、
 * 违约账单（双人）、评价治理、状态建议、关联风控、故障窗口。所有写操作记审计（pt_audit_logs）。
 */
class AdminController
{
    public function __construct(private readonly AuditLogger $audit) {}

    // ---------------- 设置 ----------------

    public function settings(Settings $s): JsonResponse
    {
        return Api::ok($s->view());
    }

    public function saveSettings(Request $r, Settings $s): JsonResponse
    {
        $before = $s->all();
        $in = $r->all();
        if (isset($in['shadow_days']) && ((int) $in['shadow_days'] < 0 || (int) $in['shadow_days'] > 730)) {
            throw PartnerException::validation(['shadow_days' => ['影子期 0–730 天']]);
        }
        if (isset($in['penalty_deduct_order']) && array_diff((array) $in['penalty_deduct_order'], ['CASH', 'DEPOSIT']) !== []) {
            throw PartnerException::validation(['penalty_deduct_order' => ['扣款顺序只能是 CASH / DEPOSIT']]);
        }
        unset($in['shadow_until'], $in['shadow_active']);
        $gate = app(PenaltyGate::class);
        if (NewPages::live() && $gate->settingsTighten($in)) {
            return $this->pending($gate->requestSettings($r, $in));
        }
        $s->put($in, Ctx::user($r));
        $this->audit->log($r, 'score.settings', 'score_settings', null, $before, $s->all());

        return Api::ok($s->view());
    }

    /** 要另一位同事批准才生效（形状同其他双人操作） */
    private function pending(int $id): JsonResponse
    {
        return Api::ok(['admin_request_id' => $id, 'status' => 'PENDING_REVIEW', 'review' => \App\Modules\Core\Services\DualReview::shape($id)], 'ok', 202);
    }

    // ---------------- 模型 ----------------

    public function models(Request $r, Models $models): JsonResponse
    {
        $q = DB::table('ps_models')->orderBy('role_type_code')->orderByDesc('version');
        if ($rc = $r->input('role_type_code')) {
            $q->where('role_type_code', (string) $rc);
        }

        return Api::ok($q->get()->map(fn ($m) => $models->view($m))->all());
    }

    public function copyModel(Request $r, Models $models, int $id): JsonResponse
    {
        $m = $this->model($id);
        $nid = $models->create((string) ($r->input('role_type_code') ?: $m->role_type_code), $models->config($m), array_values($models->eventTypes($m)), 'DRAFT', Ctx::user($r));
        $this->audit->log($r, 'score.model.copy', 'score_model', $nid, ['from' => $id], null);

        return Api::ok($models->view($this->model($nid)));
    }

    public function updateModel(Request $r, Models $models, int $id): JsonResponse
    {
        $m = $this->model($id);
        if ($m->status !== 'DRAFT') {
            throw PartnerException::stateConflict((string) $m->status, ['DRAFT'], '只有草稿能修改；请先复制为草稿');
        }
        $cfg = (array) $r->input('config', $models->config($m));
        $models->validate($cfg);
        DB::table('ps_models')->where('id', $id)->update(['config' => json_encode($cfg, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        if (is_array($r->input('event_types'))) {
            $models->saveEventTypes($id, (array) $r->input('event_types'));
        }
        $this->audit->log($r, 'score.model.update', 'score_model', $id, null, ['config' => $cfg]);

        return Api::ok($models->view($this->model($id)));
    }

    /** 试算：用草稿配置对该角色所有在世身份重算，不写快照 */
    public function simulate(Models $models, ScoreEngine $engine, int $id): JsonResponse
    {
        $m = $this->model($id);
        $cfg = $models->config($m);
        $hist = array_fill_keys(['0-40', '40-50', '50-60', '60-70', '70-80', '80-90', '90-100'], 0);
        $before = ['S' => 0, 'A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
        $after = $before;
        $movers = [];
        $members = $m->role_type_code === '*' ? $engine->liveMemberships() : $engine->liveMemberships((string) $m->role_type_code);
        foreach ($members as $pm) {
            $cur = DB::table('ps_score_current')->where('membership_id', $pm->id)->first();
            $r = $engine->compute($pm, $cfg, (int) $m->version);
            $t = $r['total'];
            $bucket = $t < 40 ? '0-40' : ($t < 50 ? '40-50' : ($t < 60 ? '50-60' : ($t < 70 ? '60-70' : ($t < 80 ? '70-80' : ($t < 90 ? '80-90' : '90-100')))));
            $hist[$bucket]++;
            $fromBand = $cur->band ?? 'B';
            $before[$fromBand]++;
            $after[$r['band']]++;
            if ($fromBand !== $r['band']) {
                $movers[] = ['membership_id' => (int) $pm->id, 'partner_name' => S::subjectName((int) $pm->subject_id), 'from_total' => (float) ($cur->total ?? 70), 'to_total' => $t, 'from_band' => $fromBand, 'to_band' => $r['band']];
            }
        }

        return Api::ok(['count' => count($members), 'histogram' => array_map(fn ($k, $v) => ['bucket' => $k, 'count' => $v], array_keys($hist), array_values($hist)),
            'band_before' => $before, 'band_after' => $after, 'movers' => array_slice($movers, 0, 500)]);
    }

    /** 发布：生效时间 ≥ 7 天后；「立即生效」要另一位管理员 approve（P4 §2.3） */
    public function publish(Request $r, Models $models, int $id): JsonResponse
    {
        $m = $this->model($id);
        if ($m->status !== 'DRAFT') {
            throw PartnerException::stateConflict((string) $m->status, ['DRAFT']);
        }
        $models->validate($models->config($m));
        $immediate = (bool) $r->input('immediate', false);
        if ($immediate) {
            DB::table('ps_models')->where('id', $id)->update(['status' => 'PENDING_APPROVAL', 'immediate' => true, 'published_by' => Ctx::user($r), 'updated_at' => now()]);
        } else {
            $at = S::parse($r->input('effective_at'));
            if ($at === null || $at < S::now()->addDays(7)->startOfDay()) {
                throw PartnerException::validation(['effective_at' => ['生效时间至少在 7 天后（紧急修正请选「立即生效」，需双人）']]);
            }
            DB::table('ps_models')->where('id', $id)->update(['status' => 'SCHEDULED', 'effective_at' => $at, 'published_by' => Ctx::user($r), 'updated_at' => now()]);
            $this->notifyModel($m, $at->toDateString());
        }
        $this->audit->log($r, 'score.model.publish', 'score_model', $id, null, ['immediate' => $immediate, 'effective_at' => $r->input('effective_at')]);

        return Api::ok($models->view($this->model($id)));
    }

    public function approveModel(Request $r, Models $models, int $id): JsonResponse
    {
        $m = $this->model($id);
        if ($m->status !== 'PENDING_APPROVAL') {
            throw PartnerException::stateConflict((string) $m->status, ['PENDING_APPROVAL']);
        }
        if ((int) $m->published_by === Ctx::user($r)) {
            throw PartnerException::dualReviewRequired();
        }
        DB::table('ps_models')->where('id', $id)->update(['status' => 'SCHEDULED', 'effective_at' => now(), 'approved_by' => Ctx::user($r), 'updated_at' => now()]);
        $models->activateDue();
        $this->notifyModel($m, S::now()->toDateString());
        $this->audit->log($r, 'score.model.approve', 'score_model', $id, null, ['status' => 'ACTIVE']);

        return Api::ok($models->view($this->model($id)));
    }

    private function notifyModel(object $m, string $date): void
    {
        $q = DB::table('pt_memberships')->whereIn('status', ScoreEngine::LIVE)->whereNotNull('company_id');
        if ($m->role_type_code !== '*') {
            $q->where('role_type_code', $m->role_type_code);
        }
        foreach ($q->distinct()->pluck('company_id') as $cid) {
            app(Notifier::class)->notify('score.model_published', [['company_id' => (int) $cid, 'role' => 'PARTNER_ADMIN'], ['company_id' => (int) $cid, 'role' => 'SUPER_ADMIN']],
                ['title' => '评分规则将于 '.$date.' 更新', 'content' => '可在「我的评分 → 评分规则」里查看新规则与按新规则的预估分。', 'link' => 'partner-center_score?tab=model', 'ref' => 'model:'.$m->id]);
        }
    }

    private function model(int $id): object
    {
        $m = DB::table('ps_models')->where('id', $id)->first();
        if ($m === null) {
            throw PartnerException::notFound('模型不存在');
        }

        return $m;
    }

    // ---------------- 处罚规则 ----------------

    public function rules(Rules $rules): JsonResponse
    {
        return Api::ok($rules->all());
    }

    public function saveRule(Request $r, Rules $rules, string $code): JsonResponse
    {
        $row = $rules->get($code);
        if ($row === null) {
            throw PartnerException::notFound('规则不存在');
        }
        $upd = [];
        if ($r->has('mode')) {
            if (! in_array($r->input('mode'), ['AUTO', 'CONFIRM', 'NOTIFY_ONLY'], true)) {
                throw PartnerException::validation(['mode' => ['只能是 AUTO / CONFIRM / NOTIFY_ONLY']]);
            }
            $upd['mode'] = $r->input('mode');
        }
        foreach (['enabled', 'shadow_exempt', 'expel'] as $k) {
            if ($r->has($k)) {
                $upd[$k] = (bool) $r->input($k);
            }
        }
        foreach (['name', 'description'] as $k) {
            if ($r->filled($k)) {
                $upd[$k] = mb_substr((string) $r->input($k), 0, $k === 'name' ? 64 : 255);
            }
        }
        if (is_array($r->input('trigger'))) {
            $old = S::arr($row->trigger);
            $t = array_intersect_key((array) $r->input('trigger'), array_flip(['band', 'below', 'days', 'event'])) + $old;
            $t['kind'] = $old['kind'] ?? 'BAND';
            $upd['trigger'] = S::json($t);
        }
        if ($r->has('flag')) {
            $flag = $r->input('flag') ?: null;
            if ($flag !== null && ! in_array($flag, \App\Modules\Core\Services\Rules::FLAGS, true)) {
                throw PartnerException::validation(['flag' => ['未知的限制标记']]);
            }
            $upd['flag'] = $flag;
        }
        $gate = app(PenaltyGate::class);
        if (NewPages::live() && $gate->ruleTightens($row, $upd)) {
            return $this->pending($gate->requestRule($r, $row, $upd));
        }
        DB::table('ps_penalty_rules')->where('code', $code)->update($upd + ['updated_at' => now()]);
        $this->audit->log($r, 'score.rule.update', 'score_rule', $code, $rules->view($row), $upd);

        return Api::ok($rules->view($rules->get($code)));
    }

    // ---------------- 标签 ----------------

    public function tagDefs(Tags $tags): JsonResponse
    {
        return Api::ok(array_map(fn ($d) => $tags->defView($d), $tags->defs()));
    }

    public function saveTagDef(Request $r, Tags $tags, ?string $code = null): JsonResponse
    {
        if ($code !== null && ! DB::table('ps_tag_defs')->where('code', $code)->exists()) {
            throw PartnerException::notFound('标签不存在');
        }
        if ($code === null && DB::table('ps_tag_defs')->where('code', strtoupper((string) $r->input('code')))->exists()) {
            throw PartnerException::duplicate('标签编码已存在');
        }
        $d = $tags->saveDef($r->all(), $code);
        $this->audit->log($r, 'score.tag_def.save', 'score_tag_def', $d->code, null, $r->all());

        return Api::ok($tags->defView($d));
    }

    public function partnerTags(Tags $tags, int $sid): JsonResponse
    {
        return Api::ok($tags->of($sid, 'INTERNAL', null, true));
    }

    public function grantTag(Request $r, Tags $tags, int $sid): JsonResponse
    {
        $t = $tags->grantManual($sid, $r->input('membership_id') ? (int) $r->input('membership_id') : null, (string) $r->input('tag_code'), $r->input('expires_at'), (string) $r->input('reason', ''), Ctx::user($r));
        $this->audit->log($r, 'score.tag.grant', 'partner_tag', $t->id, null, $r->all());

        return Api::ok(['id' => (int) $t->id, 'code' => $t->tag_code, 'status' => $t->status, 'expires_at' => S::iso($t->expires_at)]);
    }

    public function revokeTag(Request $r, Tags $tags, int $sid, int $id): JsonResponse
    {
        $t = $tags->revokeManual($sid, $id, (string) $r->input('reason', ''), Ctx::user($r));
        $this->audit->log($r, 'score.tag.revoke', 'partner_tag', $id, null, ['reason' => $r->input('reason')]);

        return Api::ok(['id' => (int) $t->id, 'status' => $t->status]);
    }

    // ---------------- 分数 ----------------

    public function scores(Request $r, Tags $tags): JsonResponse
    {
        $q = DB::table('ps_score_current as c')->join('pt_subjects as s', 's.id', '=', 'c.subject_id')->orderByDesc('c.total')
            ->select('c.*', 's.display_name');
        if ($b = $r->input('band')) {
            $q->where('c.band', (string) $b);
        }
        if ($k = trim((string) $r->input('keyword', ''))) {
            $q->where(fn ($w) => $w->where('s.display_name', 'like', '%'.$k.'%')->orWhere('c.subject_id', (int) $k));
        }

        return Api::ok(Ctx::paged($q, $r, fn ($c) => ['membership_id' => (int) $c->membership_id, 'subject_id' => (int) $c->subject_id, 'partner_name' => (string) $c->display_name,
            'role_code' => $c->role_code, 'total' => (float) $c->total, 'band' => $c->band, 'in_protection' => (bool) $c->protected, 'updated_at' => S::iso($c->updated_at),
            'tags' => $tags->of((int) $c->subject_id, 'INTERNAL', (int) $c->membership_id)]));
    }

    public function score(ScoreQuery $q, ScoreEvents $events, int $mid): JsonResponse
    {
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        if ($m === null) {
            throw PartnerException::notFound('身份不存在');
        }
        $ev = DB::table('ps_score_events')->where('subject_id', $m->subject_id)->where(fn ($w) => $w->where('membership_id', $mid)->orWhereNull('membership_id'))
            ->orderByDesc('id')->limit(500)->get()->map(fn ($e) => $events->view($e))->all();
        $pen = DB::table('ps_penalties')->where('subject_id', $m->subject_id)->orderByDesc('id')->get()->map(fn ($p) => Complaints::penaltyView($p))->all();

        return Api::ok($q->view($m) + ['events' => $ev, 'penalties' => $pen]);
    }

    public function recompute(Request $r, ScoreEngine $engine, Tags $tags, Rules $rules): JsonResponse
    {
        $mid = $r->input('membership_id') ? (int) $r->input('membership_id') : null;
        $n = $engine->daily(null, $mid);
        if ($mid === null) {
            $tags->daily($engine);
            $rules->evaluateDaily($engine);
        }
        $this->audit->log($r, 'score.recompute', 'score', $mid, null, ['count' => $n]);

        return Api::ok(['count' => $n]);
    }

    public function manualEvent(Request $r, ScoreEvents $events): JsonResponse
    {
        $e = $events->manual((int) $r->input('membership_id'), (float) $r->input('points'), (string) $r->input('reason', ''), Ctx::user($r),
            $r->input('full_days') !== null ? (int) $r->input('full_days') : null, $r->input('decay_days') !== null ? (int) $r->input('decay_days') : null);
        $this->audit->log($r, 'score.event.manual', 'score_event', $e->id, null, $r->all());

        return Api::ok($events->view($e));
    }

    public function approveEvent(Request $r, ScoreEvents $events, int $id): JsonResponse
    {
        $e = $events->approve($id, Ctx::user($r));
        $this->audit->log($r, 'score.event.approve', 'score_event', $id, null, ['status' => 'ACTIVE']);

        return Api::ok($events->view($e));
    }

    public function revokeEvent(Request $r, ScoreEvents $events, int $id): JsonResponse
    {
        if (trim((string) $r->input('reason', '')) === '') {
            throw PartnerException::validation(['reason' => ['撤销必须写原因']]);
        }
        $e = $events->revoke($id, (string) $r->input('reason'), Ctx::user($r));
        $this->audit->log($r, 'score.event.revoke', 'score_event', $id, null, ['reason' => $r->input('reason')]);

        return Api::ok($events->view($e));
    }

    // ---------------- 投诉 ----------------

    public function complaints(Request $r, Complaints $svc): JsonResponse
    {
        $q = DB::table('ps_complaints')->orderByDesc('id');
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }
        if ($r->boolean('escalated')) {
            $q->where('escalated', true);
        }
        if ($sid = $r->input('subject_id')) {
            $q->where('subject_id', (int) $sid);
        }

        return Api::ok(Ctx::paged($q, $r, fn ($c) => $svc->view($c, 'admin')));
    }

    public function complaint(Complaints $svc, string $no): JsonResponse
    {
        return Api::ok($svc->view($svc->get($no), 'admin', true));
    }

    public function createComplaint(Request $r, Complaints $svc): JsonResponse
    {
        $c = $svc->createByPlatform($r->all(), Ctx::user($r));
        $this->audit->log($r, 'score.complaint.create', 'complaint', $c->complaint_no, null, $r->all());

        return Api::ok($svc->view($c, 'admin', true));
    }

    public function complaintAct(Request $r, Complaints $svc, string $no, string $action): JsonResponse
    {
        $uid = Ctx::user($r);
        $c = match ($action) {
            'accept' => $svc->accept($no, $uid),
            'reject' => $svc->reject($no, $uid, (string) $r->input('reason', '')),
            'request-defense' => $svc->requestDefense($no, $uid),
            'mediate' => $svc->mediate($no, $uid, $r->input('note')),
            'rule' => $svc->rule($no, $uid, $r->all()),
            'close' => $svc->close($no, $uid, $r->input('note')),
        };
        $this->audit->log($r, 'score.complaint.'.$action, 'complaint', $no, null, $r->all());
        // 伙伴在退出中时，投诉了结即结清 E 登记的退出义务
        app(\App\Modules\Score\Services\ExitObligations::class)->sweep((int) $c->subject_id);

        return Api::ok($svc->view($c, 'admin', true));
    }

    // ---------------- 申诉 ----------------

    public function appeals(Request $r, Appeals $svc): JsonResponse
    {
        $q = DB::table('ps_appeals')->orderByDesc('id');
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }

        return Api::ok(Ctx::paged($q, $r, fn ($a) => $svc->view($a)));
    }

    public function decideAppeal(Request $r, Appeals $svc, string $no): JsonResponse
    {
        $a = $svc->decide($no, Ctx::user($r), (string) $r->input('result'), $r->input('note'));
        $this->audit->log($r, 'score.appeal.decide', 'appeal', $no, null, $r->all());

        return Api::ok($svc->view($a));
    }

    // ---------------- 评价治理 ----------------

    public function reviews(Request $r, Reviews $svc): JsonResponse
    {
        $q = DB::table('ps_reviews')->orderByDesc('id');
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }
        if ($sid = $r->input('subject_id')) {
            $q->where('subject_id', (int) $sid);
        }

        return Api::ok(Ctx::paged($q, $r, fn ($x) => $svc->view($x, 'admin')));
    }

    public function reviewAct(Request $r, Reviews $svc, int $id, string $action): JsonResponse
    {
        $row = $svc->setHidden($id, $action === 'hide', $r->input('reason'));
        $this->audit->log($r, 'score.review.'.$action, 'review', $id, null, $r->all());

        return Api::ok($svc->view($row, 'admin'));
    }

    // ---------------- 状态建议 ----------------

    public function suggestions(Request $r, Rules $rules): JsonResponse
    {
        $q = DB::table('ps_suggestions')->orderByDesc('id');
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }

        return Api::ok(Ctx::paged($q, $r, fn ($s) => $rules->suggestionView($s)));
    }

    public function suggestionAct(Request $r, Rules $rules, int $id, string $action): JsonResponse
    {
        $s = $action === 'confirm' ? $rules->confirm($id, Ctx::user($r), $r->input('note')) : $rules->dismiss($id, Ctx::user($r), $r->input('note'));
        $this->audit->log($r, 'score.suggestion.'.$action, 'suggestion', $id, null, $r->all());

        return Api::ok($rules->suggestionView($s));
    }

    // ---------------- 关联风控 ----------------

    public function relations(Request $r): JsonResponse
    {
        $q = DB::table('ps_relations')->orderByDesc('id');
        if ($v = $r->input('verdict')) {
            $q->where('verdict', (string) $v);
        }

        return Api::ok(Ctx::paged($q, $r, fn ($x) => ['id' => (int) $x->id, 'company_a' => (int) $x->company_a, 'company_b' => (int) $x->company_b,
            'company_a_name' => S::companyName((int) $x->company_a), 'company_b_name' => S::companyName((int) $x->company_b),
            'signals' => S::arr($x->signals), 'strength_score' => (int) $x->strength_score, 'verdict' => $x->verdict, 'first_seen' => S::iso($x->first_seen),
            'last_seen' => S::iso($x->last_seen), 'reviewed_by' => $x->reviewed_by ? (int) $x->reviewed_by : null]));
    }

    public function relationAct(Request $r, Relations $rel, int $id, string $action): JsonResponse
    {
        $x = $rel->decide($id, $action === 'confirm', Ctx::user($r));
        $this->audit->log($r, 'score.relation.'.$action, 'relation', $id, null, $r->all());

        return Api::ok(['id' => (int) $x->id, 'verdict' => $x->verdict]);
    }

    // ---------------- 故障窗口 ----------------

    public function incidents(): JsonResponse
    {
        return Api::ok(DB::table('ps_incident_windows')->orderByDesc('id')->limit(200)->get()->map(fn ($w) => ['id' => (int) $w->id, 'start_at' => S::iso($w->start_at),
            'end_at' => S::iso($w->end_at), 'scope' => $w->scope, 'reason' => $w->reason, 'created_by' => (int) $w->created_by])->all());
    }

    public function createIncident(Request $r, ScoreEvents $events): JsonResponse
    {
        $s = S::parse($r->input('start_at'));
        $e = S::parse($r->input('end_at'));
        if ($s === null || $e === null || $e <= $s || trim((string) $r->input('reason', '')) === '') {
            throw PartnerException::validation(['start_at' => ['起止时间与原因必填，结束晚于开始']]);
        }
        $id = DB::table('ps_incident_windows')->insertGetId(['start_at' => $s, 'end_at' => $e, 'scope' => $r->input('scope'), 'reason' => mb_substr((string) $r->input('reason'), 0, 255),
            'created_by' => Ctx::user($r), 'created_at' => now(), 'updated_at' => now()]);
        // 窗口内已经写入的超时类事件补作废
        $exempt = DB::table('ps_event_types')->where('incident_exempt', true)->distinct()->pluck('code')->all() ?: ['RESP_OVERDUE', 'RESP_EXPIRED', 'LEAD_OVERDUE', 'LEAD_UNFOLLOWED', 'DELEG_OVERDUE', 'DELEG_ACCEPT_EXPIRED'];
        foreach (DB::table('ps_score_events')->whereIn('type_code', $exempt)->whereIn('status', ['ACTIVE', 'APPEALING'])->whereBetween('created_at', [$s, $e])->pluck('id') as $eid) {
            $events->revoke((int) $eid, '平台故障窗口豁免：'.$r->input('reason'), Ctx::user($r));
        }
        $this->audit->log($r, 'score.incident.create', 'incident', $id, null, $r->all());

        return Api::ok(['id' => $id]);
    }

    // ---------------- 违约账单 ----------------

    public function bills(Request $r, PenaltyBills $svc): JsonResponse
    {
        $q = DB::table('ps_penalty_bills')->orderByDesc('id');
        if ($st = $r->input('status')) {
            $q->where('status', (string) $st);
        }
        if ($sid = $r->input('subject_id')) {
            $q->where('subject_id', (int) $sid);
        }

        return Api::ok(Ctx::paged($q, $r, fn ($b) => $svc->view($b)));
    }

    public function createBill(Request $r, PenaltyBills $svc): JsonResponse
    {
        $b = $svc->create($r->all(), Ctx::user($r));
        $this->audit->log($r, 'score.bill.create', 'penalty_bill', $b->bill_no, null, $r->all());

        return Api::ok($svc->view($b));
    }

    public function billAct(Request $r, PenaltyBills $svc, string $no, string $action): JsonResponse
    {
        // Y：复核人 / 发起人取网关给的真实操作人（委托会话里是 X-Real-User-Id），双人校验走 DualReview::assertReviewers
        if ($r->attributes->get('delegate_id')) {
            throw \App\Support\PartnerException::platformOnly();
        }
        $uid = \App\Modules\Core\Services\DualReview::realUser($r);
        if ($action === 'reverse') {
            $rid = $svc->requestReverse($no, $uid, (string) $r->input('reason', ''));
            $this->audit->log($r, 'score.bill.reverse_request', 'penalty_bill', $no, null, $r->all());

            return Api::ok($svc->view($svc->get($no)) + ['review' => \App\Modules\Core\Services\DualReview::shape($rid)]);
        }
        $b = match ($action) {
            'approve' => $svc->approve($no, $uid, $r->input('note')),
            'reject' => $svc->reject($no, $uid, $r->input('note')),
            'cancel' => $svc->requestCancel($no, $uid, (string) $r->input('reason', '')),
            'cancel-approve' => $svc->approveCancel($no, $uid, $r->input('note')),
            'cancel-reject' => $svc->rejectCancel($no, $uid, $r->input('note')),
        };
        $this->audit->log($r, 'score.bill.'.$action, 'penalty_bill', $no, null, $r->all());

        return Api::ok($svc->view($b));
    }
}
