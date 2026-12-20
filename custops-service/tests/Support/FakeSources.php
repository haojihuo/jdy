<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 各服务 customer-stats / inventory / 定义接口的假实现（按 C0 §3 的键），给 custops 测试用。
 * 每个服务一个 host（http://<service>.test，见 phpunit.xml）；会校验口令头，口令不对回 403。
 *   $f->companies[cid] = 名单项；$f->stats[service][cid] = 批量条目；$f->inventory[service][cid] = inventory data；
 *   $f->down[service] = 'timeout' | 500 | 'bad_json'：模拟该服务故障。
 */
final class FakeSources
{
    /** @var array<int, array<string, mixed>> */
    public array $companies = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $stats = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $inventory = [];

    /** @var array<string, array<string, array<string, mixed>>> service => "cid/rel" => data */
    public array $definitions = [];

    /** @var array<string, string|int> */
    public array $down = [];

    /** @var list<string> 收到的请求（service + path），断言用 */
    public array $hits = [];

    /** X3 / E4：所有源都只认独立统计口令（phpunit.xml CS_CUSTOMER_STATS_TOKEN=tok-stats）；ai 另要自己的内部口令 */
    public const STATS_HEADER = 'X-Customer-Stats-Token';

    public const SERVICES = ['company', 'users', 'forms', 'workflow', 'print', 'datafactory', 'oss', 'billing', 'partner', 'market', 'installer', 'ai', 'page', 'survey', 'docgen', 'weboffice'];

    /** 上游 7 个服务另要 X-Internal-Service-Token（只为过它们的全局守卫；phpunit.xml CS_SRC_<上游>_TOKEN=tok-internal） */
    public const UPSTREAM = ['company', 'users', 'forms', 'workflow', 'print', 'datafactory', 'oss'];

    /** 各服务原来的内部口令头：custops 不能再带给别的服务（上游 7 个的全局守卫口令、ai 自己的除外） */
    public const LEGACY_HEADERS = ['X-Internal-Service-Token', 'X-Billing-Internal-Token', 'X-Partner-Internal-Token', 'X-Market-Internal-Token',
        'X-Installer-Internal-Token', 'X-Docgen-Internal-Token', 'X-Gateway-Internal-Token'];


    public const PREFIX = [
        'billing' => '/api/v1/internal/billing', 'partner' => '/api/v1/internal/partner', 'market' => '/api/v1/internal/market',
        'installer' => '/api/v1/internal/installer', 'ai' => '/api/v1/ai/internal', 'page' => '/api/v1/internal/page',
        'survey' => '/api/v1/internal/survey', 'docgen' => '/api/v1/internal/docgen', 'weboffice' => '/api/v1/internal/weboffice',
    ];

