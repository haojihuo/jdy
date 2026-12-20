<?php

namespace App\Modules\Core\Http\Controllers\Admin;

use App\Modules\Core\Http\Controllers\CoreController;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\Rules;
use App\Modules\Core\Services\TierCatalog;
use App\Modules\Core\Services\TierEngine;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端「合作等级与分成规则」（等级门槛与权益，product/20 V4、V6；分成规则表本身归 N2）与「手工指定等级」。
 *   GET  admin/tiers                        等级配置 + 权益字典 + 待审单
 *   PUT  admin/tiers/{code}                 改门槛 / 名称 / 权益：单人 + 审计，立即生效；改了分成比例：走双人审核（TIER_CONFIG）
 *   GET  admin/tiers/versions               配置版本快照
 *   GET  admin/tier-partners                伙伴等级列表（等级、有效推广组织数、保底、待生效降级）
 *   GET  admin/tier-partners/{subjectId}    单个伙伴的等级概要与时间线
 *   POST admin/tier-partners/{subjectId}/assign    手工指定等级（tier_code 或 AUTO，reason 必填）→ 双人审核（TIER_ASSIGN）
 *   POST admin/tier-partners/{subjectId}/evaluate  立即复核（晋级 / 到期降级；不发起降级通知）
 *   GET  admin/tier-requests                等级相关的审核单（审批用通用的 admin/reviews/{id}/approve|reject）
 */
class TierAdminController extends CoreController
{
    public const ACTIONS = ['TIER_ASSIGN', 'TIER_CONFIG'];

    public function __construct(
        private readonly TierCatalog $catalog,
        private readonly TierEngine $engine,
        private readonly DualReview $review,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        return Api::ok([
            'tiers' => $this->catalog->all(),
            'entitlement_defs' => $this->catalog->entitlementDefs(),
            'window_months' => $this->engine->windowMonths(),
            'downgrade_grace_days' => $this->engine->graceDays(),
            'pending' => $this->requests('PENDING', 'TIER_CONFIG'),
            'counts' => DB::table('pt_partner_tiers')->select('tier_code', DB::raw('count(*) as n'))->groupBy('tier_code')->pluck('n', 'tier_code'),
            // N2 的分成规则页挂载位（routeKey，前端存在该路由时在本页嵌一个入口）
            'commission_rules_route' => (string) config('partner.tier.commission_rules_route', 'platform-manage_partner-commission'),
        ]);
    }

