<?php

namespace App\Modules\Coop\Http\Controllers;

use App\Modules\Coop\Services\ChatService;
use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Services\PoolService;
use App\Modules\Coop\Services\ProfileService;
use App\Modules\Coop\Services\ReportService;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Resp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端（/api/v1/partner/admin/coop/**）。路由已挂 platform.admin 中间件；这里再按 X-Platform-Admin 自检一次（纵深防御，P3 R1）。
 */
final class AdminController
{
    public function __construct()
    {
        // 路由缓存（route:cache）时 routes/modules/coop.php 不再执行，在这里兜底注册本模块的绑定
        \App\Modules\Coop\CoopServiceProvider::ensureRegistered();
    }

    private function ctx(Request $r): Ctx
    {
        $ctx = Ctx::from($r);
        $ctx->requirePlatform();

        return $ctx;
    }

    public function config(Request $r): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok(['values' => Cfg::all(), 'defaults' => Cfg::DEFAULTS, 'paid_hard_cap' => Cfg::PAID_HARD_CAP]);
    }

    public function saveConfig(Request $r): JsonResponse
    {
        $ctx = $this->ctx($r);
        $vals = (array) $r->input('values', []);
        if (isset($vals['weights'])) {
            $w = (array) $vals['weights'];
            $vals['weights'] = ['score' => max(0, (int) ($w['score'] ?? 35)), 'match' => max(0, (int) ($w['match'] ?? 25)), 'response' => max(0, (int) ($w['response'] ?? 15)), 'activity' => max(0, (int) ($w['activity'] ?? 10))];
            if (array_sum($vals['weights']) > 100 - min(Cfg::PAID_HARD_CAP, (int) ($vals['paid_weight_max'] ?? Cfg::get('paid_weight_max')))) {
                throw CoopException::invalid(['weights' => ['评分、匹配、响应、活跃四项权重之和加付费加权不能超过 100']]);
            }
        }
        if (isset($vals['nc_mode']) && ! in_array($vals['nc_mode'], ['platform', 'partner', 'platform_then_partner'], true)) {
            throw CoopException::invalid(['nc_mode' => ['分配方式不对']]);
        }
        Cfg::set($vals, $ctx->userId);

        return Resp::ok(['values' => Cfg::all()]);
    }

    // ───── 字典与敏感词 ─────

    public function dicts(Request $r): JsonResponse
    {
        $this->ctx($r);
        $qb = DB::table('pd_dicts');
        if ($r->query('kind')) {
            $qb->where('kind', $r->query('kind'));
        }

        return Resp::ok(['items' => $qb->orderBy('kind')->orderBy('sort')->orderBy('id')->get()]);
    }

    public function saveDict(Request $r, ?int $id = null): JsonResponse
    {
        $this->ctx($r);
        $kind = (string) $r->input('kind');
        $code = trim((string) $r->input('code'));
        $name = trim((string) $r->input('name'));
        $kinds = ['capability_tag', 'industry', 'region', 'qualification_type', 'demand_type', 'reject_reason', 'end_reason', 'report_category', 'price_band', 'size_band'];
        if (! in_array($kind, $kinds, true) || $code === '' || $name === '') {
            throw CoopException::invalid(['kind' => ['类型、编码、名称必填']]);
        }
        $row = ['kind' => $kind, 'code' => mb_substr($code, 0, 64), 'name' => mb_substr($name, 0, 128), 'parent_code' => $r->input('parent_code'),
            'sort' => (int) $r->input('sort', 0), 'enabled' => (bool) $r->input('enabled', true), 'updated_at' => now()];
        try {
            if ($id) {
                DB::table('pd_dicts')->where('id', $id)->update($row);
            } else {
                $id = DB::table('pd_dicts')->insertGetId($row + ['created_at' => now()]);
            }
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw CoopException::duplicate('同类型下编码已存在');
        }

        return Resp::ok(['id' => $id]);
    }

    public function deleteDict(Request $r, int $id): JsonResponse
    {
        $this->ctx($r);
        // 只停用不删：历史合作、主页里还引用着编码
        DB::table('pd_dicts')->where('id', $id)->update(['enabled' => false, 'updated_at' => now()]);

        return Resp::ok(['id' => $id, 'enabled' => false]);
    }

    public function words(Request $r): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok(['items' => DB::table('pd_sensitive_words')->orderByDesc('id')->get()]);
    }

    public function saveWord(Request $r, ?int $id = null): JsonResponse
    {
        $this->ctx($r);
        $pattern = trim((string) $r->input('pattern'));
        $kind = $r->input('kind') === 'regex' ? 'regex' : 'word';
        if ($pattern === '' || ($kind === 'regex' && @preg_match('/'.str_replace('/', '\/', $pattern).'/u', '') === false)) {
            throw CoopException::invalid(['pattern' => ['规则为空或正则写法不对']]);
        }
        $row = ['pattern' => mb_substr($pattern, 0, 255), 'kind' => $kind, 'scope' => in_array($r->input('scope'), ['profile', 'message', 'all'], true) ? $r->input('scope') : 'all',
            'action' => in_array($r->input('action'), ['block', 'mask', 'flag'], true) ? $r->input('action') : 'block', 'enabled' => (bool) $r->input('enabled', true), 'updated_at' => now()];
        if ($id) {
            DB::table('pd_sensitive_words')->where('id', $id)->update($row);
        } else {
            $id = DB::table('pd_sensitive_words')->insertGetId($row + ['created_at' => now()]);
        }

        return Resp::ok(['id' => $id]);
    }

    public function deleteWord(Request $r, int $id): JsonResponse
    {
        $this->ctx($r);
        DB::table('pd_sensitive_words')->where('id', $id)->delete();

        return Resp::ok(['id' => $id]);
    }

    // ───── 主页审核与名录 ─────

    public function reviews(Request $r): JsonResponse
    {
        $this->ctx($r);
        $status = (string) $r->query('status', 'pending');
        $rows = DB::table('pd_profile_versions')->where('status', $status)->orderBy('submitted_at')->limit(200)->get();
        $coop = app(CoopService::class);

        return Resp::ok(['items' => $rows->map(fn ($v) => ['id' => (int) $v->id, 'subject_id' => (int) $v->subject_id, 'partner_name' => $coop->partnerName((int) $v->subject_id),
            'status' => $v->status, 'submitted_at' => $v->submitted_at,
            // 平台 2 个工作日审完，超时标红
            'overdue' => $v->status === 'pending' && $v->submitted_at && \App\Modules\Coop\Support\Clock::addSeconds(\App\Modules\Coop\Support\Clock::parse((string) $v->submitted_at), 2 * 86400, true) < \App\Modules\Coop\Support\Clock::now(),
        ])->all()]);
    }

    /** 新旧版本对比 */
    public function review(Request $r, ProfileService $ps, int $id): JsonResponse
    {
        $this->ctx($r);
        $v = DB::table('pd_profile_versions')->find($id);
        if (! $v) {
            throw CoopException::notFound();
        }
        $p = DB::table('pd_profiles')->where('subject_id', $v->subject_id)->first();
        $live = $p && $p->live_version_id ? DB::table('pd_profile_versions')->find($p->live_version_id) : null;

        return Resp::ok(['version' => $ps->versionOut($v, true), 'live' => $live ? $ps->versionOut($live, true) : null, 'free' => $p ? $ps->freeOut($p) : null,
            'partner_name' => app(CoopService::class)->partnerName((int) $v->subject_id)]);
    }

    public function decide(Request $r, ProfileService $ps, int $id, string $action): JsonResponse
    {
        $ctx = $this->ctx($r);

        return Resp::ok($ps->review($id, $action === 'approve', (array) $r->input('reasons', []), $ctx->userId));
    }

    public function listings(Request $r): JsonResponse
    {
        $this->ctx($r);
        $qb = DB::table('pd_listings');
        if ($r->query('listed') !== null && $r->query('listed') !== '') {
            $qb->where('listed', (bool) $r->query('listed'));
        }

        return Resp::ok(['items' => $qb->orderByDesc('rank_base')->limit(500)->get()->map(fn ($l) => [
            'subject_id' => (int) $l->subject_id, 'name' => $l->name, 'listed' => (bool) $l->listed, 'reasons' => Bus::arr($l->reasons_json),
            'score' => (float) $l->score, 'tier' => $l->tier, 'in_protection' => (bool) $l->in_protection, 'paid_boost' => (float) $l->paid_boost, 'promo' => (bool) $l->promo,
            'rank_base' => (float) $l->rank_base, 'response_factor' => (float) $l->response_factor, 'activity_factor' => (float) $l->activity_factor,
            'served_count' => (int) $l->served_count, 'recomputed_at' => $l->recomputed_at,
        ])->all()]);
    }

    public function recompute(Request $r, DirectoryService $dir): JsonResponse
    {
        $this->ctx($r);
        $sid = (int) $r->input('subject_id', 0);

        return Resp::ok($sid ? $dir->recompute($sid) : ['count' => $dir->recomputeAll()]);
    }

    public function promotions(Request $r): JsonResponse
    {
        $this->ctx($r);
        $coop = app(CoopService::class);

        return Resp::ok(['items' => DB::table('pd_promotions')->where('ends_at', '>', now()->subDays(30))->orderByDesc('starts_at')->get()
            ->map(fn ($p) => (array) $p + ['partner_name' => $coop->partnerName((int) $p->subject_id)])->all()]);
    }

    public function savePromotion(Request $r, DirectoryService $dir): JsonResponse
    {
        $ctx = $this->ctx($r);
        $sid = (int) $r->input('subject_id');
        $start = (string) $r->input('starts_at');
        $end = (string) $r->input('ends_at');
        if (! $sid || ! $start || ! $end || $end <= $start) {
            throw CoopException::invalid(['ends_at' => ['伙伴、开始与结束时间必填，结束要晚于开始']]);
        }
        $id = DB::table('pd_promotions')->insertGetId(['subject_id' => $sid, 'starts_at' => $start, 'ends_at' => $end, 'note' => mb_substr((string) $r->input('note', ''), 0, 255),
            'created_by' => $ctx->userId, 'created_at' => now(), 'updated_at' => now()]);
        $dir->recompute($sid);

        return Resp::ok(['id' => $id]);
    }

    public function deletePromotion(Request $r, DirectoryService $dir, int $id): JsonResponse
    {
        $this->ctx($r);
        $p = DB::table('pd_promotions')->find($id);
        DB::table('pd_promotions')->where('id', $id)->delete();
        if ($p) {
            $dir->recompute((int) $p->subject_id);
        }

        return Resp::ok(['id' => $id]);
    }

    public function holds(Request $r): JsonResponse
    {
        $this->ctx($r);
        $coop = app(CoopService::class);

        return Resp::ok(['items' => DB::table('pd_holds')->where('until', '>', now())->orderByDesc('id')->get()
            ->map(fn ($h) => (array) $h + ['partner_name' => $coop->partnerName((int) $h->subject_id)])->all()]);
    }

    public function liftHold(Request $r, ReportService $rs, DirectoryService $dir, int $id): JsonResponse
    {
        $ctx = $this->ctx($r);
        $h = DB::table('pd_holds')->find($id);
        if (! $h) {
            throw CoopException::notFound();
        }
        if ($h->ref === 'auto') {
            $rs->liftAutoRestrict((int) $h->subject_id, $ctx->userId);
        } else {
            DB::table('pd_holds')->where('id', $id)->update(['until' => now(), 'updated_at' => now()]);
        }
        $dir->recompute((int) $h->subject_id);

        return Resp::ok(['id' => $id]);
    }

    // ───── 合作监管、争议、举报、会话 ─────

    public function cooperations(Request $r, CoopService $svc): JsonResponse
    {
        $this->ctx($r);
        $qb = DB::table('pd_cooperations');
        foreach (['status', 'origin'] as $k) {
            if ($r->query($k)) {
                $qb->whereIn($k, explode(',', (string) $r->query($k)));
            }
        }
        if ($r->query('overdue')) {
            $qb->whereNotNull('overdue_at')->whereIn('status', ['pending']);
        }
        $total = (clone $qb)->count();
        $page = max(1, (int) $r->query('page', 1));
        $rows = $qb->orderByDesc('updated_at')->offset(($page - 1) * 50)->limit(50)->get();

        return Resp::ok(['total' => $total, 'page' => $page, 'items' => $rows->map(fn ($c) => $svc->summary($c, 'partner') + [
            'company_id' => (int) $c->company_id, 'partner_name' => $svc->partnerName((int) $c->subject_id), 'created_at' => $c->created_at,
        ])->all(), 'stats' => DB::table('pd_cooperations')->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')]);
    }

    public function cooperation(Request $r, CoopService $svc, int $id): JsonResponse
    {
        $this->ctx($r);
        $c = DB::table('pd_cooperations')->find($id);
        if (! $c) {
            throw CoopException::notFound();
        }
        $d = $svc->detailFor('partner', (int) $c->subject_id, $id);
        $d['company_name'] = $svc->companyName((int) $c->company_id);

        return Resp::ok($d);
    }

    public function coopAct(Request $r, CoopService $svc, int $id, string $action): JsonResponse
    {
        $ctx = $this->ctx($r);

        return Resp::ok(match ($action) {
            'freeze' => ['ok' => $svc->freeze($id, (string) $r->input('reason', '平台风控'), 'platform', $ctx->userId)],
            'unfreeze' => ['ok' => $svc->unfreeze($id, 'platform', $ctx->userId)],
            'resolve-dispute' => $svc->resolveDispute($id, (string) $r->input('result'), (bool) $r->input('continue', true), (string) $r->input('note', ''), $ctx->userId),
            default => throw CoopException::notFound('不支持的操作'),
        });
    }

    public function reports(Request $r, ReportService $svc): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok($svc->adminList($r->query()));
    }

    public function resolveReport(Request $r, ReportService $svc, int $id): JsonResponse
    {
        $ctx = $this->ctx($r);

        return Resp::ok($svc->resolve($id, (string) $r->input('result_code'), $r->input('days') !== null ? (int) $r->input('days') : null, (string) $r->input('note', ''), $ctx->userId));
    }

    public function conversation(Request $r, ChatService $svc, int $id): JsonResponse
    {
        $ctx = $this->ctx($r);
        $reason = trim((string) $r->query('reason', ''));
        if ($reason === '') {
            throw CoopException::invalid(['reason' => ['请填写查看原因（关联的举报或争议）']]);
        }

        return Resp::ok($svc->adminView($id, $ctx->userId, $reason, $r->header('X-Forwarded-For')));
    }

    // ───── 公海池与新客线索 ─────

    public function poolLeads(Request $r, PoolService $svc): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok($svc->adminList($r->query()));
    }

    public function poolAssign(Request $r, PoolService $svc, int $id): JsonResponse
    {
        $ctx = $this->ctx($r);

        return Resp::ok($svc->adminAssign($id, (int) $r->input('subject_id'), $ctx->userId));
    }

    public function ncLeads(Request $r, NewLeadService $svc): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok($svc->adminList($r->query()));
    }

    public function ncAssign(Request $r, NewLeadService $svc, int $id): JsonResponse
    {
        $ctx = $this->ctx($r);
        $uid = $r->input('user_id') ? (int) $r->input('user_id') : null;
        $sid = $r->input('subject_id') ? (int) $r->input('subject_id') : null;
        if (! $uid && ! $sid) {
            throw CoopException::invalid(['user_id' => ['请选择平台客服或伙伴']]);
        }
        if ($uid && ! DB::table('pd_platform_staff')->where('user_id', $uid)->where('enabled', 1)->exists()) {
            throw CoopException::invalid(['user_id' => ['不在客服名单里']]);
        }
        $aid = $svc->assign($id, $uid, $sid, $ctx->userId);

        return Resp::ok(['assignment_id' => $aid]);
    }

    public function ncConvert(Request $r, NewLeadService $svc, int $id): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok($svc->markConverted($id, 'platform', 0, null));
    }

    public function ncStats(Request $r, NewLeadService $svc): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok($svc->stats(max(1, min(365, (int) $r->query('days', 90)))));
    }

    public function ncScan(Request $r, NewLeadService $svc): JsonResponse
    {
        $this->ctx($r);
        try {
            return Resp::ok(['created' => $svc->scan()]);
        } catch (CoopException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw CoopException::upstream('central-db');
        }
    }

    public function staff(Request $r): JsonResponse
    {
        $this->ctx($r);

        return Resp::ok(['items' => DB::table('pd_platform_staff')->orderBy('id')->get()->map(fn ($s) => (array) $s + ['regions' => Bus::arr($s->regions_json)])->all(),
            'platform_company_ids' => config('coop.platform_company_ids')]);
    }

    /** 平台客服 = 平台企业成员：只能在平台企业里登录的管理员添加，user_id 由前端从平台企业成员里选 */
    public function saveStaff(Request $r, ?int $id = null): JsonResponse
    {
        $ctx = $this->ctx($r);
        if (! in_array($ctx->companyId, array_map('intval', config('coop.platform_company_ids')), true)) {
            throw CoopException::platformOnly();
        }
        $uid = (int) $r->input('user_id');
        $name = trim((string) $r->input('name'));
        if (! $id && (! $uid || $name === '')) {
            throw CoopException::invalid(['user_id' => ['请选择平台企业成员']]);
        }
        $row = ['regions_json' => Bus::json(array_values(array_filter(array_map('strval', (array) $r->input('regions', []))))), 'enabled' => (bool) $r->input('enabled', true), 'updated_at' => now()];
        if ($name !== '') {
            $row['name'] = mb_substr($name, 0, 64);
        }
        try {
            if ($id) {
                DB::table('pd_platform_staff')->where('id', $id)->update($row);
            } else {
                $id = DB::table('pd_platform_staff')->insertGetId($row + ['user_id' => $uid, 'created_at' => now()]);
            }
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw CoopException::duplicate('该成员已在客服名单里');
        }

        return Resp::ok(['id' => $id]);
    }

    public function deleteStaff(Request $r, int $id): JsonResponse
    {
        $this->ctx($r);
        DB::table('pd_platform_staff')->where('id', $id)->update(['enabled' => false, 'updated_at' => now()]);

        return Resp::ok(['id' => $id]);
    }
}
