<?php

namespace App\Http\Controllers;

use App\Domain\Plans\RulesPlanClient;
use App\Jdy2\CustomerStats\StatsApi;
use App\Jdy2\CustomerStats\TenantProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计，C0 §3.1）：企业名单、搭建规模计数、系统 → 栏目清单、仪表盘 / 聚合定义。
 *
 * 只 COUNT / MAX / information_schema；不读成员姓名 / 手机 / 邮箱，不读微信公众号密钥（companies.wechat_* 一律不出）。
 * 栏目表兼容两套命名：旧单表 system_columns 与 B1 分表 system_<app>_columns（TENANT_APP_DB_ENABLED）；两种都在就合计。
 * 租户表懒建：表不在按 0；租户库不在 tenant_db=false、租户口径全 0。
 */
class Jdy2CustomerStatsController extends Controller
{
    private const NODE_TYPES = ['group', 'form', 'flow_form', 'dashboard', 'aggregate', 'custom_page'];

    private const MAX_SYSTEMS = 200;

    private const MAX_COLUMNS_PER_SYSTEM = 2000;

    /** @var array<int, int|null> plan_id => max_employees（同一请求内只问一次 rules） */
    private array $planEmployees = [];

    public function __construct(private readonly TenantProbe $probe) {}

    // ------------------------------------------------------------------ 企业名单 ------------------------------------------------------------------

    public function companies(Request $request): JsonResponse
    {
        $after = $request->query('after_id', '0');
        $limit = $request->query('limit', '200');
        if (! is_string($after) || ! ctype_digit($after) || strlen($after) > 18 || ! is_string($limit) || ! ctype_digit($limit) || (int) $limit < 1) {
            return StatsApi::error('VALIDATION_FAILED', 'after_id / limit 只能是非负整数', 422);
        }
        if ((int) $limit > 200) {
            return StatsApi::error('TOO_MANY_IDS', 'limit 最多 200', 422);
        }
        $limit = (int) $limit;

        try {
            $rows = DB::table('companies')
                ->where('id', '>', (int) $after)
                ->orderBy('id')
                ->limit($limit + 1)
                ->get(['id', 'name', 'code', 'status', 'registered_at', 'created_at', 'provision_status', 'creator_user_id']);
            $more = $rows->count() > $limit;
            $rows = $rows->take($limit)->values();
            $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();

            $certs = $this->certInfo($ids);
            $followers = $this->followers($ids);
            $sandbox = $this->sandboxIds($ids);

            $items = [];
            foreach ($rows as $r) {
                $id = (int) $r->id;
                $items[] = [
                    'id' => $id,
                    'name' => (string) $r->name,
                    'code' => $r->code !== null ? (string) $r->code : null,
                    'status' => strtolower((string) ($r->status ?? 'active')),
                    'registered_at' => StatsApi::iso($r->registered_at ?? $r->created_at),
                    'provision_status' => $r->provision_status !== null ? (string) $r->provision_status : null,
                    'creator_user_id' => $r->creator_user_id !== null ? (int) $r->creator_user_id : null,
                    'cert_status' => $certs[$id]['cert_status'] ?? 'none',
                    'industry' => $certs[$id]['industry'] ?? null,
                    'region' => $certs[$id]['region'] ?? null,
                    'follower_names' => $followers[$id] ?? [],
                    // C0 之外：jdy2 沙箱企业（委托试装用的影子企业），custops 列表默认隐藏
                    'is_sandbox' => isset($sandbox[$id]),
                ];
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '企业主库暂时取不到', 503);
        }

        return StatsApi::ok('company', [
            'items' => $items,
            'next_after_id' => $more && $items !== [] ? $items[count($items) - 1]['id'] : null,
        ]);
    }