    public function update(Request $request, string $code): JsonResponse
    {
        $code = strtoupper($code);
        $data = $request->validate([
            'name' => 'sometimes|string|max:32', 'description' => 'sometimes|nullable|string|max:500',
            'min_effective_clients' => 'sometimes|integer|min:0', 'first_rate_bp' => 'sometimes|integer|min:0|max:10000',
            'renew_rate_bp' => 'sometimes|integer|min:0|max:10000', 'app_rate_bp' => 'sometimes|integer|min:0|max:10000',
            'entitlements' => 'sometimes|array', 'reason' => 'nullable|string|max:255', 'expect_version' => 'sometimes|integer|min:0',
        ]);
        $expect = $data['expect_version'] ?? null;
        unset($data['expect_version']);
        // 分成比例只以 billing「推广佣金 → 分成规则」为准（V2 总控口径）；pt_tiers 的比例只作展示 / 兜底，这里不再接受修改。
        foreach (['first_rate_bp', 'renew_rate_bp', 'app_rate_bp'] as $k) {
            if (array_key_exists($k, $data)) {
                throw PartnerException::validation([$k => ['分成比例请到「推广佣金 → 分成规则」修改（带版本、双人复核）']]);
            }
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        unset($data['reason']);
        $checked = $this->catalog->validateChanges($code, $data);
        $before = $this->catalog->shape($this->catalog->require($code));
        if ($checked['rates_changed']) {
            if ($reason === '') {
                throw PartnerException::validation(['reason' => ['修改分成比例要写明原因（另一位平台管理员复核后生效）']]);
            }
            $id = $this->review->request($request, 'TIER_CONFIG', 'tier', $code, ['tier_code' => $code, 'changes' => $checked['changes'], 'before' => array_intersect_key($before, $checked['changes'])], $reason);

            return Api::ok(['status' => 'PENDING_REVIEW', 'admin_request_id' => $id, 'review' => DualReview::shape($id)], 'ok', 202);
        }
        // 可选的前置条件（AI 配置助手用）：行锁内比对版本，变了就不改；页面不传就和原来一样
        $after = DB::transaction(function () use ($code, $checked, $request, $reason, $expect): array {
            if ($expect !== null && (int) DB::table('pt_tiers')->where('code', $code)->lockForUpdate()->value('version') !== (int) $expect) {
                throw new PartnerException('STALE_VALUE', '这个等级刚被别人改过，请刷新后再改', 409);
            }

            return $this->catalog->apply($code, $checked['changes'], DualReview::realUser($request), null, $reason !== '' ? $reason : null);
        });
        $this->audit->log($request, 'tier.update', 'tier', $code, array_intersect_key($before, $checked['changes'] + ['version' => 1]), array_intersect_key($after, $checked['changes'] + ['version' => 1]), reason: $reason !== '' ? $reason : null);

        return Api::ok(['status' => 'APPLIED', 'tier' => $after]);
    }

    public function versions(Request $request): JsonResponse
    {
        $code = $request->filled('code') ? strtoupper((string) $request->query('code')) : null;

        return Api::ok(['items' => $this->catalog->versions($code)]);
    }

    public function partners(Request $request): JsonResponse
    {
        $q = DB::table('pt_subjects as s')
            ->join('pt_memberships as m', fn ($j) => $j->on('m.subject_id', '=', 's.id')->where('m.role_type_code', TierCatalog::ROLE)->whereNotNull('m.live_key'))
            ->leftJoin('pt_partner_tiers as t', 't.subject_id', '=', 's.id')
            ->select('s.id', 's.display_name', 's.company_id', 's.subject_type', 's.status as subject_status', 'm.id as membership_id', 'm.status', 'm.activated_at',
                't.tier_code', 't.auto_tier_code', 't.floor_tier_code', 't.effective_clients', 't.evaluated_at', 't.pending_tier_code', 't.pending_effective_at');
        if ($request->filled('keyword')) {
            $kw = (string) $request->query('keyword');
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $kw).'%';
            $q->where(fn ($w) => $w->where('s.display_name', 'like', $like)->orWhere('s.company_id', ctype_digit($kw) ? (int) $kw : -1)->orWhere('s.id', ctype_digit($kw) ? (int) $kw : -1));
        }
        if ($request->filled('tier_code')) {
            $q->where('t.tier_code', strtoupper((string) $request->query('tier_code')));
        }
        if ($request->boolean('pending_only')) {
            $q->whereNotNull('t.pending_tier_code');
        }
        if ($request->boolean('manual_only')) {
            $q->whereNotNull('t.floor_tier_code');
        }
        $per = max(1, min(100, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $q)->count();
        $names = DB::table('pt_tiers')->pluck('name', 'code');
        $pending = DB::table('pt_admin_requests')->where('action', 'TIER_ASSIGN')->where('status', 'PENDING')->pluck('id', 'target_id');
        $items = $q->orderByDesc('s.id')->forPage($page, $per)->get()->map(fn ($r) => [
            'subject_id' => (int) $r->id, 'display_name' => (string) $r->display_name, 'company_id' => $r->company_id !== null ? (int) $r->company_id : null,
            'subject_type' => (string) $r->subject_type, 'subject_status' => (string) $r->subject_status,
            'membership_id' => (int) $r->membership_id, 'status' => (string) $r->status, 'activated_at' => $r->activated_at,
            'tier_code' => $r->tier_code, 'tier_name' => $r->tier_code !== null ? ($names[$r->tier_code] ?? $r->tier_code) : null,
            'auto_tier_code' => $r->auto_tier_code, 'floor_tier_code' => $r->floor_tier_code,
            'effective_clients' => in_array($r->status, Rules::ENTITLED, true) ? $this->engine->countClients((int) $r->id) : (int) ($r->effective_clients ?? 0),
            'evaluated_at' => $r->evaluated_at, 'pending_tier_code' => $r->pending_tier_code, 'pending_effective_at' => $r->pending_effective_at,
            'pending_request_id' => isset($pending[(string) $r->id]) ? (int) $pending[(string) $r->id] : null,
        ]);

        return Api::ok(['total' => $total, 'page' => $page, 'per_page' => $per, 'items' => $items, 'tiers' => $this->catalog->all(false)]);
    }

    public function partner(int $subjectId): JsonResponse
    {
        $s = DB::table('pt_subjects')->where('id', $subjectId)->first() ?? throw PartnerException::notFound('主体不存在');

        return Api::ok($this->engine->summary($subjectId) + [
            'subject' => ['id' => (int) $s->id, 'display_name' => (string) $s->display_name, 'company_id' => $s->company_id !== null ? (int) $s->company_id : null, 'status' => (string) $s->status],
            'requests' => array_values(array_filter($this->requests(null, 'TIER_ASSIGN'), fn ($r) => $r['target_id'] === (string) $subjectId)),
        ]);
    }

    public function assign(Request $request, int $subjectId): JsonResponse
    {
        $data = $request->validate(['tier_code' => 'required|string|max:16', 'reason' => 'required|string|max:255']);
        $code = strtoupper(trim($data['tier_code']));
        if ($code !== 'AUTO') {
            $this->catalog->require($code);
        }
        if ($this->engine->partnerMembership($subjectId) === null) {
            throw PartnerException::stateConflict('NOT_PARTNER', ['ACTIVE', 'GRACE'], '这个主体没有生效中的合作伙伴身份，不能指定等级');
        }
        $st = $this->engine->state($subjectId);
        $id = $this->review->request($request, 'TIER_ASSIGN', 'subject', (string) $subjectId, [
            'subject_id' => $subjectId, 'tier_code' => $code, 'from_code' => $st?->tier_code, 'floor_before' => $st?->floor_tier_code,
        ], $data['reason']);

        return Api::ok(['status' => 'PENDING_REVIEW', 'admin_request_id' => $id, 'review' => DualReview::shape($id)], 'ok', 202);
    }

    public function evaluate(Request $request, int $subjectId): JsonResponse
    {
        $before = $this->engine->state($subjectId)?->tier_code;
        $r = $this->engine->evaluate($subjectId, false);
        $this->audit->log($request, 'tier.evaluate', 'subject', $subjectId, ['tier_code' => $before], $r);

        return Api::ok(['result' => $r, 'summary' => $this->engine->summary($subjectId, false)]);
    }

    public function requestsIndex(Request $request): JsonResponse
    {
        $status = $request->filled('status') ? strtoupper((string) $request->query('status')) : null;

        return Api::ok(['items' => $this->requests($status, null), 'review_post' => DualReview::postStatus()]);
    }

    /** @return list<array<string, mixed>> */
    private function requests(?string $status, ?string $action): array
    {
        return DB::table('pt_admin_requests')->whereIn('action', $action !== null ? [$action] : self::ACTIONS)
            ->when($status !== null, fn ($q) => $q->where('status', $status))->orderByDesc('id')->limit(200)->get()
            ->map(fn ($r) => DualReview::shape($r))->all();
    }
}
