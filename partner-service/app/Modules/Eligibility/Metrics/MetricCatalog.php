<?php

namespace App\Modules\Eligibility\Metrics;

use Illuminate\Support\Facades\DB;

/**
 * 门槛指标目录（P2 §2.2）。指标只能在代码里注册，平台只能选用、填参数和阈值。
 *
 * 每项：key、name、category（A~I）、type（bool/int/decimal/enum/list）、unit、mode（R 实时 / D 每日预计算）、
 * params（参数定义，给平台端配置面板用）、guide（默认「去完成」文案与企业端 routeKey）、compute。
 *
 * 数据来源：
 *   - 只读库（TenantStats）：认证、成员、搭建计数、记录数、审批、AI、数据工厂、页面、问卷、单据
 *   - pt_activity_days（ActivityStats，A 的活跃打点）
 *   - billing：H10 汇总、权益快照、类型化钱包
 *   - A 的 PartnerDirectory（身份、限制标记）
 *   - E 的 ScoreQuery（可选；不存在时「暂不可用」）
 *   - 本服务自有表：考试、培训、驳回记录
 */
final class MetricCatalog
{
    public const EDITION_RANK = ['FREE' => 0, 'BASIC' => 1, 'PRO' => 2, 'FLAGSHIP' => 3, 'INTERNAL' => 99, 'PLATFORM' => 99];