    /**
     * 认证状态（同上游 CompanyCertStatusResolver 的判断顺序）+ 行业 + 省市。
     *
     * @param  list<int>  $ids
     * @return array<int, array{cert_status: string, industry: string|null, region: string|null}>
     */
    private function certInfo(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $profiles = Schema::hasTable('company_cert_profiles')
            ? DB::table('company_cert_profiles')->whereIn('company_id', $ids)->get(['company_id', 'industry', 'business_address', 'register_address'])->keyBy('company_id')
            : collect();
        $latest = [];
        if (Schema::hasTable('company_cert_applications')) {
            $sub = DB::table('company_cert_applications')->whereIn('company_id', $ids)->selectRaw('MAX(id) AS id')->groupBy('company_id');
            foreach (DB::table('company_cert_applications')->whereIn('id', $sub)->get(['company_id', 'status', 'industry', 'business_address', 'register_address']) as $a) {
                $latest[(int) $a->company_id] = $a;
            }
        }
        foreach ($ids as $id) {
            $p = $profiles->get($id);
            $a = $latest[$id] ?? null;
            $status = 'none';
            if ($a !== null && in_array((string) $a->status, ['pending', 'change_pending'], true)) {
                $status = 'pending';
            } elseif ($p !== null) {
                $status = 'approved';
            } elseif ($a !== null && (string) $a->status === 'rejected') {
                $status = 'rejected';
            }
            $src = $p ?? $a;
            $industry = $src !== null ? trim((string) ($src->industry ?? '')) : '';
            $out[$id] = [
                'cert_status' => $status,
                'industry' => $industry !== '' ? mb_substr($industry, 0, 64) : null,
                'region' => $src !== null ? $this->region((string) ($src->business_address ?? ''), (string) ($src->register_address ?? '')) : null,
            ];
        }

        return $out;
    }

