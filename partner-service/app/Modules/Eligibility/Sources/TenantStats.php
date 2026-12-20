<?php

namespace App\Modules\Eligibility\Sources;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * 跨租户只读统计（契约 §1：账号 jdy2_partner_ro，只有 SELECT；连接名 central_ro 由 A 在 config/database.php 定义）。
 *
 * 表名三套并存（study/05 §1.2，2026-12-07 已只读核对线上库）：
 *   - forms / 栏目：旧单表 form_designer_definitions、form_instances_index（TENANT_APP_DB_ENABLED 关）
 *                   开关打开后变成 system_<app>_form_definitions、system_<app>_form_instances_index
 *   - print：按系统分表 system_<app>_print_templates（线上 print 开了开关）；旧单表 print_templates 也兼容
 *   - workflow：恒按系统分表 system_<app>_approval_flows / _approval_instances
 * 适配方式：先列出租户库的全部表名，再把「旧单表 + 所有 system_<n>_<后缀>」加起来，三套命名都能算对。
 *
 * 只读库未配置（PARTNER_RO_DB_PASSWORD 为空）时所有方法返回 null，指标显示「暂不可用」。
 * 单测里用子类替身。
 */
class TenantStats
{
    /** 中心库名（只读账号必须对这些库有 SELECT；默认值 = 线上实际库名） */
    public const DBS = [
        'company' => 'jdy2_newcube_company',
        'users' => 'jdy2_newcube_users',
        'ai' => 'jdy2_newcube_ai',
        'df' => 'jdy2_newcube_data_factory',
        'page' => 'jdy2_page',
        'survey' => 'jdy2_survey',
        'docgen' => 'jdy2_docgen',
    ];

    /** @var array<int, list<string>> */
    private array $tableCache = [];

    public function enabled(): bool
    {
        return (bool) config('partner.ro_enabled', false);
    }

    protected function db(): ConnectionInterface
    {
        return DB::connection((string) config('partner.ro_connection', 'central_ro'));
    }

    protected function dbName(string $k): string
    {
        $v = config('partner.ro_dbs.'.$k);

        return is_string($v) && $v !== '' ? $v : self::DBS[$k];
    }

    protected function tenantDb(int $companyId): string
    {
        return (string) config('partner.tenant_db_prefix', 'jdy2_company_').$companyId;
    }