    public const CATEGORIES = [
        'A' => '账号与认证', 'B' => '活跃度', 'C' => '搭建', 'D' => '业务数据量', 'E' => '消费',
        'F' => '信用', 'G' => '伙伴相关', 'H' => '企业资料', 'I' => '考试与培训',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $defs = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$defs ??= self::build();
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** 给平台端的目录（不含 compute） @return list<array<string, mixed>> */
    public static function describe(): array
    {
        $out = [];
        foreach (self::all() as $d) {
            unset($d['compute']);
            $d['category_name'] = self::CATEGORIES[$d['category']] ?? $d['category'];
            $out[] = $d;
        }

        return $out;
    }

    private static function p(string $name, string $label, string $type = 'int', mixed $default = null, array $extra = []): array
    {
        return ['name' => $name, 'label' => $label, 'type' => $type, 'default' => $default] + $extra;
    }

    private static function days(string $from): ?int
    {
        if ($from === '') {
            return null;
        }
        $t = strtotime($from);

        return $t === false ? null : (int) floor((time() - $t) / 86400);
    }

    /** @return array<string, array<string, mixed>> */
    private static function build(): array
    {
        $m = [];
        $add = static function (string $key, string $name, string $cat, string $type, string $mode, array $params, array $guide, callable $compute, string $unit = '') use (&$m): void {
            $m[$key] = compact('key', 'name', 'type', 'mode', 'params', 'guide', 'unit') + ['category' => $cat, 'compute' => $compute];
        };
        $win = self::p('window_days', '统计窗口（天，空=全部）', 'int', null);
        $roleP = self::p('role_type_code', '角色类型', 'role', null);

        // ---------------- A 账号与认证 ----------------
        $add('cert_passed', '已完成企业认证', 'A', 'bool', 'R', [], ['text' => '去完成企业认证', 'route' => 'user-center_enterprise-cert'],
            static function (MetricEnv $e): MetricValue {
                $c = $e->certProfile();

                return $c === null ? MetricValue::na() : MetricValue::of(! empty($c['certified_at']));
            });
        $add('cert_days', '认证通过满 N 天', 'A', 'int', 'R', [], ['text' => '认证通过后自动累计', 'route' => 'user-center_enterprise-cert'],
            static function (MetricEnv $e): MetricValue {
                $c = $e->certProfile();
                if ($c === null) {
                    return MetricValue::na();
                }

                return MetricValue::of(empty($c['certified_at']) ? 0 : (int) self::days((string) $c['certified_at']));
            }, '天');
        $add('admin_mobile_bound', '超管已绑定手机', 'A', 'bool', 'R', [], ['text' => '超级管理员在个人中心绑定手机', 'route' => 'user-center'],
            static function (MetricEnv $e): MetricValue {
                $u = $e->tenant->staffUsers($e->companyId, ['super_admin']);
                if ($u === null) {
                    return MetricValue::na();
                }
                foreach ($u as $r) {
                    if (trim((string) ($r['mobile'] ?? '')) !== '' && (int) ($r['status'] ?? 0) === 1) {
                        return MetricValue::of(true);
                    }
                }

                return MetricValue::of(false);
            });
        // 一期没有个人实名：以「企业认证里已提交法人信息」近似（P2 §2.2 A）
        $add('admin_realname', '超管已实名（一期按认证法人信息近似）', 'A', 'bool', 'R', [], ['text' => '在企业认证中填写法人信息', 'route' => 'user-center_enterprise-cert'],
            static function (MetricEnv $e): MetricValue {
                $c = $e->certProfile();

                return $c === null ? MetricValue::na() : MetricValue::of(trim((string) ($c['legal_representative'] ?? '')) !== '' && ! empty($c['certified_at']));
            });
        $add('wechat_bound', '超管已绑定微信', 'A', 'bool', 'R', [], ['text' => '超级管理员在个人中心绑定微信', 'route' => 'user-center'],
            static function (MetricEnv $e): MetricValue {
                $u = $e->tenant->staffUsers($e->companyId, ['super_admin']);
                if ($u === null) {
                    return MetricValue::na();
                }
                foreach ($u as $r) {
                    if (trim((string) ($r['wechat_unionid'] ?? '')) !== '' || trim((string) ($r['wechat_openid'] ?? '')) !== '') {
                        return MetricValue::of(true);
                    }
                }

                return MetricValue::of(false);
            });
        $add('company_age_days', '平台注册满 N 天', 'A', 'int', 'R', [], ['text' => '注册后自动累计', 'route' => null],
            static function (MetricEnv $e): MetricValue {
                $c = $e->company();
                if ($c === null || $c === []) {
                    return MetricValue::na();
                }

                return MetricValue::maybe(self::days((string) ($c['registered_at'] ?? $c['created_at'] ?? '')));
            }, '天');
        $add('edition_not_trial', '企业套餐非试用', 'A', 'bool', 'R', [], ['text' => '购买正式套餐', 'route' => 'plan-center'],
            static function (MetricEnv $e): MetricValue {
                $s = $e->entitlements();

                return $s === null ? MetricValue::na() : MetricValue::of(! ($s['is_trial'] ?? false) && strtoupper((string) ($s['status'] ?? '')) !== 'TRIAL');
            });

        // ---------------- B 活跃度（pt_activity_days）----------------
        $add('login_days_total', '累计活跃天数', 'B', 'int', 'D', [$win], ['text' => '每天登录使用即可累积', 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $d = $e->activity->days($e->companyId, isset($p['window_days']) ? (int) $p['window_days'] : null);

                return $d === null ? MetricValue::na('活跃打点尚未就绪') : MetricValue::of(count($d));
            }, '天');
        $add('login_days_streak', '连续活跃天数', 'B', 'int', 'D', [
            self::p('mode', '口径', 'enum', 'current', ['options' => [['value' => 'current', 'label' => '当前连续'], ['value' => 'max', 'label' => '历史最长']]]),
            self::p('allow_gap', '允许断档天数', 'int', 0),
            self::p('skip_weekend', '周末不算断档', 'bool', false),
        ], ['text' => '每天登录使用即可累积', 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $d = $e->activity->days($e->companyId);
                if ($d === null) {
                    return MetricValue::na('活跃打点尚未就绪');
                }

                return MetricValue::of(\App\Modules\Eligibility\Sources\ActivityStats::streak($d, (string) ($p['mode'] ?? 'current'), (int) ($p['allow_gap'] ?? 0), (bool) ($p['skip_weekend'] ?? false)));
            }, '天');
        $add('admin_login_days', '超管/管理员本人活跃天数', 'B', 'int', 'D', [$win], ['text' => '管理员每天登录使用即可累积', 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $u = $e->tenant->staffUsers($e->companyId, ['super_admin', 'admin']);
                if ($u === null) {
                    return MetricValue::na();
                }
                $d = $e->activity->days($e->companyId, isset($p['window_days']) ? (int) $p['window_days'] : null, array_map(static fn ($r) => (int) $r['id'], $u));

                return $d === null ? MetricValue::na('活跃打点尚未就绪') : MetricValue::of(count($d));
            }, '天');
        $nP = self::p('days', '近 N 天', 'enum', 30, ['options' => [['value' => 7, 'label' => '7 天'], ['value' => 30, 'label' => '30 天'], ['value' => 90, 'label' => '90 天']]]);
        $add('active_members_nd', '近 N 天活跃成员数', 'B', 'int', 'D', [$nP], ['text' => '邀请同事一起使用', 'route' => 'org-permission'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->activity->activeMembers($e->companyId, (int) ($p['days'] ?? 30)), '活跃打点尚未就绪'), '人');
        $add('active_members_ratio', '近 N 天活跃成员占比', 'B', 'decimal', 'D', [$nP], ['text' => '邀请同事一起使用', 'route' => 'org-permission'],
            static function (MetricEnv $e, array $p): MetricValue {
                $a = $e->activity->activeMembers($e->companyId, (int) ($p['days'] ?? 30));
                $t = $e->tenant->memberCount($e->companyId);
                if ($a === null || $t === null) {
                    return MetricValue::na();
                }

                return MetricValue::of($t <= 0 ? 0.0 : round($a / $t, 4));
            });
        $add('member_count', '有效成员数', 'B', 'int', 'D', [], ['text' => '在组织架构中添加成员', 'route' => 'org-permission'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->tenant->memberCount($e->companyId)), '人');

        // ---------------- C 搭建 ----------------
        $pub = self::p('published_only', '只算已发布', 'bool', false);
        $add('cube_systems', '系统数', 'C', 'int', 'D', [], ['text' => '去搭建系统', 'route' => 'basic-settings_cube-system'],
            static function (MetricEnv $e): MetricValue {
                $n = $e->tenant->systemCount($e->companyId);

                return MetricValue::maybe($n ?? $e->meterUsed('max_cube_systems'));
            }, '个');
        $add('forms_count', '表单数', 'C', 'int', 'D', [self::p('node_type', '表单类型', 'enum', 'all', ['options' => [['value' => 'all', 'label' => '全部'], ['value' => 'form', 'label' => '普通表单'], ['value' => 'flow_form', 'label' => '流程表单']]])],
            ['text' => '去搭建表单', 'route' => 'basic-settings_cube-system'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->formCount($e->companyId, (string) ($p['node_type'] ?? 'all'))), '个');
        // 字段 schema 在 Mongo（form_designer_schemas），只读 MySQL 账号拿不到 → 需 forms-service 提供统计接口（交接单已写）
        $add('fields_count', '字段总数', 'C', 'int', 'D', [], ['text' => '去搭建表单', 'route' => 'basic-settings_cube-system'],
            static fn (): MetricValue => MetricValue::na('字段定义存在 MongoDB，待 forms-service 提供统计接口'), '个');
        $add('max_fields_in_form', '单表单最大字段数', 'C', 'int', 'D', [], ['text' => '去搭建表单', 'route' => 'basic-settings_cube-system'],
            static fn (): MetricValue => MetricValue::na('字段定义存在 MongoDB，待 forms-service 提供统计接口'), '个');
        $add('approval_flows', '启用的审批流数', 'C', 'int', 'D', [], ['text' => '去配置审批流', 'route' => 'basic-settings_approval-flow'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->tenant->approvalFlowCount($e->companyId)), '个');
        $add('print_templates', '打印模板数', 'C', 'int', 'D', [], ['text' => '去配置打印模板', 'route' => 'basic-settings_cube-system'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->tenant->printTemplateCount($e->companyId)), '个');
        $add('df_flows', '数据工厂已发布流程数', 'C', 'int', 'D', [], ['text' => '去数据工厂', 'route' => 'basic-settings_data-factory'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->tenant->dfFlows($e->companyId)), '个');
        $add('dashboards', '仪表盘 / 聚合页数', 'C', 'int', 'D', [], ['text' => '去搭建仪表盘', 'route' => 'basic-settings_cube-system'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->tenant->dashboardCount($e->companyId)), '个');
        $add('custom_pages', '自定义页面数', 'C', 'int', 'R', [$pub], ['text' => '去搭建自定义页面', 'route' => 'custom-page'],
            static function (MetricEnv $e, array $p): MetricValue {
                $n = $e->tenant->customPages($e->companyId, (bool) ($p['published_only'] ?? false));

                return MetricValue::maybe($n ?? $e->meterUsed('max_custom_pages'));
            }, '个');
        $add('ai_tools', 'AI 小工具数', 'C', 'int', 'D', [$pub], ['text' => '去创建 AI 小工具', 'route' => 'ai-tools'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->aiTools($e->companyId, (bool) ($p['published_only'] ?? false))), '个');
        $add('ai_gen_systems', 'AI 生成系统成功次数', 'C', 'int', 'D', [$win], ['text' => '用 AI 生成一个系统', 'route' => 'ai-system'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->aiGenSystems($e->companyId, isset($p['window_days']) ? (int) $p['window_days'] : null)), '次');
        $add('ai_points_used', 'AI 算力点累计消耗', 'C', 'int', 'D', [$win], ['text' => '使用 AI 功能', 'route' => null],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->aiPointsUsed($e->companyId, isset($p['window_days']) ? (int) $p['window_days'] : null)), '点');
        $add('surveys', '问卷数 / 回收答卷数', 'C', 'int', 'R', [self::p('kind', '口径', 'enum', 'surveys', ['options' => [['value' => 'surveys', 'label' => '问卷数'], ['value' => 'responses', 'label' => '答卷数']]])],
            ['text' => '去创建问卷', 'route' => 'survey'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->surveys($e->companyId, (string) ($p['kind'] ?? 'surveys'))), '个');
        $add('docgen_templates', '单据生成规则数', 'C', 'int', 'D', [], ['text' => '去配置单据生成', 'route' => 'docgen'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->tenant->docgenTemplates($e->companyId)), '个');

        // ---------------- D 业务数据量 ----------------
        $add('records_total', '记录总数', 'D', 'int', 'D', [], ['text' => '在系统中录入业务数据', 'route' => null],
            static function (MetricEnv $e): MetricValue {
                $n = $e->meterUsed('max_records');

                return MetricValue::maybe($n ?? $e->tenant->recordsTotal($e->companyId));
            }, '条');
        $add('records_added_nd', '近 N 天新增记录数', 'D', 'int', 'D', [self::p('days', '近 N 天', 'int', 30)], ['text' => '在系统中录入业务数据', 'route' => null],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->recordsAdded($e->companyId, max(1, (int) ($p['days'] ?? 30)))), '条');
        $add('approvals_done', '审批完成数', 'D', 'int', 'D', [$win, self::p('result', '结果', 'enum', 'any', ['options' => [['value' => 'any', 'label' => '任意结束'], ['value' => 'approved', 'label' => '仅通过']]])],
            ['text' => '在系统中使用审批', 'route' => 'approval-app'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::maybe($e->tenant->approvalsDone($e->companyId, isset($p['window_days']) ? (int) $p['window_days'] : null, (string) ($p['result'] ?? 'any'))), '条');
        $add('storage_used_mb', '已用存储', 'D', 'int', 'R', [], ['text' => null, 'route' => null],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe($e->meterUsed('storage_mb')), 'MB');

        // ---------------- E 消费（billing H10）----------------
        $add('edition_at_least', '当前企业套餐不低于', 'E', 'bool', 'R', [self::p('edition', '版本', 'enum', 'BASIC', ['options' => [['value' => 'BASIC', 'label' => '基础版'], ['value' => 'PRO', 'label' => '专业版'], ['value' => 'FLAGSHIP', 'label' => '旗舰版']]])],
            ['text' => '升级企业套餐', 'route' => 'plan-center'],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->billingSummary();
                if ($s === null) {
                    return MetricValue::na();
                }
                $rank = isset($s['edition_rank']) ? (int) $s['edition_rank'] : (self::EDITION_RANK[strtoupper((string) ($s['edition'] ?? ''))] ?? 0);
                if (in_array(strtoupper((string) ($s['edition'] ?? '')), ['INTERNAL', 'PLATFORM'], true)) {
                    $rank = 99;
                }

                return MetricValue::of($rank >= (self::EDITION_RANK[strtoupper((string) ($p['edition'] ?? 'BASIC'))] ?? 1));
            });
        $add('paid_total_cents', '累计实付金额', 'E', 'int', 'R', [], ['text' => '购买企业套餐或资源包', 'route' => 'plan-center'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe(isset($e->billingSummary()['total_paid_cents']) ? (int) $e->billingSummary()['total_paid_cents'] : null), '分');
        $add('paid_months', '付费客户满 N 个月', 'E', 'int', 'R', [], ['text' => '购买付费版本', 'route' => 'plan-center'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe(isset($e->billingSummary()['paid_months']) ? (int) $e->billingSummary()['paid_months'] : null), '月');
        // H10 没有连续段字段；billing 若后续加 paid_continuous_months 则自动生效
        $add('paid_continuous_months', '连续付费 N 个月', 'E', 'int', 'R', [], ['text' => '保持续费', 'route' => 'plan-center'],
            static fn (MetricEnv $e): MetricValue => MetricValue::maybe(isset($e->billingSummary()['paid_continuous_months']) ? (int) $e->billingSummary()['paid_continuous_months'] : null, 'billing 汇总暂未提供连续付费月数'), '月');
        $add('wallet_balance', '钱包余额', 'E', 'int', 'R', [self::p('wallet', '钱包', 'enum', 'CASH', ['options' => [['value' => 'CASH', 'label' => '企业现金余额'], ['value' => 'PREPAID', 'label' => '预存款'], ['value' => 'DEPOSIT', 'label' => '保证金']]])],
            ['text' => '去充值', 'route' => 'plan-center'],
            static function (MetricEnv $e, array $p): MetricValue {
                $w = strtoupper((string) ($p['wallet'] ?? 'CASH'));
                if ($w === 'CASH') {
                    $s = $e->billingSummary();

                    return MetricValue::maybe(isset($s['cash_cents']) ? (int) $s['cash_cents'] : null);
                }
                $tw = $e->typedWallets();
                if ($tw === null) {
                    return MetricValue::na();
                }
                foreach (($tw['wallets'] ?? $tw) as $row) {
                    if (is_array($row) && strtoupper((string) ($row['wallet_type'] ?? $row['code'] ?? '')) === $w) {
                        return MetricValue::of((int) ($row['balance_cents'] ?? $row['available_cents'] ?? 0));
                    }
                }

                return MetricValue::of(0);
            }, '分');
        $add('no_arrears', '无欠费', 'E', 'bool', 'R', [], ['text' => '结清欠费', 'route' => 'plan-center'],
            static function (MetricEnv $e): MetricValue {
                foreach ($e->memberships() as $ms) {
                    if (in_array('ARREARS', (array) ($ms['flags'] ?? []), true)) {
                        return MetricValue::of(false);
                    }
                }
                $s = $e->billingSummary();

                return $s === null ? MetricValue::na() : MetricValue::of((int) ($s['arrears_cents'] ?? 0) <= 0);
            });

        // ---------------- F 信用 ----------------
        $nDays = self::p('days', '近 N 天', 'int', 180);
        $add('no_violation', '近 N 天无违规处罚', 'F', 'bool', 'R', [$nDays], ['text' => null, 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of(true); // 还不是伙伴：没有处罚记录
                }
                $n = $e->score->violationCount((int) $s['id'], (int) ($p['days'] ?? 180));

                return $n === null ? MetricValue::na('评分模块暂未就绪') : MetricValue::of($n === 0);
            });
        $add('no_complaint', '近 N 天无成立的投诉', 'F', 'bool', 'R', [$nDays], ['text' => null, 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of(true);
                }
                $n = $e->score->upheldComplaintCount((int) $s['id'], (int) ($p['days'] ?? 180));

                return $n === null ? MetricValue::na('评分模块暂未就绪') : MetricValue::of($n === 0);
            });
        $add('company_not_frozen', '企业未被暂停 / 冻结', 'F', 'bool', 'R', [], ['text' => '联系平台客服', 'route' => null],
            static function (MetricEnv $e): MetricValue {
                foreach ($e->memberships() as $ms) {
                    if (array_intersect(['PLATFORM_FROZEN', 'EXPELLED'], (array) ($ms['flags'] ?? [])) !== []) {
                        return MetricValue::of(false);
                    }
                }
                $c = $e->company();
                if ($c === null) {
                    return MetricValue::na();
                }

                return MetricValue::of($c === [] || in_array(strtolower((string) ($c['status'] ?? 'active')), ['active', 'normal', '1'], true));
            });
        $add('no_rejected_recently', '近 N 天无被驳回的同类申请', 'F', 'bool', 'R', [$nDays, $roleP], ['text' => '冷却期结束后再申请', 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $q = DB::table('pf_instances')->where('company_id', $e->companyId)->where('status', 'rejected')
                    ->where('ended_at', '>=', now()->subDays((int) ($p['days'] ?? 180)));
                if (! empty($p['role_type_code'])) {
                    $q->where('role_type_code', $p['role_type_code']);
                }

                return MetricValue::of(! $q->exists());
            });

