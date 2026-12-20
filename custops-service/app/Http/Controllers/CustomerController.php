<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Scoring\HealthStore;
use App\Snapshot\Collector;
use App\Sources\Fanout;
use App\Sources\SourceRegistry;
use App\Support\Api;
use App\Support\CustopsException;
use App\Support\Sanitizer;
use App\Support\Times;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * 客户列表 / 统计卡 / 概况 / 页签 / 只读定义 / 单家刷新（C0 §4）。
 * 列表与统计卡只查快照；概况、页签、定义实时扇出（Fanout：并发、单源 2s、熔断、区块级降级）。
 */
class CustomerController extends Controller
{
    /** 列表可排序列（C0 §4.4 标 S 的）；days_left 按 expires_at 排 */
    private const SORTABLE = [
        'company_id', 'name', 'company_status', 'registered_at', 'edition_code', 'sub_status', 'expires_at', 'days_left',
        'wallet_balance_cents', 'members_total', 'members_active_30d', 'active_days_30d', 'last_active_at', 'systems',
        'forms_total', 'records_total', 'ai_points_month', 'storage_mb', 'licenses_active', 'complaints_open',
        'activity_score', 'health_score', 'risk', 'snapshot_at',
    ];

    private const ENUMS = [
        'sub_status' => ['trial', 'active', 'grace', 'expired', 'frozen', 'none'],
        'company_status' => ['active', 'suspended', 'cancelled'],
        'source' => ['natural', 'partner', 'bridge', 'market', 'platform'],
        'activity' => ['active', 'low', 'dormant', 'lost', 'unknown'],
        'risk' => ['high', 'medium', 'low'],
    ];

    /**
     * 页签 → 区块（C0 §4.5）。值：[service, 'inventory' | 'stats' | 'meta']；本地区块（tags / audit / trend）单独处理。
     */
    private const TABS = [
        'members' => ['users' => ['users', 'inventory'], 'company' => ['company', 'stats']],
        'billing' => ['billing' => ['billing', 'inventory']],
        'usage' => ['billing' => ['billing', 'inventory']],
        'apps' => ['market' => ['market', 'inventory'], 'installer' => ['installer', 'inventory']],
        'build' => [
            'company' => ['company', 'inventory'], 'forms' => ['forms', 'inventory'], 'workflow' => ['workflow', 'inventory'],
            'print' => ['print', 'inventory'], 'datafactory' => ['datafactory', 'inventory'], 'page' => ['page', 'inventory'],
            'ai' => ['ai', 'inventory'], 'survey' => ['survey', 'inventory'], 'docgen' => ['docgen', 'inventory'],
        ],
        'ai' => ['ai' => ['ai', 'inventory']],
        'storage' => [
            'oss' => ['oss', 'stats'], 'forms' => ['forms', 'stats'], 'company' => ['company', 'stats'],
            'weboffice' => ['weboffice', 'stats'], 'datafactory' => ['datafactory', 'stats'],
        ],
        'partner' => ['partner' => ['partner', 'inventory']],
        'tickets' => ['partner' => ['partner', 'inventory'], 'market' => ['market', 'inventory']],
        'followup' => ['company' => ['company', 'meta']],
        'logs' => [],
    ];

    public function __construct(
        private readonly Fanout $fanout,
        private readonly SourceRegistry $sources,
        private readonly Collector $collector,
        private readonly AuditLogger $audit,
        private readonly HealthStore $health,
    ) {
    }

    // ------------------------------------------------------------------------------------------ 列表