    public static function standard(): self
    {
        $f = new self();
        $now = now('Asia/Shanghai');
        $f->companies = [
            1 => ['id' => 1, 'name' => '平台公司', 'code' => 'P1', 'status' => 'active', 'registered_at' => '2026-01-01T00:00:00+08:00', 'cert_status' => 'approved', 'industry' => null, 'region' => null, 'follower_names' => []],
            12 => ['id' => 12, 'name' => '杭州甲公司', 'code' => 'A12', 'status' => 'active', 'registered_at' => $now->copy()->subDays(100)->toIso8601String(), 'cert_status' => 'approved', 'industry' => '制造业', 'region' => '浙江省 杭州市', 'follower_names' => ['运营小王']],
            13 => ['id' => 13, 'name' => '宁波乙公司', 'code' => 'B13', 'status' => 'active', 'registered_at' => $now->copy()->subDays(3)->toIso8601String(), 'cert_status' => 'none', 'industry' => '零售', 'region' => '浙江省 宁波市', 'follower_names' => []],
            14 => ['id' => 14, 'name' => '桥接丙公司', 'code' => 'C14', 'status' => 'suspended', 'registered_at' => '2026-06-01T00:00:00+08:00', 'cert_status' => 'none', 'industry' => null, 'region' => null, 'follower_names' => []],
        ];
        $f->stats = [
            'company' => [
                12 => ['exists' => true, 'tenant_db' => true, 'systems' => 4, 'columns_total' => 30, 'columns_by_type' => ['group' => 4, 'form' => 10, 'flow_form' => 5, 'dashboard' => 2, 'aggregate' => 1, 'custom_page' => 0, 'other' => 0], 'members' => 25, 'admins' => 2, 'depts' => 5, 'dashboards' => 2, 'aggregates' => 1, 'qr_codes' => 3, 'msg_tasks' => 1, 'tenant_db_mb' => 12.5, 'owner_user_id' => 501, 'max_employees' => 50],
                13 => ['exists' => true, 'tenant_db' => false, 'systems' => 0, 'columns_total' => 0, 'columns_by_type' => ['group' => 0, 'form' => 0, 'flow_form' => 0, 'dashboard' => 0, 'aggregate' => 0, 'custom_page' => 0, 'other' => 0], 'members' => 1, 'admins' => 1, 'depts' => 0, 'dashboards' => 0, 'aggregates' => 0, 'qr_codes' => 0, 'msg_tasks' => 0, 'tenant_db_mb' => 0, 'owner_user_id' => 601, 'max_employees' => 5],
            ],
            'users' => [
                12 => ['memberships' => 26, 'members_active' => 24, 'members_frozen' => 2, 'last_entered_at' => $now->copy()->subHours(5)->toIso8601String(), 'last_login_at' => $now->copy()->subHours(5)->toIso8601String(), 'owner_user_id' => 501],
                13 => ['memberships' => 1, 'members_active' => 1, 'members_frozen' => 0, 'last_entered_at' => $now->copy()->subDays(2)->toIso8601String(), 'last_login_at' => null, 'owner_user_id' => 601],
            ],
            'forms' => [
                12 => ['tenant_db' => true, 'forms_total' => 15, 'records_total' => 5200, 'records_30d' => 300, 'last_record_at' => $now->copy()->subHours(2)->toIso8601String(), 'mongo_mb' => 4.25],
                13 => ['tenant_db' => false, 'forms_total' => 0, 'records_total' => 0, 'records_30d' => 0, 'last_record_at' => null, 'mongo_mb' => null],
            ],
            'oss' => [
                12 => ['files' => 120, 'storage_mb' => 300.5, 'recycle_files' => 2, 'recycle_mb' => 1.0],
                13 => ['files' => 0, 'storage_mb' => 0, 'recycle_files' => 0, 'recycle_mb' => 0],
            ],
            'billing' => [
                1 => ['edition_code' => 'INTERNAL', 'edition_name' => '内部版', 'cycle' => null, 'sub_status' => 'active', 'is_trial' => false, 'is_paid' => false, 'expires_at' => null, 'grace_ends_at' => null, 'wallet_cash_cents' => 0, 'wallet_gift_cents' => 0, 'wallet_frozen_cents' => 0, 'overage_pending_cents' => 0, 'ai_points_month' => 0, 'ai_points_limit' => null, 'paid_12m_cents' => 0, 'quota_max_ratio' => null, 'is_platform' => true, 'is_bridge' => false, 'is_sandbox' => false],
                12 => ['edition_code' => 'PRO', 'edition_name' => '专业版', 'cycle' => 'YEAR', 'sub_status' => 'active', 'is_trial' => false, 'is_paid' => true, 'expires_at' => $now->copy()->addDays(20)->toIso8601String(), 'grace_ends_at' => null, 'wallet_cash_cents' => 150000, 'wallet_gift_cents' => 5000, 'wallet_frozen_cents' => 0, 'overage_pending_cents' => 0, 'ai_points_month' => 800, 'ai_points_limit' => 2000, 'paid_12m_cents' => 980000, 'quota_max_ratio' => 0.4, 'is_platform' => false, 'is_bridge' => false, 'is_sandbox' => false],
                13 => ['edition_code' => 'FREE', 'edition_name' => '免费版', 'cycle' => null, 'sub_status' => 'trial', 'is_trial' => true, 'is_paid' => false, 'expires_at' => $now->copy()->addDays(80)->toIso8601String(), 'grace_ends_at' => null, 'wallet_cash_cents' => 0, 'wallet_gift_cents' => 0, 'wallet_frozen_cents' => 0, 'overage_pending_cents' => 0, 'ai_points_month' => 10, 'ai_points_limit' => 100, 'paid_12m_cents' => 0, 'quota_max_ratio' => 0.1, 'is_platform' => false, 'is_bridge' => false, 'is_sandbox' => false],
                14 => ['edition_code' => 'BASIC', 'edition_name' => '基础版', 'cycle' => 'MONTH', 'sub_status' => 'expired', 'is_trial' => false, 'is_paid' => true, 'expires_at' => $now->copy()->subDays(40)->toIso8601String(), 'grace_ends_at' => null, 'wallet_cash_cents' => 0, 'wallet_gift_cents' => 0, 'wallet_frozen_cents' => 0, 'overage_pending_cents' => 1200, 'ai_points_month' => 0, 'ai_points_limit' => 100, 'paid_12m_cents' => 0, 'quota_max_ratio' => null, 'is_platform' => false, 'is_bridge' => true, 'is_sandbox' => false],
            ],
            'partner' => [
                12 => ['source' => 'partner', 'subject_id' => 77, 'subject_name' => '杭州服务商', 'bound_at' => '2026-09-01T10:00:00+08:00', 'active_days_30d' => 22, 'active_days_prev_30d' => 20, 'dau' => 10, 'wau' => 15, 'mau' => 18, 'last_active_day' => $now->copy()->subDay()->toDateString(), 'complaints_open' => 0, 'complaints_open_high' => 0, 'delegations_active' => 1, 'sandboxes' => 0],
                13 => ['source' => 'natural', 'subject_id' => null, 'subject_name' => null, 'bound_at' => null, 'active_days_30d' => 2, 'active_days_prev_30d' => 0, 'dau' => 0, 'wau' => 1, 'mau' => 1, 'last_active_day' => $now->copy()->subDays(2)->toDateString(), 'complaints_open' => 1, 'complaints_open_high' => 0, 'delegations_active' => 0, 'sandboxes' => 0],
            ],
            'market' => [
                12 => ['licenses' => 3, 'licenses_active' => 2, 'orders' => 4, 'orders_paid_cents' => 50000, 'after_sales_open' => 0],
                13 => ['licenses' => 0, 'licenses_active' => 0, 'orders' => 0, 'orders_paid_cents' => 0, 'after_sales_open' => 0],
            ],
            'installer' => [
                12 => ['installations' => 2, 'installations_active' => 2, 'tasks_failed_90d' => 0, 'residuals' => 0],
                13 => ['installations' => 0, 'installations_active' => 0, 'tasks_failed_90d' => 0, 'residuals' => 0],
            ],
            'datafactory' => [12 => ['flows' => 3, 'flows_published' => 2, 'schedules' => 1, 'runs_30d' => 40, 'runs_failed_30d' => 1, 'result_tables' => 2, 'result_rows' => 1000]],
        ];
        $f->inventory = [
            'company' => [12 => ['systems' => [['id' => 3, 'name' => '采购系统', 'sort' => 1, 'updated_at' => '2026-12-01T10:00:00+08:00', 'columns' => [['id' => 45, 'parent_id' => 0, 'name' => '采购申请', 'node_type' => 'flow_form', 'sort' => 1, 'updated_at' => '2026-12-01T10:00:00+08:00']]]], 'counts' => ['qr_codes' => 3, 'msg_tasks' => 1]]],
            'users' => [12 => ['members' => [['user_id' => 501, 'member_status' => 'active', 'is_owner' => true, 'joined_at' => '2026-01-01T00:00:00+08:00', 'last_entered_at' => '2026-12-08T09:00:00+08:00', 'mobile' => '13812345678']]]],
            'forms' => [12 => ['columns' => ['45' => ['records' => 120, 'records_30d' => 3, 'versions' => 4, 'last_record_at' => '2026-12-08T08:00:00+08:00', 'updated_at' => '2026-12-01T10:00:00+08:00']]]],
            'workflow' => [12 => ['columns' => ['45' => ['flows' => 1, 'instances' => 40, 'instances_30d' => 2, 'flow_updated_at' => '2026-12-01T10:00:00+08:00']]]],
            'print' => [12 => ['templates' => [['id' => 7, 'name' => '采购单', 'system_id' => 3, 'column_id' => 45, 'updated_at' => '2026-12-01T10:00:00+08:00']]]],
            'datafactory' => [12 => ['flows' => [['id' => 9, 'name' => '日汇总', 'status' => 'published', 'published' => true, 'scheduled' => true, 'runs_30d' => 30, 'runs_failed_30d' => 1, 'last_run_at' => '2026-12-08T01:00:00+08:00', 'updated_at' => '2026-11-01T10:00:00+08:00']]]],
            'page' => [12 => ['pages' => []]],
            'ai' => [12 => ['by_scene' => [['scene' => 'gen', 'calls' => 3, 'points' => 300, 'failed' => 0]], 'by_model' => [['model' => 'deepseek', 'calls' => 3, 'points' => 300, 'tokens' => 9000]], 'top_users' => [['user_id' => 501, 'points' => 300]], 'gen_sessions' => [], 'tools' => []]],
            'survey' => [12 => ['surveys' => [['id' => 2, 'title' => '满意度', 'status' => 'published', 'responses' => 50, 'updated_at' => '2026-11-01T10:00:00+08:00']]]],
            'docgen' => [12 => ['rules' => []]],
            'billing' => [12 => ['meters' => [['meter_key' => 'ai_points', 'name' => 'AI 点数', 'used' => 800, 'limit' => 2000, 'overage' => 0]], 'usage_trend' => [], 'packs' => []]],
            'partner' => [12 => ['binding' => ['subject_id' => 77, 'subject_name' => '杭州服务商', 'source' => 'partner', 'status' => 'ACTIVE', 'bound_at' => '2026-09-01T10:00:00+08:00', 'effective_at' => '2026-09-01T10:00:00+08:00'], 'binding_changes' => [], 'delegations' => [], 'complaints' => [], 'active_trend_30d' => [['day' => '2026-12-07', 'users' => 10]]]],
            'market' => [12 => ['licenses' => [['id' => 1, 'product_code' => 'crm', 'product_name' => 'CRM', 'state' => 'ACTIVE', 'expires_at' => null, 'seats' => 10]], 'orders' => [], 'after_sales' => []]],
            'installer' => [12 => ['installations' => [], 'tasks' => []]],
        ];
        $f->definitions = [
            'forms' => ['12/forms/45/schema' => ['service' => 'forms', 'company_id' => 12, 'kind' => 'form_schema', 'id' => '45', 'name' => '采购申请', 'updated_at' => '2026-12-01T10:00:00+08:00',
                'definition' => ['version' => 4, 'fields' => [['key' => 'amount', 'label' => '金额', 'type' => 'number', 'required' => true], ['key' => 'contact', 'label' => '联系人（例 13900001111）', 'type' => 'text']], 'api_token' => 'should-be-dropped']]],
        ];

        return $f;
    }

