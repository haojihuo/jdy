<?php

namespace Jdy2\TenantKit\Lint;

use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Refs\RefRegistry;
use Jdy2\TenantKit\Support\Ids;

/**
 * 发布前 lint（P5 §3.5、R3）。level=error 的项会挡住发布（预检 blocking_lint）。
 *
 * 规则：
 *  PARTNER_MEMBER_REF        配置里引用了伙伴号段（≥90 亿）的成员 —— 那是伙伴员工的影子账号，生产里不存在
 *  INCOMPATIBLE_TYPE_CHANGE  字段类型变更不在兼容矩阵内 —— 要求「新增字段 + 隐藏旧字段」
 *  FIELD_STILL_REFERENCED    被删字段仍被公式 / 审批条件 / 打印绑定 / 看板 / 其他表单的数据联动引用
 *  REFERENCE_ONLY_MODIFIED   只读克隆的外部系统被改了
 *  SYSTEM_REMOVED            删除已有系统（不可委托）
 *  EXTERNAL_SYSTEM_REF       新引用了包外系统（生产里该系统存在则可用，提示审核人确认）
 *  FLOW_FORM_WITHOUT_FLOW    流程表单没有启用的审批流
 *  DATAFACTORY_REF           看板引用了数据工厂数据流（数据流一期不随委托迁移）
 *  PUBLISH_SCOPE_CHANGED     发布配置改动默认不合并（企业自己的权限配置）
 *  UNRESOLVED_DEF_REF        引用了查不到栏目的表单定义 id
 */
final class Linter
{
    private RefRegistry $refs;

    private DiffBuilder $differ;

    public function __construct()
    {
        $this->refs = new RefRegistry();
        $this->differ = new DiffBuilder();
    }

    /**
     * @param  array{items: list<array<string, mixed>>}  $diff
     * @param  list<int>  $referenceOnlySystems
     * @return list<array{level: string, code: string, msg: string, ref: ?string}>
     */
    public function lint(LogicalPackage $base, LogicalPackage $target, array $diff, array $referenceOnlySystems = []): array
    {
        $out = [];
        $add = static function (string $level, string $code, string $msg, ?string $ref) use (&$out): void {
            $out[] = ['level' => $level, 'code' => $code, 'msg' => $msg, 'ref' => $ref];
        };
        $roKeys = array_map(static fn (int $id): string => 'sys:'.$id, $referenceOnlySystems);
        $pkgSystems = array_map(static fn (string $k): string => $k, array_keys($target->ofType('system')));

        foreach ($diff['items'] as $item) {
            $key = (string) $item['key'];
            $obj = $target->get($key);
            if (in_array((string) $item['system'], $roKeys, true)) {
                $add('error', 'REFERENCE_ONLY_MODIFIED', '「'.$item['name'].'」属于只读引用的系统，沙箱里不允许修改', $key);
            }
            if ($item['type'] === 'system' && $item['op'] === 'removed') {
                $add('error', 'SYSTEM_REMOVED', '不允许通过委托删除已有系统「'.$item['name'].'」', $key);
            }
            if ($obj !== null && $item['op'] !== 'removed') {
                foreach (array_slice($this->refs->partnerMembers($obj['data']), 0, 3) as $path) {
                    $add('error', 'PARTNER_MEMBER_REF', '「'.$obj['name'].'」引用了伙伴员工的影子成员（'.$path.'），生产里不存在这个人，请改为客户企业的成员', $key);
                }
                foreach ($this->refs->refsIn($obj['data']) as $ref) {
                    if (str_starts_with($ref, 'sys:') && ! in_array($ref, $pkgSystems, true) && ! in_array($ref, $roKeys, true)) {
                        $add('warning', 'EXTERNAL_SYSTEM_REF', '「'.$obj['name'].'」引用了委托范围外的系统 '.$ref.'，发布后按生产里同一系统解析，请确认', $key);
                    }
                }
                $json = json_encode($obj['data'], JSON_UNESCAPED_UNICODE) ?: '';
                if (str_contains($json, '"def#')) {
                    $add('warning', 'UNRESOLVED_DEF_REF', '「'.$obj['name'].'」引用了查不到所属栏目的表单定义，发布后可能失效', $key);
                }
                if ($obj['type'] === 'page' && str_contains($json, 'data_factory:')) {
                    $add('warning', 'DATAFACTORY_REF', '看板「'.$obj['name'].'」使用了数据工厂数据流；数据流一期不随委托迁移，发布后仍指向生产里原有的数据流', $key);
                }
            }
            if ($item['type'] === 'publish_scope' && $item['op'] !== 'added') {
                $add('warning', 'PUBLISH_SCOPE_CHANGED', '栏目发布配置有改动；发布配置属于企业自己的权限设置，默认不随本次发布合并', $key);
            }
            foreach ($item['fields'] ?? [] as $f) {
                if (($f['type_change']['compatible'] ?? true) === false) {
                    $add('error', 'INCOMPATIBLE_TYPE_CHANGE', '字段「'.$f['name'].'」类型从 '.$f['type_change']['from'].' 改成 '.$f['type_change']['to'].'，旧数据读不懂；请新增字段并隐藏旧字段', $f['key']);
                }
                if ($f['op'] === 'removed') {
                    foreach ($this->fieldUsers($target, $key, $f) as $where) {
                        $add('error', 'FIELD_STILL_REFERENCED', '删除的字段「'.$f['name'].'」仍被'.$where.'引用，请先改掉引用', $f['key']);
                    }
                }
            }
        }

        foreach ($target->ofType('column') as $key => $col) {
            if (($col['data']['node_type'] ?? '') === 'flow_form' && ! $target->has('flow:'.Ids::of($key)) && ! in_array((string) $col['system'], $roKeys, true)) {
                $add('warning', 'FLOW_FORM_WITHOUT_FLOW', '流程表单「'.$col['name'].'」没有启用的审批流，提交后不会启流', $key);
            }
        }

        // 同一条只报一次
        $seen = [];

        return array_values(array_filter($out, static function (array $i) use (&$seen): bool {
            $k = $i['code'].'|'.$i['ref'].'|'.$i['msg'];
            if (isset($seen[$k])) {
                return false;
            }
            $seen[$k] = 1;

            return true;
        }));
    }