    public function index(Request $request): JsonResponse
    {
        $v = $this->validateList($request);
        $q = $this->filtered($v);
        $total = (clone $q)->count();
        $sort = $v['sort'] ?? 'registered_at';
        $order = ($v['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $col = $sort === 'days_left' ? 'expires_at' : $sort;
        $page = (int) ($v['page'] ?? 1);
        $size = (int) ($v['page_size'] ?? 20);
        // null 永远排最后（MySQL / sqlite 都适用的写法）
        $rows = $q->orderByRaw("CASE WHEN $col IS NULL THEN 1 ELSE 0 END")->orderBy($col, $order)->orderBy('company_id')
            ->forPage($page, $size)->get();
        $tags = $this->tagsFor($rows->pluck('company_id')->all());
        $items = $rows->map(fn ($r) => $this->present((array) $r, $tags[(int) $r->company_id] ?? []))->all();
        $last = DB::table('cs_customer_snapshot')->max('snapshot_at');

        $this->audit->record($request, 'customer.list.view', 'L0', null, null, null, 'success', null,
            ['filters' => $this->filterSummary($v), 'total' => $total]);

        return Api::ok([
            'items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $size,
            'snapshot_date' => $last ? substr((string) $last, 0, 10) : null,
            'snapshot_at' => Times::iso($last),
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        $hidden = $request->query('include_hidden') === '1';
        $base = fn (): Builder => $hidden ? DB::table('cs_customer_snapshot') : DB::table('cs_customer_snapshot')->whereNull('hidden_kind');
        $now = Times::now();
        $last = DB::table('cs_customer_snapshot')->max('snapshot_at');

        return Api::ok([
            'total' => $base()->count(),
            'new_this_month' => $base()->where('registered_at', '>=', Times::db($now->startOfMonth()))->count(),
            'paid' => $base()->where('is_paid', true)->where('is_trial', false)->count(),
            'trial' => $base()->where('sub_status', 'trial')->count(),
            'expiring_30d' => $base()->whereNotNull('expires_at')->where('expires_at', '>=', Times::db($now))
                ->where('expires_at', '<=', Times::db($now->addDays(30)->endOfDay()))->count(),
            'high_risk' => $base()->where('risk', 'high')->count(),
            'dormant' => $base()->where('activity', 'dormant')->count(),
            'snapshot_date' => $last ? substr((string) $last, 0, 10) : null,
        ]);
    }

    public function filters(): JsonResponse
    {
        $t = fn (): Builder => DB::table('cs_customer_snapshot');

        return Api::ok([
            'editions' => $t()->whereNotNull('edition_code')->select('edition_code', 'edition_name')->distinct()->orderBy('edition_code')->get()
                ->unique('edition_code')->map(fn ($r) => ['code' => $r->edition_code, 'name' => $r->edition_name ?? $r->edition_code])->values()->all(),
            'subjects' => $t()->whereNotNull('subject_id')->select('subject_id', 'subject_name')->distinct()->orderBy('subject_id')->get()
                ->unique('subject_id')->map(fn ($r) => ['id' => (int) $r->subject_id, 'name' => $r->subject_name])->values()->all(),
            'tags' => DB::table('cs_tags')->orderBy('id')->get(['id', 'name', 'color'])->map(fn ($r) => (array) $r)->all(),
            'industries' => $t()->whereNotNull('industry')->distinct()->orderBy('industry')->pluck('industry')->all(),
            'regions' => $t()->whereNotNull('region')->distinct()->orderBy('region')->pluck('region')->all(),
        ]);
    }

    // ------------------------------------------------------------------------------------------ 详情

    public function overview(Request $request, int $id): JsonResponse
    {
        $row = DB::table('cs_customer_snapshot')->where('company_id', $id)->first();
        $row = $row ? (array) $row : $this->collector->refreshOne($id);
        if ($row === null) {
            $this->audit->record($request, 'customer.detail.view', 'L0', $id, 'customer', (string) $id, 'fail', 'CUSTOMER_NOT_FOUND', ['tab' => 'overview']);
            throw new CustopsException('CUSTOMER_NOT_FOUND', '没有这家企业', 404);
        }
        $res = $this->fanout->fetch([
            'company' => ['service' => 'company', 'rel' => '/companies', 'query' => ['after_id' => $id - 1, 'limit' => 1]],
            'activity' => ['service' => 'partner', 'rel' => '/'.$id.'/inventory'],
            'billing' => ['service' => 'billing', 'rel' => '', 'query' => ['company_ids' => (string) $id]],
        ]);
        $sections = ['snapshot' => ['status' => Fanout::OK, 'data' => $this->present($row, $this->tagsFor([$id])[$id] ?? []), 'fetched_at' => Times::iso($row['snapshot_at'] ?? null)]];
        $sections['company'] = $this->section($res['company'], function (array $d) use ($id) {
            foreach ((array) ($d['items'] ?? []) as $it) {
                if (is_array($it) && (int) ($it['id'] ?? 0) === $id) {
                    return $it;
                }
            }

            return null;
        });
        $sections['activity'] = $this->section($res['activity'], fn (array $d) => [
            'active_trend_30d' => $d['active_trend_30d'] ?? [],
            'binding' => $d['binding'] ?? null,
        ]);
        $sections['billing'] = $this->section($res['billing'], fn (array $d) => $this->entry($d, $id));
        // X3：近 30 天评分趋势（本地 cs_health_daily，不扇出）
        $sections['health_trend'] = ['status' => Fanout::OK, 'data' => ['items' => $this->health->trend($id, 30)], 'fetched_at' => Times::iso(Times::now())];

        $this->audit->record($request, 'customer.detail.view', 'L0', $id, 'customer', (string) $id, 'success', null, ['tab' => 'overview']);

        return Api::ok($this->tabPayload($id, 'overview', $sections));
    }

    public function tab(Request $request, int $id, string $tab): JsonResponse
    {
        if ($tab === 'overview') {
            return $this->overview($request, $id);
        }
        if (! array_key_exists($tab, self::TABS)) {
            throw new CustopsException('TAB_UNKNOWN', '没有这个页签', 404);
        }
        $this->requireCustomer($request, $id, $tab);

        $calls = [];
        foreach (self::TABS[$tab] as $key => [$svc, $kind]) {
            $calls[$key] = match ($kind) {
                'inventory' => ['service' => $svc, 'rel' => '/'.$id.'/inventory'],
                'stats' => ['service' => $svc, 'rel' => '', 'query' => ['company_ids' => (string) $id]],
                'meta' => ['service' => $svc, 'rel' => '/companies', 'query' => ['after_id' => $id - 1, 'limit' => 1]],
            };
        }
        $res = $calls === [] ? [] : $this->fanout->fetch($calls);
        $sections = [];
        foreach (self::TABS[$tab] as $key => [$svc, $kind]) {
            $sections[$key] = $this->section($res[$key], match ($kind) {
                'inventory' => fn (array $d) => $d,
                'stats' => fn (array $d) => $this->entry($d, $id),
                'meta' => function (array $d) use ($id) {
                    foreach ((array) ($d['items'] ?? []) as $it) {
                        if (is_array($it) && (int) ($it['id'] ?? 0) === $id) {
                            return ['follower_names' => $it['follower_names'] ?? [], 'cert_status' => $it['cert_status'] ?? null];
                        }
                    }

                    return null;
                },
            });
        }
        // 本地区块
        if ($tab === 'storage') {
            $sections['trend'] = ['status' => Fanout::OK, 'data' => $this->trend($id), 'fetched_at' => Times::iso(Times::now())];
        }
        if ($tab === 'followup') {
            $sections['tags'] = ['status' => Fanout::OK, 'data' => ['tags' => $this->tagsFor([$id])[$id] ?? []], 'fetched_at' => Times::iso(Times::now())];
        }
        if ($tab === 'logs') {
            $sections['audit'] = ['status' => Fanout::OK, 'data' => ['items' => $this->auditTimeline($id)], 'fetched_at' => Times::iso(Times::now())];
        }

        $this->audit->record($request, 'customer.detail.view', 'L0', $id, 'customer', (string) $id, 'success', null, ['tab' => $tab]);

        return Api::ok($this->tabPayload($id, $tab, $sections));
    }

    public function definition(Request $request, int $id, string $service, string $kind, string $defId): JsonResponse
    {
        $target = $service.':'.$kind.':'.$defId;
        $tpl = $this->sources->has($service) ? $this->sources->definitionPath($service, $kind) : null;
        if ($tpl === null) {
            $this->audit->record($request, 'customer.definition.view', 'L1', $id, 'definition', $target, 'fail', 'DEFINITION_KIND_UNKNOWN');
            throw new CustopsException('DEFINITION_KIND_UNKNOWN', '不支持查看这种定义', 404);
        }
        $rel = '/'.$id.'/'.str_replace('{id}', rawurlencode($defId), $tpl);
        // FD3 联调：print 的模板 id 按系统分表各自自增，多系统撞号时源服务要 system_id（W3 遗留 2），只透传纯数字
        $query = [];
        $sys = $request->query('system_id');
        if (is_string($sys) && preg_match('/^[1-9][0-9]{0,17}$/', $sys) === 1) {
            $query['system_id'] = $sys;
        }
        $res = $this->fanout->fetch(['def' => ['service' => $service, 'rel' => $rel, 'query' => $query]], (float) config('custops.http.definition_timeout', 3.0), [404, 413])['def'];
        if ($res['status'] === Fanout::OK) {
            $this->audit->record($request, 'customer.definition.view', 'L1', $id, 'definition', $target);

            return Api::ok(Sanitizer::clean($res['data']));
        }
        if ($res['http'] === 404) {
            $this->audit->record($request, 'customer.definition.view', 'L1', $id, 'definition', $target, 'fail', 'NOT_FOUND');
            throw new CustopsException('NOT_FOUND', '定义不存在', 404);
        }
        if ($res['http'] === 413) {
            $this->audit->record($request, 'customer.definition.view', 'L1', $id, 'definition', $target, 'fail', 'DEFINITION_TOO_LARGE');
            throw new CustopsException('DEFINITION_TOO_LARGE', '定义太大，暂不支持在线查看', 413);
        }
        $this->audit->record($request, 'customer.definition.view', 'L1', $id, 'definition', $target, 'fail', 'SOURCE_UNAVAILABLE', ['status' => $res['status']]);
        throw new CustopsException('SOURCE_UNAVAILABLE', $res['status'] === Fanout::NOT_CONFIGURED ? '该服务未接入' : '该服务暂不可用，请稍后再试', 502);
    }

    /** X3：评分趋势 GET /customers/{id}/health-trend?days=30|90|180|365（cs_health_daily，按日升序） */
    public function healthTrend(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->query(), ['days' => 'nullable|in:7,30,90,180,365'])->validate();
        $this->requireCustomer($request, $id, 'health-trend');
        $days = (int) ($v['days'] ?? 90);
        $this->audit->record($request, 'customer.detail.view', 'L0', $id, 'customer', (string) $id, 'success', null, ['tab' => 'health-trend', 'days' => $days]);

        return Api::ok(['company_id' => $id, 'days' => $days, 'items' => $this->health->trend($id, $days)]);
    }

    public function refresh(Request $request, int $id): JsonResponse
    {
        $wait = (int) config('custops.snapshot.refresh_throttle', 30);
        if ($wait > 0 && ! Cache::add('cs:refresh:'.$id, 1, $wait)) {
            throw new CustopsException('HTTP_429', '刚刷新过，请稍后再试', 429);
        }
        $row = $this->collector->refreshOne($id);
        if ($row === null) {
            $this->audit->record($request, 'customer.snapshot.refresh', 'L1', $id, 'customer', (string) $id, 'fail', 'CUSTOMER_NOT_FOUND');
            throw new CustopsException('CUSTOMER_NOT_FOUND', '没有这家企业', 404);
        }
        $this->audit->record($request, 'customer.snapshot.refresh', 'L1', $id, 'customer', (string) $id);

        return $this->overview($request, $id);
    }

    // ------------------------------------------------------------------------------------------ 内部

    /** @return array<string, mixed> */
    private function validateList(Request $request): array
    {
        $v = Validator::make($request->query(), [
            'keyword' => 'nullable|string|max:64',
            'edition' => 'nullable|string|max:200',
            'sub_status' => 'nullable|string|max:100',
            'company_status' => 'nullable|string|max:100',
            'source' => 'nullable|string|max:100',
            'subject_id' => 'nullable|integer|min:1',
            'activity' => 'nullable|string|max:100',
            'expire_within' => 'nullable|in:7,30,60,90',
            'health_min' => 'nullable|integer|between:0,100',
            'health_max' => 'nullable|integer|between:0,100',
            'risk' => 'nullable|string|max:50',
            'tag_id' => 'nullable|string|max:200',
            'registered_from' => 'nullable|date_format:Y-m-d',
            'registered_to' => 'nullable|date_format:Y-m-d',
            'cert_status' => 'nullable|in:none,pending,approved,rejected',
            'wallet_min' => 'nullable|numeric|min:0|max:100000000',
            'wallet_max' => 'nullable|numeric|min:0|max:100000000',
            'has_apps' => 'nullable|in:0,1',
            'has_open_complaints' => 'nullable|in:0,1',
            'industry' => 'nullable|string|max:64',
            'region' => 'nullable|string|max:64',
            'include_hidden' => 'nullable|in:0,1',
            'sort' => 'nullable|in:'.implode(',', self::SORTABLE),
            'order' => 'nullable|in:asc,desc',
            'page' => 'nullable|integer|min:1|max:100000',
            'page_size' => 'nullable|integer|min:1|max:100',
        ])->validate();
        foreach (self::ENUMS as $k => $allowed) {
            if (isset($v[$k]) && array_diff($this->csv($v[$k]), $allowed) !== []) {
                throw new CustopsException('VALIDATION_FAILED', '请求参数不完整或格式不对：'.$k, 422, ['errors' => [$k => ['取值不在范围内']]]);
            }
        }
        if (isset($v['tag_id']) && array_filter($this->csv($v['tag_id']), fn ($x) => ! ctype_digit($x)) !== []) {
            throw new CustopsException('VALIDATION_FAILED', '请求参数不完整或格式不对：tag_id', 422, ['errors' => ['tag_id' => ['只能是数字']]]);
        }

        return $v;
    }

    /** @param array<string, mixed> $v */
    private function filtered(array $v): Builder
    {
        $q = DB::table('cs_customer_snapshot');
        if (($v['include_hidden'] ?? '0') !== '1') {
            $q->whereNull('hidden_kind');
        }
        if (($kw = trim((string) ($v['keyword'] ?? ''))) !== '') {
            $like = '%'.addcslashes($kw, '%_\\').'%';
            $q->where(function (Builder $w) use ($kw, $like): void {
                $w->where('name', 'like', $like)->orWhere('code', 'like', $like);
                if (ctype_digit($kw) && strlen($kw) <= 18) {
                    $w->orWhere('company_id', (int) $kw);
                }
            });
        }
        if (isset($v['edition'])) {
            $q->whereIn('edition_code', $this->csv($v['edition']));
        }
        foreach (['sub_status', 'company_status', 'source', 'activity', 'risk'] as $k) {
            if (isset($v[$k])) {
                $q->whereIn($k, $this->csv($v[$k]));
            }
        }
        if (isset($v['subject_id'])) {
            $q->where('subject_id', (int) $v['subject_id']);
        }
        if (isset($v['expire_within'])) {
            $now = Times::now();
            $q->whereNotNull('expires_at')->where('expires_at', '>=', Times::db($now))
                ->where('expires_at', '<=', Times::db($now->addDays((int) $v['expire_within'])->endOfDay()));
        }
        if (isset($v['health_min'])) {
            $q->where('health_score', '>=', (int) $v['health_min']);
        }
        if (isset($v['health_max'])) {
            $q->where('health_score', '<=', (int) $v['health_max']);
        }
        if (isset($v['tag_id'])) {
            $tagIds = array_map('intval', $this->csv($v['tag_id']));
            $q->whereIn('company_id', DB::table('cs_customer_tags')->whereIn('tag_id', $tagIds)->select('company_id'));
        }
        if (isset($v['registered_from'])) {
            $q->where('registered_at', '>=', $v['registered_from'].' 00:00:00');
        }
        if (isset($v['registered_to'])) {
            $q->where('registered_at', '<=', $v['registered_to'].' 23:59:59');
        }
        if (isset($v['cert_status'])) {
            $q->where('cert_status', $v['cert_status']);
        }
        if (isset($v['wallet_min'])) {
            $q->where('wallet_balance_cents', '>=', (int) round((float) $v['wallet_min'] * 100));
        }
        if (isset($v['wallet_max'])) {
            $q->where('wallet_balance_cents', '<=', (int) round((float) $v['wallet_max'] * 100));
        }
        if (isset($v['has_apps'])) {
            $v['has_apps'] === '1' ? $q->where('licenses_active', '>', 0) : $q->where(fn (Builder $w) => $w->whereNull('licenses_active')->orWhere('licenses_active', 0));
        }
        if (isset($v['has_open_complaints'])) {
            $v['has_open_complaints'] === '1' ? $q->where('complaints_open', '>', 0) : $q->where(fn (Builder $w) => $w->whereNull('complaints_open')->orWhere('complaints_open', 0));
        }
        foreach (['industry', 'region'] as $k) {
            if (isset($v[$k]) && $v[$k] !== '') {
                $q->where($k, $v[$k]);
            }
        }

        return $q;
    }

    /** 快照行 → CustomerRow（C0 §4.4） */
    private function present(array $r, array $tags): array
    {
        $json = fn ($v) => is_string($v) ? (array) json_decode($v, true) : (is_array($v) ? $v : []);
        $intOrNull = fn ($v) => $v === null ? null : (int) $v;

        return [
            'company_id' => (int) $r['company_id'],
            'name' => (string) $r['name'],
            'code' => $r['code'],
            'company_status' => $r['company_status'],
            'registered_at' => Times::iso($r['registered_at']),
            'cert_status' => $r['cert_status'],
            'industry' => $r['industry'],
            'region' => $r['region'],
            'edition_code' => $r['edition_code'],
            'edition_name' => $r['edition_name'],
            'cycle' => $r['cycle'],
            'sub_status' => $r['sub_status'],
            'is_trial' => (bool) $r['is_trial'],
            'is_paid' => (bool) $r['is_paid'],
            'expires_at' => Times::iso($r['expires_at']),
            'days_left' => Times::daysLeft($r['expires_at'] === null ? null : Times::parse((string) $r['expires_at'])),
            'wallet_balance_cents' => $intOrNull($r['wallet_balance_cents']),
            'overage_pending_cents' => $intOrNull($r['overage_pending_cents']),
            'members_total' => $intOrNull($r['members_total']),
            'members_active_30d' => $intOrNull($r['members_active_30d']),
            'active_days_30d' => $intOrNull($r['active_days_30d']),
            'last_active_at' => Times::iso($r['last_active_at']),
            'systems' => $intOrNull($r['systems']),
            'forms_total' => $intOrNull($r['forms_total']),
            'records_total' => $intOrNull($r['records_total']),
            'ai_points_month' => $intOrNull($r['ai_points_month']),
            'storage_mb' => $r['storage_mb'] === null ? null : round((float) $r['storage_mb'], 2),
            'licenses_active' => $intOrNull($r['licenses_active']),
            'complaints_open' => $intOrNull($r['complaints_open']),
            'source' => $r['source'],
            'subject_id' => $intOrNull($r['subject_id']),
            'subject_name' => $r['subject_name'],
            'activity' => $r['activity'],
            'activity_score' => $intOrNull($r['activity_score']),
            'health_score' => $intOrNull($r['health_score']),
            'health_color' => $r['health_color'],
            'risk' => $r['risk'],
            'potential' => $r['potential'],
            'risk_reasons' => array_values($json($r['risk_reasons'])),
            // X3：五个子分与规则版本（快照里没有子分的老行为 null）
            'score_parts' => ($r['score_parts'] ?? null) === null ? null : \App\Snapshot\Scorer::orderParts($json($r['score_parts'])),
            'rules_version' => (int) ($r['rules_version'] ?? 1),
            'tags' => $tags,
            'follower_names' => array_values($json($r['follower_names'])),
            'hidden_kind' => $r['hidden_kind'],
            'data_gaps' => array_values($json($r['data_gaps'])),
            'snapshot_at' => Times::iso($r['snapshot_at']),
        ];
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<array{id: int, name: string, color: string}>>
     */
    private function tagsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('cs_customer_tags as ct')->join('cs_tags as t', 't.id', '=', 'ct.tag_id')
            ->whereIn('ct.company_id', $ids)->orderBy('t.id')->get(['ct.company_id', 't.id', 't.name', 't.color']);
        foreach ($rows as $r) {
            $out[(int) $r->company_id][] = ['id' => (int) $r->id, 'name' => $r->name, 'color' => $r->color];
        }

        return $out;
    }

    /** 页签要求快照里有这家（概况会在没有时现采一份，前端总是先开概况） */
    private function requireCustomer(Request $request, int $id, string $tab): void
    {
        if (! DB::table('cs_customer_snapshot')->where('company_id', $id)->exists()) {
            $this->audit->record($request, 'customer.detail.view', 'L0', $id, 'customer', (string) $id, 'fail', 'CUSTOMER_NOT_FOUND', ['tab' => $tab]);
            throw new CustopsException('CUSTOMER_NOT_FOUND', '没有这家企业', 404);
        }
    }

    /**
     * @param array{status: string, data: array<string, mixed>|null} $res
     * @return array{status: string, data: mixed, message?: string, fetched_at?: string|null}
     */
    private function section(array $res, callable $pick): array
    {
        if ($res['status'] === Fanout::OK) {
            $data = $pick($res['data'] ?? []);
            if ($data !== null) {
                return ['status' => Fanout::OK, 'data' => Sanitizer::clean($data), 'fetched_at' => Times::iso(Times::now())];
            }

            return ['status' => Fanout::ERROR, 'data' => null, 'message' => '暂不可用'];
        }

        return ['status' => $res['status'], 'data' => null, 'message' => $res['status'] === Fanout::NOT_CONFIGURED ? '未接入' : '暂不可用'];
    }

    /** 批量接口里取这一家的条目 */
    private function entry(array $data, int $id): ?array
    {
        $e = $data['companies'][(string) $id] ?? ($data['companies'][$id] ?? null);

        return is_array($e) ? $e : null;
    }

    private function tabPayload(int $id, string $tab, array $sections): array
    {
        $partial = false;
        foreach ($sections as $s) {
            $partial = $partial || $s['status'] !== Fanout::OK;
        }

        return ['company_id' => $id, 'tab' => $tab, 'partial' => $partial, 'sections' => $sections];
    }

    /** @return list<array{date: string, storage_mb: float|null, records_total: int|null}> */
    private function trend(int $id): array
    {
        $from = Times::now()->subDays(29)->toDateString();
        $rows = DB::table('cs_metric_daily')->where('company_id', $id)->whereIn('metric', ['storage_mb', 'records_total'])
            ->where('day', '>=', $from)->orderBy('day')->get(['day', 'metric', 'value']);
        $by = [];
        foreach ($rows as $r) {
            $d = substr((string) $r->day, 0, 10);
            $by[$d] ??= ['date' => $d, 'storage_mb' => null, 'records_total' => null];
            $by[$d][$r->metric] = $r->value === null ? null : ($r->metric === 'records_total' ? (int) $r->value : round((float) $r->value, 2));
        }

        return array_values($by);
    }

    /** @return list<array<string, mixed>> */
    private function auditTimeline(int $id): array
    {
        return DB::table('cs_audit_outbox')->where('company_id', $id)->orderByDesc('id')->limit(100)
            ->get(['at', 'actor_user_id', 'action', 'level', 'target_type', 'target_id', 'result', 'error_code'])
            ->map(fn ($r) => [
                'at' => Times::iso(\Carbon\CarbonImmutable::parse((string) $r->at, 'UTC')),
                'actor_user_id' => (int) $r->actor_user_id,
                'action' => $r->action,
                'level' => $r->level,
                'target' => $r->target_type === null ? null : $r->target_type.($r->target_id !== null ? ':'.$r->target_id : ''),
                'result' => $r->result,
                'error_code' => $r->error_code,
            ])->all();
    }

    /** @return list<string> */
    private function csv(mixed $v): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn ($s) => $s !== ''));
    }

    /** 审计里的筛选条件摘要：关键词截 20 字，其余原样（都是枚举 / 数字） */
    private function filterSummary(array $v): array
    {
        $out = [];
        foreach ($v as $k => $val) {
            if ($val === null || $val === '' || in_array($k, ['page', 'page_size'], true)) {
                continue;
            }
            $out[$k] = $k === 'keyword' ? mb_substr((string) $val, 0, 20) : $val;
        }

        return $out;
    }
}