    public function install(): self
    {
        Http::fake(function (Request $request) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);
            $service = str_ends_with($host, '.test') ? substr($host, 0, -5) : $host;
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (! in_array($service, self::SERVICES, true)) {
                return null;   // 不是数据源（如 log.test）：交给后面注册的 fake
            }
            $this->hits[] = $service.' '.$path;
            if ($request->header(self::STATS_HEADER) !== ['tok-stats']) {
                return Http::response(['code' => 'INTERNAL_TOKEN_INVALID', 'message' => 'x', 'data' => null], 403);
            }
            if ($service === 'ai' && $request->header('X-Ai-Internal-Token') !== ['tok-ai']) {
                return Http::response(['code' => 'AI_INTERNAL_ONLY', 'message' => 'x', 'data' => null], 403);
            }
            $upstream = in_array($service, self::UPSTREAM, true);
            if ($upstream && $request->header('X-Internal-Service-Token') !== ['tok-internal']) {
                return Http::response(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => 'x', 'data' => null], 403);
            }
            foreach (self::LEGACY_HEADERS as $h) {
                if ($request->hasHeader($h) && ! ($upstream && $h === 'X-Internal-Service-Token')) {
                    return Http::response(['code' => 'LEGACY_TOKEN_SENT', 'message' => 'custops 不该再带 '.$h, 'data' => null], 400);
                }
            }
            $mode = $this->down[$service] ?? null;
            if ($mode === 'timeout') {
                return Http::failedConnection('cURL error 28: Operation timed out after 2001 milliseconds');
            }
            if ($mode === 'refused') {
                return Http::failedConnection('cURL error 7: Failed to connect');
            }
            if ($mode === 'bad_json') {
                return Http::response('<html>502</html>', 200);
            }
            if (is_int($mode)) {
                return Http::response(['code' => 'X', 'message' => 'x', 'data' => null], $mode);
            }
            $prefix = (self::PREFIX[$service] ?? '/api/v1/internal').'/customer-stats';
            if (! str_starts_with($path, $prefix)) {
                return Http::response(['code' => 'NOT_FOUND', 'message' => 'x', 'data' => null], 404);
            }
            $rel = substr($path, strlen($prefix));
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return $this->route($service, $rel, $q);
        });

        return $this;
    }

    private function route(string $service, string $rel, array $q): mixed
    {
        $ok = fn (array $data) => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $data], 200);
        if ($rel === '/companies' && $service === 'company') {
            $after = (int) ($q['after_id'] ?? 0);
            $limit = (int) ($q['limit'] ?? 200);
            $items = array_values(array_filter($this->companies, fn ($c) => $c['id'] > $after));
            $page = array_slice($items, 0, $limit);
            $next = count($items) > $limit ? end($page)['id'] : null;

            return $ok(['items' => $page, 'next_after_id' => $next]);
        }
        if ($rel === '') {
            $ids = array_map('intval', explode(',', (string) ($q['company_ids'] ?? '')));
            if (count($ids) > 200) {
                return Http::response(['code' => 'TOO_MANY_IDS', 'message' => 'x', 'data' => null], 422);
            }
            $out = [];
            foreach ($ids as $id) {
                $out[(string) $id] = $this->stats[$service][$id] ?? [];
            }

            return $ok(['service' => $service, 'schema_version' => 1, 'generated_at' => now()->toIso8601String(), 'companies' => $out]);
        }
        if (preg_match('#^/(\d+)/inventory$#', $rel, $m) === 1) {
            $cid = (int) $m[1];

            return $ok(['service' => $service, 'schema_version' => 1, 'company_id' => $cid, 'summary' => $this->stats[$service][$cid] ?? []] + ($this->inventory[$service][$cid] ?? []) + ['truncated' => false]);
        }
        $key = ltrim($rel, '/');
        if (isset($this->definitions[$service][$key])) {
            return $ok($this->definitions[$service][$key]);
        }

        return Http::response(['code' => 'NOT_FOUND', 'message' => 'x', 'data' => null], 404);
    }
}
