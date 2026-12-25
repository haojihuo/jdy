<?php

namespace App\Jdy2SystemTrash\Purge;

/**
 * 清理范围的唯一清单。只写「归属查得准」的；不在清单里的一律不动。
 *
 * 表分两种：共用表（所有系统一张，按系统号那一列认）和专用表（system_{系统号}_xxx，表名就是归属，里面有系统号列的再核一遍）。
 */
final class Catalog
{
    public const TRASH = 'jdy2_system_trash';

    /** 单据修改历史，按单据编号跟着单据清 */
    public const HISTORY = 'jdy2_instance_history';

    /** 先后顺序就是契约 §6 的顺序 */
    public const STEPS = [
        'files' => '附件',
        'records' => '单据和明细',
        'index' => '单据索引',
        'designs' => '表单设计和规则',
        'approvals' => '审批',
        'prints' => '打印模板',
        'columns' => '栏目遗留',
        'close' => '收尾核对',
    ];

    /** 步骤 => [[共用表, 系统号那一列], …]；同一步里先清挂在别人下面的 */
    private const SHARED = [
        'index' => [['form_instances_index', 'system_id']],
        'designs' => [
            ['form_publish_scope_member', 'system_app_id'], ['form_publish_scope', 'system_app_id'], ['form_publish', 'system_app_id'],
            ['jdy2_form_rules', 'system_id'], ['jdy2_form_io_settings', 'system_id'], ['form_serial_sequences', 'system_id'],
            ['form_designer_definitions', 'system_id'], ['dashboard_definitions', 'system_app_id'], ['aggregate_definitions', 'system_app_id'],
        ],
        'columns' => [['system_columns', 'system_app_id'], ['jdy2_system_closures', 'system_id']],
    ];

    /** 步骤 => [专用表后缀 => 系统号那一列（没有就是 null）] */
    private const OWN = [
        'index' => ['form_instances_index' => 'system_id'],
        'designs' => ['form_serial_sequences' => 'system_id', 'form_definitions' => 'system_id'],
        'approvals' => ['approval_actions' => null, 'approval_node_runs' => null, 'approval_tasks' => null, 'approval_instances' => 'system_id', 'approval_flows' => 'system_id'],
        'prints' => ['print_templates' => 'system_id'],
        'columns' => ['columns' => 'system_app_id'],
    ];

    /** 步骤 => [共用集合 …]，都有 system_id */
    private const MONGO_SHARED = ['designs' => ['form_designer_schemas']];

    private const MONGO_OWN = ['designs' => ['form_schemas'], 'prints' => ['print_templates']];

    /** 看得出是这个系统的，但契约没说要清：只数出来，不动。[表, 列, 说明] */
    private const LEFT = [
        ['jdy2_form_io_jobs', 'system_id', '导入导出记录：只有文件名、行数、筛选了几个条件、谁操作的，没有单据内容，也没有下载文件'],
        ['jdy2_record_events', 'system_id', '自动化提交记录'],
        ['jdy2_counter_rules', 'system_id', '自动加减规则'],
        ['jdy2_counter_fields', 'system_id', '自动加减的数'],
        ['jdy2_counter_docs', 'system_id', '自动加减单据账'],
        ['admin_perm_build_scope', 'system_app_id', '管理员可搭建范围'],
        ['sys_app_access_member', 'system_app_id', '访问成员'],
        ['taskmessage', 'systemid', '表单提醒任务'],
        ['qr_config', 'source_system_id', '二维码'],
    ];

    /** 给不懂技术的人看的叫法，专用表按去掉 system_{系统号}_ 后的名字找 */
    private const NAMES = [
        'form_instances' => '单据', 'form_instance_lines' => '单据里的明细行', self::HISTORY => '单据修改历史', 'form_instances_index' => '查找单据用的目录',
        'form_designer_definitions' => '表单登记', 'form_definitions' => '表单登记', 'form_designer_schemas' => '表单设计', 'form_schemas' => '表单设计',
        'form_publish' => '表单发布设置', 'form_publish_scope' => '表单发布范围', 'form_publish_scope_member' => '表单发布范围里的人',
        'jdy2_form_rules' => '表单校验规则', 'jdy2_form_io_settings' => '导入导出设置', 'form_serial_sequences' => '自动编号',
        'dashboard_definitions' => '仪表盘', 'aggregate_definitions' => '聚合表',
        'approval_flows' => '审批流程', 'approval_instances' => '审批单', 'approval_node_runs' => '审批走过的步骤', 'approval_tasks' => '审批待办', 'approval_actions' => '审批意见和签字',
        'print_templates' => '打印模板', 'system_columns' => '栏目', 'columns' => '栏目', 'jdy2_system_closures' => '关闭和恢复的记录',
    ];

    /** 「单据（form_instances）」 */
    public static function label(string $table, int $systemId): string
    {
        $t = preg_replace('/^mongo\./', '', $table);
        $short = str_starts_with($t, self::prefix($systemId)) ? substr($t, strlen(self::prefix($systemId))) : $t;

        return (self::NAMES[$short] ?? $t).'（'.$table.'）';
    }

    /** @return list<array{step: string, table: string, column: ?string}> */
    public static function tables(int $systemId, ?string $step = null): array
    {
        $out = [];
        foreach (array_keys(self::STEPS) as $s) {
            if ($step !== null && $s !== $step) {
                continue;
            }
            foreach (self::SHARED[$s] ?? [] as [$t, $c]) {
                $out[] = ['step' => $s, 'table' => $t, 'column' => $c];
            }
            foreach (self::OWN[$s] ?? [] as $suffix => $c) {
                $out[] = ['step' => $s, 'table' => self::prefix($systemId).$suffix, 'column' => $c];
            }
        }

        return $out;
    }

    /** @return list<array{step: string, collection: string}> */
    public static function collections(int $systemId, ?string $step = null): array
    {
        $out = [];
        foreach (['designs', 'prints'] as $s) {
            if ($step !== null && $s !== $step) {
                continue;
            }
            foreach (self::MONGO_SHARED[$s] ?? [] as $c) {
                $out[] = ['step' => $s, 'collection' => $c];
            }
            foreach (self::MONGO_OWN[$s] ?? [] as $suffix) {
                $out[] = ['step' => $s, 'collection' => self::prefix($systemId).$suffix];
            }
        }

        return $out;
    }

    /** 单据和它的明细：[[主单集合, 明细集合], …]。明细没有系统号，只能按主单编号认 @return list<array{0: string, 1: string}> */
    public static function records(int $systemId): array
    {
        return [['form_instances', 'form_instance_lines'], [self::prefix($systemId).'form_instances', self::prefix($systemId).'form_instance_lines']];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function left(): array
    {
        return self::LEFT;
    }

    public static function prefix(int $systemId): string
    {
        if ($systemId <= 0) {
            throw new PurgeStop('系统号不对', true);
        }

        return config('tenant.app_table_prefix', 'system_').$systemId.'_';
    }
}