    /** 只取到「省 市」两级，门牌等详细地址不出 */
    private function region(string ...$addresses): ?string
    {
        foreach ($addresses as $addr) {
            $addr = trim(preg_replace('/\s+/u', '', $addr) ?? '');
            if ($addr === '') {
                continue;
            }
            if (preg_match('/^(北京市|天津市|上海市|重庆市)/u', $addr, $m)) {
                return $m[1];
            }
            if (preg_match('/^(.{2,8}?(?:省|自治区|特别行政区))(.{2,10}?(?:市|自治州|地区|盟))?/u', $addr, $m)) {
                return trim($m[1].(isset($m[2]) && $m[2] !== '' ? ' '.$m[2] : ''));
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    private function followers(array $ids): array
    {
        $out = [];
        if ($ids === [] || ! Schema::hasTable('company_follow_ups')) {
            return $out;
        }
        foreach (DB::table('company_follow_ups')->whereIn('company_id', $ids)->get(['company_id', 'followers_json']) as $r) {
            $list = is_string($r->followers_json) ? json_decode($r->followers_json, true) : $r->followers_json;
            $names = [];
            foreach (is_array($list) ? $list : [] as $f) {
                $n = is_array($f) ? trim((string) ($f['name'] ?? '')) : '';
                if ($n !== '') {
                    $names[] = mb_substr($n, 0, 32);
                }
            }
            $out[(int) $r->company_id] = array_values(array_unique($names));
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function sandboxIds(array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('jdy2_sandbox_companies')) {
            return [];
        }

        return array_fill_keys(DB::table('jdy2_sandbox_companies')->whereIn('company_id', $ids)->pluck('company_id')->map(fn ($v) => (int) $v)->all(), true);
    }

    // ------------------------------------------------------------------ 批量统计 ------------------------------------------------------------------

    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $this->probe->load($ids);
            $main = DB::table('companies')->whereIn('id', $ids)->get(['id', 'plan_id'])->keyBy('id');
            $plans = $this->currentPlans($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '企业主库或租户库信息暂时取不到', 503);
        }

        $out = [];
        $errors = [];
        foreach ($ids as $cid) {
            try {
                $row = $this->summary($cid);
            } catch (Throwable $e) {
                report($e);
                $row = array_map(fn () => null, $this->blank());
                $row['tenant_db'] = $this->probe->exists($cid);
                $errors[$cid] = 'TENANT_DB_ERROR';
            }
            $row['exists'] = $main->has($cid);
            $planId = $plans[$cid] ?? (int) ($main->get($cid)->plan_id ?? 0);
            $row['max_employees'] = $row['exists'] ? $this->maxEmployees($planId) : null;
            $out[$cid] = ['exists' => $row['exists']] + $row;
        }

        return StatsApi::batch('company', $out, $errors);
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return [
            'tenant_db' => false,
            'systems' => 0,
            'columns_total' => 0,
            'columns_by_type' => array_fill_keys([...self::NODE_TYPES, 'other'], 0),
            'members' => 0,          // iam_user 在职、未删除
            'admins' => 0,           // 其中超管 + 管理员
            'depts' => 0,
            'dashboards' => 0,       // dashboard_definitions 按栏目去重（每次保存会多一个 version 行）
            'aggregates' => 0,
            'qr_codes' => 0,
            'msg_tasks' => 0,
            'tenant_db_mb' => 0.0,
            'owner_user_id' => null,
            // C0 之外的补充键
            'dashboard_versions' => 0,
            'aggregate_versions' => 0,
            'last_column_updated_at' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function summary(int $cid): array
    {
        $out = $this->blank();
        $out['tenant_db'] = $this->probe->exists($cid);
        if (! $out['tenant_db']) {
            return $out;
        }
        $mb = $this->probe->bytes($cid);
        $out['tenant_db_mb'] = StatsApi::mb($mb);

        $out['systems'] = $this->probe->count($cid, 'system_apps');

        $last = null;
        foreach ($this->columnTables($cid) as $t) {
            $q = $this->probe->table($cid, $t);
            if ($this->probe->hasColumn($cid, $t, 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            foreach ((clone $q)->selectRaw('node_type, COUNT(*) AS c')->groupBy('node_type')->get() as $r) {
                $type = in_array((string) $r->node_type, self::NODE_TYPES, true) ? (string) $r->node_type : 'other';
                $out['columns_by_type'][$type] += (int) $r->c;
                $out['columns_total'] += (int) $r->c;
            }
            $max = (clone $q)->max('updated_at');
            if ($max !== null && ($last === null || (string) $max > (string) $last)) {
                $last = $max;
            }
        }
        $out['last_column_updated_at'] = StatsApi::iso($last);

        if ($this->probe->hasTable($cid, 'iam_user')) {
            $members = $this->probe->table($cid, 'iam_user');
            if ($this->probe->hasColumn($cid, 'iam_user', 'deleted_at')) {
                $members->whereNull('deleted_at');
            }
            if ($this->probe->hasColumn($cid, 'iam_user', 'employment_status')) {
                $members->where(fn ($w) => $w->where('employment_status', 1)->orWhereNull('employment_status'));
            }
            $members->where('company_id', $cid);
            $out['members'] = (int) (clone $members)->count();
            $out['admins'] = (int) (clone $members)->whereIn('permission_level', ['super_admin', 'admin'])->count();
            $owner = (clone $members)->where('permission_level', 'super_admin')->orderBy('id')->value('user_id');
            $out['owner_user_id'] = $owner !== null ? (int) $owner : null;
        }

        $out['depts'] = $this->countAlive($cid, 'org_dept');

        $out['dashboard_versions'] = $this->probe->count($cid, 'dashboard_definitions');
        $out['dashboards'] = $out['dashboard_versions'] > 0 ? (int) $this->probe->table($cid, 'dashboard_definitions')->distinct()->count('column_id') : 0;
        $out['aggregate_versions'] = $this->probe->count($cid, 'aggregate_definitions');
        $out['aggregates'] = $out['aggregate_versions'] > 0 ? (int) $this->probe->table($cid, 'aggregate_definitions')->distinct()->count('column_id') : 0;

        $out['qr_codes'] = $this->countAlive($cid, 'qr_code');
        $out['msg_tasks'] = $this->probe->hasColumn($cid, 'taskmessage', 'isdel')
            ? $this->probe->count($cid, 'taskmessage', fn ($q) => $q->where(fn ($w) => $w->where('isdel', 0)->orWhereNull('isdel')))
            : $this->probe->count($cid, 'taskmessage');

        return $out;
    }

    private function countAlive(int $cid, string $table): int
    {
        if (! $this->probe->hasTable($cid, $table)) {
            return 0;
        }

        return $this->probe->hasColumn($cid, $table, 'deleted_at')
            ? $this->probe->count($cid, $table, fn ($q) => $q->whereNull('deleted_at'))
            : $this->probe->count($cid, $table);
    }

    /** @return list<string> 旧单表 system_columns + B1 分表 system_<app>_columns（存在的才算） */
    private function columnTables(int $cid): array
    {
        $prefix = preg_quote((string) config('tenant.app_table_prefix', 'system_'), '/');
        $tables = $this->probe->tablesMatching($cid, '/^'.$prefix.'\d+_columns$/');
        if ($this->probe->hasTable($cid, 'system_columns')) {
            array_unshift($tables, 'system_columns');
        }

        return $tables;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int> 当前订阅的 plan_id（company_subscriptions.is_current）
     */
    private function currentPlans(array $ids): array
    {
        if (! Schema::hasTable('company_subscriptions')) {
            return [];
        }
        $out = [];
        foreach (DB::table('company_subscriptions')->whereIn('company_id', $ids)->where('is_current', 1)->orderBy('id')->get(['company_id', 'plan_id']) as $r) {
            if ((int) $r->plan_id > 0) {
                $out[(int) $r->company_id] = (int) $r->plan_id;
            }
        }

        return $out;
    }

    /** 上游口径（CompanyRoleQuotaService）：套餐 max_employees，问 rules-service；问不到 null */
    private function maxEmployees(int $planId): ?int
    {
        if ($planId <= 0) {
            return null;
        }
        if (! array_key_exists($planId, $this->planEmployees)) {
            try {
                $q = app(RulesPlanClient::class)->planRoleQuotas($planId);
                $v = is_array($q) ? ($q['max_employees'] ?? null) : null;
                $this->planEmployees[$planId] = is_numeric($v) ? (int) $v : null;
            } catch (Throwable) {
                $this->planEmployees[$planId] = null;
            }
        }

        return $this->planEmployees[$planId];
    }

    // ------------------------------------------------------------------ 清单 ------------------------------------------------------------------

    public function inventory(int $cid): JsonResponse
    {
        try {
            $this->probe->load([$cid]);
            $summary = $this->summary($cid);
            $summary = ['exists' => DB::table('companies')->where('id', $cid)->exists()] + $summary;
            $planId = $this->currentPlans([$cid])[$cid] ?? (int) (DB::table('companies')->where('id', $cid)->value('plan_id') ?? 0);
            $summary['max_employees'] = $summary['exists'] ? $this->maxEmployees($planId) : null;

            $systems = [];
            $truncated = false;
            if ($summary['tenant_db'] && $this->probe->hasTable($cid, 'system_apps')) {
                $apps = $this->probe->table($cid, 'system_apps')->orderBy('id')->limit(self::MAX_SYSTEMS + 1)->get(['id', 'name', 'updated_at']);
                if ($apps->count() > self::MAX_SYSTEMS) {
                    $truncated = true;
                    $apps = $apps->take(self::MAX_SYSTEMS);
                }
                $sort = 0;
                foreach ($apps as $a) {
                    [$columns, $cut] = $this->columnsOf($cid, (int) $a->id);
                    $truncated = $truncated || $cut;
                    $systems[] = [
                        'id' => (int) $a->id,
                        'name' => (string) $a->name,
                        'sort' => ++$sort,
                        'updated_at' => StatsApi::iso($a->updated_at),
                        'columns' => $columns,
                    ];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库暂时取不到', 503);
        }

        return StatsApi::ok('company', [
            'company_id' => $cid,
            'summary' => $summary,
            'systems' => $systems,
            'counts' => ['qr_codes' => $summary['qr_codes'], 'msg_tasks' => $summary['msg_tasks']],
            'truncated' => $truncated,
        ]);
    }

    /** @return array{0: list<array<string, mixed>>, 1: bool} */
    private function columnsOf(int $cid, int $systemId): array
    {
        $prefix = (string) config('tenant.app_table_prefix', 'system_');
        $split = $prefix.$systemId.'_columns';
        $out = [];
        foreach ([$split, 'system_columns'] as $t) {
            if (! $this->probe->hasTable($cid, $t)) {
                continue;
            }
            $q = $this->probe->table($cid, $t)->where('system_app_id', $systemId);
            if ($this->probe->hasColumn($cid, $t, 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->orderBy('sort_no')->orderBy('id')->limit(self::MAX_COLUMNS_PER_SYSTEM + 1 - count($out))->get(['id', 'parent_id', 'name', 'node_type', 'sort_no', 'status', 'updated_at']) as $r) {
                $out[] = [
                    'id' => (int) $r->id,
                    'parent_id' => (int) ($r->parent_id ?? 0),
                    'name' => (string) $r->name,
                    'node_type' => (string) $r->node_type,
                    'sort' => is_numeric($r->sort_no) ? $r->sort_no + 0 : null,
                    'status' => $r->status !== null ? (string) $r->status : null,
                    'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
            if (count($out) > self::MAX_COLUMNS_PER_SYSTEM) {
                return [array_slice($out, 0, self::MAX_COLUMNS_PER_SYSTEM), true];
            }
        }

        return [$out, false];
    }

    // ------------------------------------------------------------------ 定义 ------------------------------------------------------------------

    /** 仪表盘 / 聚合栏目的定义（最新版本）；其他 node_type、栏目不在 / 已删 → 404 */
    public function column(int $cid, int $colId): JsonResponse
    {
        try {
            $this->probe->load([$cid]);
            $col = null;
            foreach ($this->probe->exists($cid) ? $this->columnTables($cid) : [] as $t) {
                $q = $this->probe->table($cid, $t)->where('id', $colId);
                if ($this->probe->hasColumn($cid, $t, 'deleted_at')) {
                    $q->whereNull('deleted_at');
                }
                $col = $q->first(['id', 'system_app_id', 'name', 'node_type', 'updated_at']);
                if ($col !== null) {
                    break;
                }
            }
            if ($col === null || ! in_array((string) $col->node_type, ['dashboard', 'aggregate'], true)) {
                return StatsApi::error('NOT_FOUND', '定义不存在', 404);
            }
            $kind = (string) $col->node_type;
            $table = $kind === 'dashboard' ? 'dashboard_definitions' : 'aggregate_definitions';
            $def = $this->probe->hasTable($cid, $table)
                ? $this->probe->table($cid, $table)->where('column_id', $colId)->where('system_app_id', (int) $col->system_app_id)
                    ->orderByDesc('version')->orderByDesc('id')->first(['id', 'version', 'schema_json', 'updated_at'])
                : null;
            if ($def === null) {
                return StatsApi::error('NOT_FOUND', '定义不存在', 404);
            }
            $schema = is_string($def->schema_json) ? json_decode($def->schema_json, true) : null;
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库暂时取不到', 503);
        }

        return StatsApi::definition('company', $cid, $kind, $colId, (string) $col->name, $def->updated_at ?? $col->updated_at,
            $this->stripSamples(StatsApi::maskSecrets(is_array($schema) ? $schema : [])),
            ['system_id' => (int) $col->system_app_id, 'version' => (int) $def->version]);
    }

    /**
     * 定义里若带了预览 / 示例数据（sampleData、mockData、previewData、demoData、cachedRows…），整段去掉：那是业务数据，不是定义。
     *
     * @param  mixed  $v
     * @return mixed
     */
    private function stripSamples($v)
    {
        if (! is_array($v)) {
            return $v;
        }
        $out = [];
        foreach ($v as $k => $item) {
            if (is_string($k) && preg_match('/^(sample|mock|preview|demo|cached?)_?(data|rows|records|result)s?$/i', $k)) {
                continue;
            }
            $out[$k] = $this->stripSamples($item);
        }

        return $out;
    }
}