        // ---------------- G 伙伴相关（A 的身份 / E 的评分）----------------
        $add('has_role', '已持有某角色（状态正常）', 'G', 'bool', 'R', [$roleP, self::p('plan_codes', '套餐（可多选，空=任意）', 'list', []), self::p('statuses', '状态', 'list', ['ACTIVE', 'GRACE'])],
            ['text' => '先成为对应角色的伙伴', 'route' => 'partner-join'],
            static function (MetricEnv $e, array $p): MetricValue {
                $st = (array) ($p['statuses'] ?? ['ACTIVE', 'GRACE']);
                $plans = (array) ($p['plan_codes'] ?? []);
                foreach ($e->memberships() as $ms) {
                    if ((empty($p['role_type_code']) || $ms['role_type_code'] === $p['role_type_code'])
                        && in_array($ms['status'], $st, true)
                        && ($plans === [] || in_array($ms['plan_code'] ?? '', $plans, true))) {
                        return MetricValue::of(true);
                    }
                }

                return MetricValue::of(false);
            });
        $add('role_days', '持有某角色满 N 天', 'G', 'int', 'R', [$roleP, self::p('plan_codes', '套餐（可多选，空=任意）', 'list', [])],
            ['text' => '持有角色后自动累计', 'route' => null],
            static function (MetricEnv $e, array $p): MetricValue {
                $best = 0;
                $plans = (array) ($p['plan_codes'] ?? []);
                foreach ($e->memberships() as $ms) {
                    if ((! empty($p['role_type_code']) && $ms['role_type_code'] !== $p['role_type_code'])
                        || ! in_array($ms['status'], ['ACTIVE', 'GRACE'], true)
                        || ($plans !== [] && ! in_array($ms['plan_code'] ?? '', $plans, true))) {
                        continue;
                    }
                    $from = (string) ($ms['activated_at'] ?? $ms['period_start'] ?? '');
                    if ($from === '') {
                        return MetricValue::na('身份接口未提供生效时间');
                    }
                    $best = max($best, (int) self::days($from));
                }

                return MetricValue::of($best);
            }, '天');
        $add('role_score', '伙伴评分', 'G', 'decimal', 'R', [$roleP], ['text' => '提升服务质量', 'route' => 'partner-center_score'],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of(0);
                }