    /** 安全拼接库名.表名（只允许字母数字下划线，防注入） */
    protected function q(string $db, string $table): string
    {
        foreach ([$db, $table] as $s) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', $s)) {
                throw new \InvalidArgumentException('bad identifier');
            }
        }

        return '`'.$db.'`.`'.$table.'`';
    }

    /** @return list<string>|null */
    protected function tenantTables(int $companyId): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        if (! isset($this->tableCache[$companyId])) {
            $rows = $this->db()->select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ?', [$this->tenantDb($companyId)]);
            $this->tableCache[$companyId] = array_map(static fn ($r) => (string) ($r->t ?? $r->TABLE_NAME ?? ''), $rows);
        }

        return $this->tableCache[$companyId];
    }

    /**
     * 某一族表的全部实际表名：旧单表名 $legacy（可空）+ system_<n>_<suffix>。
     *
     * @return list<string>|null
     */
    public function family(int $companyId, ?string $legacy, string $suffix): ?array
    {
        $all = $this->tenantTables($companyId);
        if ($all === null) {
            return null;
        }
        $out = [];
        foreach ($all as $t) {
            if (($legacy !== null && $t === $legacy) || preg_match('/^system_\d+_'.preg_quote($suffix, '/').'$/', $t)) {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** 对一族表各自跑同一个计数 SQL（{t} 换成表名）后求和 */
    protected function sumFamily(int $companyId, ?string $legacy, string $suffix, string $sqlTpl, array $bind = []): ?int
    {
        $tables = $this->family($companyId, $legacy, $suffix);
        if ($tables === null) {
            return null;
        }
        $sum = 0;
        foreach ($tables as $t) {
            $sql = str_replace('{t}', $this->q($this->tenantDb($companyId), $t), $sqlTpl);
            $sum += (int) ($this->db()->selectOne($sql, $bind)->c ?? 0);
        }

        return $sum;
    }

    protected function scalar(string $sql, array $bind = []): ?int
    {
        if (! $this->enabled()) {
            return null;
        }
        $r = $this->db()->selectOne($sql, $bind);

        return $r === null ? 0 : (int) ($r->c ?? 0);
    }

    // ---------------- 中心库 ----------------

    /** @return array<string, mixed>|null companies 行 */
    public function company(int $companyId): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $r = $this->db()->selectOne('SELECT id, status, registered_at, created_at, suspended_at FROM '.$this->q($this->dbName('company'), 'companies').' WHERE id = ?', [$companyId]);

        return $r === null ? [] : (array) $r;
    }

    /** @return array<string, mixed>|null 认证资料（不存在返回 []） */
    public function certProfile(int $companyId): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $r = $this->db()->selectOne('SELECT credit_code, enterprise_type, business_scope, register_date, register_address, business_address, legal_representative, certified_at FROM '
            .$this->q($this->dbName('company'), 'company_cert_profiles').' WHERE company_id = ?', [$companyId]);

        return $r === null ? [] : (array) $r;
    }

    /**
     * 企业的超管 / 管理员账号情况（users 库 user_companies + users）。
     *
     * @param  list<string>  $levels
     * @return list<array<string, mixed>>|null
     */
    public function staffUsers(int $companyId, array $levels = ['super_admin']): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $in = implode(',', array_fill(0, count($levels), '?'));
        $rows = $this->db()->select('SELECT u.id, u.mobile, u.status, u.wechat_unionid, u.wechat_openid, uc.permission_level FROM '
            .$this->q($this->dbName('users'), 'user_companies').' uc JOIN '.$this->q($this->dbName('users'), 'users')
            .' u ON u.id = uc.user_id WHERE uc.company_id = ? AND uc.member_status = ? AND uc.permission_level IN ('.$in.')',
            array_merge([$companyId, 'active'], $levels));

        return array_map(static fn ($r) => (array) $r, $rows);
    }

    /**
     * 用户姓名（users.name，没有就用 username）；只读库不可用时返回 []。流程详情 / 任务列表显示申请人、认领人用。
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || ! $this->enabled()) {
            return [];
        }
        try {
            $rows = $this->db()->select('SELECT id, name, username FROM '.$this->q($this->dbName('users'), 'users').' WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = (string) (($r->name ?? '') !== '' ? $r->name : ($r->username ?? ''));
        }

        return $out;
    }

    // ---------------- 租户库 ----------------

    public function memberCount(int $companyId): ?int
    {
        if ($this->tenantTables($companyId) === null) {
            return null;
        }
        if (! in_array('iam_user', $this->tenantTables($companyId), true)) {
            return 0;
        }

        return $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->tenantDb($companyId), 'iam_user').' WHERE deleted_at IS NULL AND (employment_status IS NULL OR employment_status = 1)');
    }

    public function systemCount(int $companyId): ?int
    {
        $t = $this->tenantTables($companyId);
        if ($t === null) {
            return null;
        }

        return in_array('system_apps', $t, true) ? $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->tenantDb($companyId), 'system_apps')) : 0;
    }

    /** 表单数（每个栏目只算一次，不按版本行重复计）；nodeType = all | form | flow_form */
    public function formCount(int $companyId, string $nodeType = 'all'): ?int
    {
        $t = $this->tenantTables($companyId);
        if ($t === null) {
            return null;
        }
        if ($nodeType === 'all') {
            return $this->sumFamily($companyId, 'form_designer_definitions', 'form_definitions', 'SELECT COUNT(DISTINCT column_id) c FROM {t}');
        }
        // 按栏目类型过滤：栏目表也有旧单表 / 分表两套
        $cols = $this->family($companyId, 'system_columns', 'columns') ?? [];
        $ids = [];
        foreach ($cols as $ct) {
            foreach ($this->db()->select('SELECT id FROM '.$this->q($this->tenantDb($companyId), $ct).' WHERE node_type = ? AND deleted_at IS NULL', [$nodeType]) as $r) {
                $ids[(int) $r->id] = true;
            }
        }
        if ($ids === []) {
            return 0;
        }
        $n = 0;
        foreach ($this->family($companyId, 'form_designer_definitions', 'form_definitions') ?? [] as $ft) {
            foreach ($this->db()->select('SELECT DISTINCT column_id FROM '.$this->q($this->tenantDb($companyId), $ft)) as $r) {
                $n += isset($ids[(int) $r->column_id]) ? 1 : 0;
            }
        }

        return $n;
    }

    public function approvalFlowCount(int $companyId): ?int
    {
        return $this->sumFamily($companyId, null, 'approval_flows', "SELECT COUNT(DISTINCT column_id) c FROM {t} WHERE status IN ('active','enabled','published')");
    }

    public function approvalsDone(int $companyId, ?int $windowDays, string $result): ?int
    {
        $where = $result === 'approved' ? "status = 'approved'" : "status IN ('approved','rejected','withdrawn','cancelled','terminated')";
        $bind = [];
        if ($windowDays !== null && $windowDays > 0) {
            $where .= ' AND ended_at >= ?';
            $bind[] = now()->subDays($windowDays)->toDateTimeString();
        }

        return $this->sumFamily($companyId, null, 'approval_instances', 'SELECT COUNT(*) c FROM {t} WHERE '.$where, $bind);
    }

    public function printTemplateCount(int $companyId): ?int
    {
        return $this->sumFamily($companyId, 'print_templates', 'print_templates', 'SELECT COUNT(*) c FROM {t} WHERE deleted_at IS NULL');
    }

    public function dashboardCount(int $companyId): ?int
    {
        $t = $this->tenantTables($companyId);
        if ($t === null) {
            return null;
        }
        $n = 0;
        foreach (['dashboard_definitions', 'aggregate_definitions'] as $tb) {
            if (in_array($tb, $t, true)) {
                $n += (int) $this->scalar('SELECT COUNT(DISTINCT column_id) c FROM '.$this->q($this->tenantDb($companyId), $tb));
            }
        }

        return $n;
    }

    public function recordsTotal(int $companyId): ?int
    {
        return $this->sumFamily($companyId, 'form_instances_index', 'form_instances_index', 'SELECT COUNT(*) c FROM {t}');
    }

    public function recordsAdded(int $companyId, int $days): ?int
    {
        return $this->sumFamily($companyId, 'form_instances_index', 'form_instances_index', 'SELECT COUNT(*) c FROM {t} WHERE created_at >= ?', [now()->subDays($days)->toDateTimeString()]);
    }

    // ---------------- 其他服务的库 ----------------

    public function dfFlows(int $companyId): ?int
    {
        return $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->dbName('df'), 'df_flows').' WHERE company_id = ? AND publish_status = 1', [$companyId]);
    }

    public function customPages(int $companyId, bool $publishedOnly): ?int
    {
        return $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->dbName('page'), 'pg_pages').' WHERE company_id = ?'.($publishedOnly ? ' AND published_version_id IS NOT NULL' : ''), [$companyId]);
    }

    public function aiTools(int $companyId, bool $publishedOnly): ?int
    {
        return $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->dbName('ai'), 'ai_tools').' WHERE company_id = ?'.($publishedOnly ? " AND status = 'published'" : ''), [$companyId]);
    }

    public function aiGenSystems(int $companyId, ?int $days): ?int
    {
        $sql = 'SELECT COUNT(*) c FROM '.$this->q($this->dbName('ai'), 'ai_gen_sessions').' WHERE company_id = ? AND deleted_at IS NULL AND (published_blueprint_id IS NOT NULL OR target_system_app_id IS NOT NULL)';
        $bind = [$companyId];
        if ($days !== null && $days > 0) {
            $sql .= ' AND updated_at >= ?';
            $bind[] = now()->subDays($days)->toDateTimeString();
        }

        return $this->scalar($sql, $bind);
    }

    public function aiPointsUsed(int $companyId, ?int $days): ?int
    {
        $sql = 'SELECT COALESCE(SUM(points),0) c FROM '.$this->q($this->dbName('ai'), 'ai_usage_ledger').' WHERE company_id = ?';
        $bind = [$companyId];
        if ($days !== null && $days > 0) {
            $sql .= ' AND created_at >= ?';
            $bind[] = now()->subDays($days)->toDateTimeString();
        }

        return $this->scalar($sql, $bind);
    }

    public function surveys(int $companyId, string $kind): ?int
    {
        return $kind === 'responses'
            ? $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->dbName('survey'), 'survey_responses').' WHERE company_id = ?', [$companyId])
            : $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->dbName('survey'), 'surveys').' WHERE company_id = ? AND deleted_at IS NULL', [$companyId]);
    }

    public function docgenTemplates(int $companyId): ?int
    {
        return $this->scalar('SELECT COUNT(*) c FROM '.$this->q($this->dbName('docgen'), 'dg_rules').' WHERE company_id = ? AND deleted_at IS NULL', [$companyId]);
    }
}