    /**
     * 被删字段在哪些地方仍有引用。
     *
     * @param  array<string, mixed>  $field  fieldDiff 的一项（含 code、field_id、name）
     * @return list<string>
     */
    private function fieldUsers(LogicalPackage $target, string $formKey, array $field): array
    {
        $col = Ids::of($formKey);
        $id = (string) ($field['field_id'] ?? '');
        $code = (string) ($field['code'] ?? '');
        $label = (string) ($field['name'] ?? '');
        $where = [];

        // 1. 同表单其他字段的公式（{字段名}）与字段 id 引用（关联容器、联动映射）
        $form = $target->get($formKey);
        foreach ((array) ($form['data']['fieldSchema'] ?? []) as $f) {
            $s = (array) ($f['specialSettings'] ?? []);
            foreach (['formulaText', 'defaultFormulaText'] as $fk) {
                if ($label !== '' && is_string($s[$fk] ?? null) && str_contains((string) $s[$fk], '{'.$label.'}')) {
                    $where[] = '字段「'.($f['label'] ?? '').'」的公式';
                }
            }
            if ($id !== '' && $this->mentionsId($s, $id, ['targetFieldId', 'relatedDepartmentFieldId', 'fieldId'])) {
                $where[] = '字段「'.($f['label'] ?? '').'」的设置';
            }
        }
        // 2. 同栏目审批流：条件、字段权限、成员字段审批人都按字段 id
        $flow = $target->get('flow:'.$col);
        if ($flow !== null && $id !== '' && $this->mentionsId($flow['data'], $id, ['fieldId', 'memberFieldId', 'deptFieldId'])) {
            $where[] = '审批流';
        }
        // 3. 同栏目打印模板：binding.fieldCode
        foreach ($target->ofType('print') as $p) {
            if ($p['parent'] === 'col:'.$col && $code !== '' && $this->mentionsId($p['data'], $code, ['fieldCode'])) {
                $where[] = '打印模板「'.$p['name'].'」';
            }
        }
        // 4. 其他表单的数据联动 / 关联数据（sourceColumnId 指向本栏目，按 sourceFieldId 取值）
        foreach ($target->ofType('form') as $k => $other) {
            if ($k === $formKey || $id === '') {
                continue;
            }
            $json = json_encode($other['data'], JSON_UNESCAPED_UNICODE) ?: '';
            if (str_contains($json, '"col:'.$col.'"') && $this->mentionsId($other['data'], $id, ['sourceFieldId'])) {
                $where[] = '表单「'.$other['name'].'」的数据联动';
            }
        }
        // 5. 看板 / 聚合页：直接按 code 或 id 出现
        foreach ($target->ofType('page') as $p) {
            if (($code !== '' && $this->mentionsId($p['data'], $code, ['fieldCode', 'field_code', 'fieldId'])) || ($id !== '' && $this->mentionsId($p['data'], $id, ['fieldId']))) {
                $where[] = '页面「'.$p['name'].'」';
            }
        }

        return array_values(array_unique($where));
    }

    /** 递归找「键名在 $keys 里且值等于 $needle」的位置 */
    private function mentionsId(mixed $data, string $needle, array $keys): bool
    {
        if (! is_array($data)) {
            return false;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array($k, $keys, true) && (is_string($v) || is_int($v)) && (string) $v === $needle) {
                return true;
            }
            if (is_array($v) && $this->mentionsId($v, $needle, $keys)) {
                return true;
            }
        }

        return false;
    }
}