                return MetricValue::maybe($e->score->score((int) $s['id'], $p['role_type_code'] ?? null), '评分模块暂未就绪');
            }, '分');
        $add('role_tag', '拥有某标签', 'G', 'list', 'R', [], ['text' => null, 'route' => 'partner-center_score'],
            static function (MetricEnv $e): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of([]);
                }

                return MetricValue::maybe($e->score->tags((int) $s['id']), '评分模块暂未就绪');
            });
        $add('served_companies', '服务企业数', 'G', 'int', 'D', [$win], ['text' => '与企业建立合作', 'route' => 'partner-center_customers'],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of(0);
                }

                return MetricValue::maybe($e->score->servedCompanies((int) $s['id'], isset($p['window_days']) ? (int) $p['window_days'] : null), '评分模块暂未就绪');
            }, '家');
        $add('delivered_projects', '委托交付完成数', 'G', 'int', 'D', [$win], ['text' => '完成委托交付', 'route' => 'partner-center_delegations'],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of(0);
                }

                return MetricValue::maybe($e->score->deliveredProjects((int) $s['id'], isset($p['window_days']) ? (int) $p['window_days'] : null), '评分模块暂未就绪');
            }, '个');
        $add('market_sales', '应用市场销量', 'G', 'int', 'D', [$win], ['text' => null, 'route' => null],
            static fn (): MetricValue => MetricValue::na('应用市场二期开放'));
        // PR（服务商推广）：扫码注册并绑定、且绑定后 30 天内活跃 ≥ N 天或付过费的企业数（推广模块每天判定一次；付费拿不到时只按活跃算）
        $add('referral_effective_clients', '推广有效客户数', 'G', 'int', 'D', [$win], ['text' => '用邀请码 / 推广视频邀请企业注册', 'route' => 'partner-center_promo'],
            static function (MetricEnv $e, array $p): MetricValue {
                $s = $e->subject();
                if ($s === null) {
                    return MetricValue::of(0);
                }
                if (! class_exists(\App\Modules\Referral\Stats\EffectiveClients::class)) {
                    return MetricValue::na('推广模块暂未就绪');
                }

                return MetricValue::of(\App\Modules\Referral\Stats\EffectiveClients::count((int) $s['id'], isset($p['window_days']) ? (int) $p['window_days'] : null));
            }, '家');

        // ---------------- H 企业资料（认证资料）----------------
        $add('biz_scope_keywords', '经营范围包含关键词', 'H', 'string', 'R', [], ['text' => '在企业认证中填写经营范围', 'route' => 'user-center_enterprise-cert'],
            static function (MetricEnv $e): MetricValue {
                $c = $e->certProfile();
                if ($c === null) {
                    return MetricValue::na();
                }

                return MetricValue::of((string) ($c['business_scope'] ?? ''));
            });
        $add('registered_capital', '注册资本（万元）', 'H', 'decimal', 'R', [], ['text' => '在申请表单中填写，平台审核核对', 'route' => null],
            static fn (): MetricValue => MetricValue::na('一期由申请表单收集、平台审核时核对'), '万元');
        $add('established_years', '成立满 N 年', 'H', 'int', 'R', [], ['text' => '在企业认证中填写成立日期', 'route' => 'user-center_enterprise-cert'],
            static function (MetricEnv $e): MetricValue {
                $c = $e->certProfile();
                if ($c === null) {
                    return MetricValue::na();
                }
                $d = self::days((string) ($c['register_date'] ?? ''));

                return MetricValue::of($d === null ? 0 : intdiv($d, 365));
            }, '年');
        $add('taxpayer_type', '纳税人类型', 'H', 'enum', 'R', [], ['text' => '在申请表单中填写', 'route' => null],
            static fn (): MetricValue => MetricValue::na('一期由申请表单收集、平台审核时核对'));
        $add('cert_types', '持有资质证书类型', 'H', 'list', 'R', [], ['text' => '在伙伴资料中上传资质证书', 'route' => 'partner-center_profile'],
            static fn (): MetricValue => MetricValue::na('一期由上传节点收集、平台审核时核对'));
        $add('region_in', '注册地', 'H', 'string', 'R', [], ['text' => null, 'route' => 'user-center_enterprise-cert'],
            static function (MetricEnv $e): MetricValue {
                $c = $e->certProfile();
                if ($c === null) {
                    return MetricValue::na();
                }

                return MetricValue::of(trim((string) ($c['register_address'] ?? '').' '.(string) ($c['business_address'] ?? '')));
            });

        // ---------------- I 考试 / 培训（本服务）----------------
        $paperP = self::p('paper_code', '试卷', 'paper', null);
        $add('exam_passed', '通过某考试', 'I', 'bool', 'R', [$paperP, self::p('min_score', '最低分（空=及格线）', 'int', null), self::p('valid_days', '有效期（天，空=长期）', 'int', null)],
            ['text' => '去参加考试', 'route' => 'partner-join'],
            static function (MetricEnv $e, array $p): MetricValue {
                return MetricValue::of(self::examPassedUsers($e->companyId, $p) > 0);
            });
        $add('exam_passed_people', '通过某考试的人数', 'I', 'int', 'R', [$paperP, self::p('valid_days', '有效期（天，空=长期）', 'int', null)],
            ['text' => '组织成员参加考试', 'route' => 'partner-join'],
            static fn (MetricEnv $e, array $p): MetricValue => MetricValue::of(self::examPassedUsers($e->companyId, $p)), '人');
        $add('training_done', '完成某培训', 'I', 'bool', 'R', [self::p('training_code', '培训', 'training', null)], ['text' => '去学习培训资料', 'route' => 'partner-join'],
            static function (MetricEnv $e, array $p): MetricValue {
                $t = DB::table('pf_trainings')->where('code', (string) ($p['training_code'] ?? ''))->first();
                if ($t === null) {
                    return MetricValue::of(false);
                }
                $need = count(json_decode((string) $t->items, true) ?: []);
                $byUser = DB::table('pf_training_progress')->where('training_id', $t->id)->where('company_id', $e->companyId)
                    ->whereNotNull('confirmed_at')->selectRaw('user_id, COUNT(*) n')->groupBy('user_id')->get();
                foreach ($byUser as $r) {
                    if ((int) $r->n >= $need && $need > 0) {
                        return MetricValue::of(true);
                    }
                }

                return MetricValue::of(false);
            });

        return $m;
    }

    private static function examPassedUsers(int $companyId, array $p): int
    {
        $paper = DB::table('pf_exam_papers')->where('code', (string) ($p['paper_code'] ?? ''))->first();
        if ($paper === null) {
            return 0;
        }
        $q = DB::table('pf_exam_attempts')->where('paper_id', $paper->id)->where('company_id', $companyId)->whereNotNull('submitted_at');
        if (isset($p['min_score']) && $p['min_score'] !== null && $p['min_score'] !== '') {
            $q->where('score', '>=', (int) $p['min_score']);
        } else {
            $q->where('passed', true);
        }
        if (! empty($p['valid_days'])) {
            $q->where('submitted_at', '>=', now()->subDays((int) $p['valid_days']));
        }

        return (int) $q->distinct()->count('user_id');
    }
}
