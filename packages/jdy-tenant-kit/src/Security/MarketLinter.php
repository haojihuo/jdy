<?php

namespace Jdy2\TenantKit\Security;

use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Diff\FieldTypes;
use Jdy2\TenantKit\Lint\Linter;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Report;

/**
 * G1 市场 lint（M3 §3.4、04 §2.4）：组合调用 kit 的 Linter（不改 G 的类），再加市场增项。
 *
 * kit Linter 用法：把导出用的逻辑包当「从空到有」的 target 跑一遍（base 为空，diff 全是新增）；
 *   EXTERNAL_SYSTEM_REF 在市场里升为 error；PUBLISH_SCOPE_CHANGED / DATAFACTORY_REF 在市场里不适用（发布范围随包、数据流随包），去掉；
 *   FLOW_FORM_WITHOUT_FLOW 升为 error。
 * 市场增项（作用于可移植包）：
 *   EXTERNAL_REF / UNRESOLVED_DEF_REF  包里残留 ext: 引用（跨包引用一期不支持）
 *   ROLE_UNDECLARED                     用到了 manifest.roles 里没有的角色
 *   REQUIRES_FIELDS_UNCOVERED           模板的 {"$field"} 不在 requires.fields 里
 *   FIELD_CODE_INVALID / FIELD_CODE_DUPLICATE / MULTI_SERIAL   字段 code 以 _ 开头或重复、一张表单多于一个流水号
 *   APPROVER_ROLE_MODE                  审批人 mode=role（上游拒绝）
 *   CONDITION_FIELD_MISSING             审批条件引用了表单里没有的字段
 *   DEPT_CONDITION                      按部门写的审批条件（部门跨企业没法映射，直接拦截）
 *   PRINT_OUT_OF_BOUNDS                 打印模板行 > 50 / 列 > 20 / 合并越界（照 template-data-validate.ts）
 *   DF_FORMULA_FIELD_NOT_SELECTED       数据流公式引用了 input 没选的字段
 *   WIDGET_MISSING_STYLE                看板组件缺 style（缺了不取数）
 *   DOCGEN_CYCLE                        单据转换无条件成环
 * 版本 lint versionLint()：相对上一版删字段 / 改类型必须 major 且带 migration；minor 只增不删。
 */
final class MarketLinter
{
    public const PRINT_MAX_ROWS = 50;

    public const PRINT_MAX_COLS = 20;

    /**
     * @param  LogicalPackage|null  $logical  导出用的逻辑包（package_export 时有；package_verify 只有包时传 null）
     * @param  Report|null  $export  Portabilizer 的报告（成员未归角色、部门、包外引用等），并进来
     * @return list<array{level: string, code: string, msg: string, ref: ?string}>
     */
    public function lint(PortablePackage $pkg, ?LogicalPackage $logical = null, ?Report $export = null): array
    {
        $out = [];
        $add = static function (string $level, string $code, string $msg, ?string $ref) use (&$out): void {
            $out[] = ['level' => $level, 'code' => $code, 'msg' => $msg, 'ref' => $ref];
        };
        if ($logical !== null) {
            $empty = new LogicalPackage();
            foreach ((new Linter())->lint($empty, $logical, (new DiffBuilder())->build($empty, $logical)) as $i) {
                if (in_array($i['code'], ['PUBLISH_SCOPE_CHANGED', 'DATAFACTORY_REF'], true)) {
                    continue;
                }
                if (in_array($i['code'], ['EXTERNAL_SYSTEM_REF', 'FLOW_FORM_WITHOUT_FLOW'], true)) {
                    $i['level'] = 'error';
                }
                $out[] = $i;
            }
        }
        foreach ($export?->toArray() ?? [] as $i) {
            $add($i['level'], $i['code'], $i['msg'].($i['path'] ? '（'.$i['path'].'）' : ''), $i['ref']);
        }

        $roles = array_map(static fn ($r) => (string) $r['key'], (array) ($pkg->manifest['roles'] ?? []));
        $requires = array_map(static fn ($r) => (string) $r['key'], (array) ($pkg->manifest['requires']['fields'] ?? []));
        $usedFields = [];
        foreach ($pkg->objects as $key => $o) {
            $this->refs($o['data'], $key, $roles, $requires, $usedFields, $add);
        }
        foreach ($requires as $r) {
            if (! isset($usedFields[$r])) {
                $add('warning', 'REQUIRES_FIELD_UNUSED', '字段需求 '.$r.' 没有被任何对象用到', $r);
            }
        }
        if ($pkg->kind() === 'system' || $pkg->kind() === 'template.form') {
            foreach ($pkg->ofType('column') as $ck => $c) {
                if (($c['data']['node_type'] ?? '') === 'flow_form' && ! $pkg->has('flow:'.substr($ck, 4)) && $logical === null) {
                    $add('error', 'FLOW_FORM_WITHOUT_FLOW', '流程表单「'.$c['name'].'」没有启用的审批流', $ck);
                }
            }
        }
        foreach ($pkg->ofType('form') as $k => $f) {
            $this->form($f, $k, $add);
        }
        foreach ($pkg->ofType('approval') as $k => $fl) {
            $form = $pkg->get('form:'.substr($k, 5));
            $this->flow($fl, $k, $form, $add);
        }
        foreach ($pkg->ofType('print') as $k => $p) {
            $this->print($p, $k, $add);
        }
        foreach ($pkg->ofType('dataflow') as $k => $d) {
            $this->dataflow($d, $k, $add);
        }
        foreach ($pkg->ofType('page') as $k => $p) {
            foreach ((array) ($p['data']['schema']['widgets'] ?? []) as $i => $w) {
                if (is_array($w) && ! isset($w['style'])) {
                    $add('error', 'WIDGET_MISSING_STYLE', '页面「'.$p['name'].'」第 '.($i + 1).' 个组件缺 style（缺了不取数）', $k);
                }
            }
        }
        $this->docgenCycles($pkg, $add);

        $seen = [];

        return array_values(array_filter($out, static function (array $i) use (&$seen): bool {
            $k = $i['code'].'|'.$i['ref'].'|'.$i['msg'];
            if (isset($seen[$k])) {
                return false;
            }
            $seen[$k] = true;

            return true;
        }));
    }

    public static function hasErrors(array $items): bool
    {
        foreach ($items as $i) {
            if (($i['level'] ?? '') === 'error') {
                return true;
            }
        }

        return false;
    }

    private function refs(mixed $v, string $key, array $roles, array $requires, array &$used, callable $add): void
    {
        if (! is_array($v)) {
            return;
        }
        if (isset($v['$ref']) && is_string($v['$ref']) && str_starts_with($v['$ref'], 'ext:')) {
            $add('error', 'EXTERNAL_REF', '引用了包外对象 '.substr($v['$ref'], 4), $key);
        }
        if (isset($v['$role']) && is_string($v['$role']) && ! in_array($v['$role'], $roles, true)) {
            $add('error', 'ROLE_UNDECLARED', '用到了没声明的角色 '.$v['$role'], $key);
        }
        if (isset($v['$member'])) {
            $add('error', 'UNMAPPED_MEMBER', '包里还有没归入角色的成员', $key);
        }
        if (isset($v['$field']) && is_string($v['$field'])) {
            $used[$v['$field']] = true;
            if (! in_array($v['$field'], $requires, true)) {
                $add('error', 'REQUIRES_FIELDS_UNCOVERED', '字段引用 '.$v['$field'].' 不在 requires.fields 里', $key);
            }
        }
        if (isset($v['$asset']) && str_starts_with((string) $v['$asset'], 'missing:')) {
            $add('error', 'ASSET_NOT_FETCHED', '文件没有收进包里', $key);
        }
        foreach ($v as $x) {
            $this->refs($x, $key, $roles, $requires, $used, $add);
        }
    }

    private function form(array $f, string $key, callable $add): void
    {
        $codes = [];
        $serial = 0;
        foreach ((array) ($f['data']['fieldSchema'] ?? []) as $x) {
            if (! is_array($x)) {
                continue;
            }
            $code = (string) ($x['code'] ?? '');
            if ($code !== '' && str_starts_with($code, '_')) {
                $add('error', 'FIELD_CODE_INVALID', '字段「'.($x['label'] ?? '').'」的 code 以 _ 开头', $key);
            }
            if ($code !== '' && isset($codes[$code])) {
                $add('error', 'FIELD_CODE_DUPLICATE', '字段 code '.$code.' 重复', $key);
            }
            $codes[$code] = true;
            if (($x['type'] ?? '') === 'serial_number' && ($x['parentId'] ?? null) === null) {
                $serial++;
            }
        }
        if ($serial > 1) {
            $add('error', 'MULTI_SERIAL', '一张表单只能有一个流水号字段', $key);
        }
    }

    private function flow(array $fl, string $key, ?array $form, callable $add): void
    {
        $fields = [];
        foreach ((array) ($form['data']['fieldSchema'] ?? []) as $x) {
            if (is_array($x) && isset($x['id'])) {
                $fields[(string) $x['id']] = (string) ($x['type'] ?? '');
            }
        }
        $walk = function (mixed $v, bool $inRules) use (&$walk, $fields, $form, $key, $add): void {
            if (! is_array($v)) {
                return;
            }
            if (($v['approver']['mode'] ?? null) === 'role' || (($v['mode'] ?? null) === 'role' && isset($v['roles']))) {
                $add('error', 'APPROVER_ROLE_MODE', '审批人不能按「角色」配置（上游不支持），请改成角色占位的成员', $key);
            }
            foreach (['rules', 'conditions'] as $rk) {
                foreach ((array) ($v[$rk] ?? []) as $r) {
                    if (! is_array($r)) {
                        continue;
                    }
                    $fid = $r['fieldId'] ?? null;
                    if (is_string($fid) && $form !== null && ! isset($fields[$fid])) {
                        $add('error', 'CONDITION_FIELD_MISSING', '审批条件引用了表单里没有的字段 '.$fid, $key);
                    }
                    if (is_string($fid) && in_array($fields[$fid] ?? '', ['department', 'department_picker'], true)) {
                        $add('error', 'DEPT_CONDITION', '审批条件按部门判断，部门跨企业没法映射', $key);
                    }
                    foreach (['deptIds', 'dept_ids', 'departments', 'departmentIds'] as $dk) {
                        if (! empty($r[$dk])) {
                            $add('error', 'DEPT_CONDITION', '审批条件按部门判断，部门跨企业没法映射', $key);
                        }
                    }
                }
            }
            foreach ($v as $x) {
                $walk($x, $inRules);
            }
        };
        $walk($fl['data']['flow'] ?? [], false);
    }

    private function print(array $p, string $key, callable $add): void
    {
        $body = (array) ($p['data']['body'] ?? []);
        $cells = (array) ($body['cells'] ?? []);
        $rows = count($cells);
        $cols = 0;
        foreach ($cells as $r) {
            $cols = max($cols, is_array($r) ? count($r) : 0);
        }
        if ($rows > self::PRINT_MAX_ROWS || $cols > self::PRINT_MAX_COLS) {
            $add('error', 'PRINT_OUT_OF_BOUNDS', '打印模板「'.$p['name'].'」'.$rows.' 行 × '.$cols.' 列，超过 50 × 20', $key);
        }
        foreach ((array) ($body['merges'] ?? []) as $m) {
            if (! is_array($m)) {
                continue;
            }
            $r2 = (int) ($m['r2'] ?? $m['endRow'] ?? (($m['row'] ?? $m['r'] ?? 0) + ($m['rowspan'] ?? $m['rs'] ?? 1) - 1));
            $c2 = (int) ($m['c2'] ?? $m['endCol'] ?? (($m['col'] ?? $m['c'] ?? 0) + ($m['colspan'] ?? $m['cs'] ?? 1) - 1));
            if ($r2 >= max($rows, 1) || $c2 >= max($cols, 1)) {
                $add('error', 'PRINT_OUT_OF_BOUNDS', '打印模板「'.$p['name'].'」合并单元格越界', $key);
            }
        }
    }

    private function dataflow(array $d, string $key, callable $add): void
    {
        $selected = [];
        foreach ((array) ($d['data']['nodes'] ?? []) as $n) {
            if (($n['type'] ?? '') === 'input') {
                foreach ((array) ($n['config']['select_field_codes'] ?? []) as $c) {
                    $selected[is_array($c) ? (string) ($c['$field'] ?? '') : (string) $c] = true;
                }
            }
        }
        foreach ((array) ($d['data']['nodes'] ?? []) as $n) {
            if (($n['type'] ?? '') !== 'field') {
                continue;
            }
            foreach ((array) ($n['config']['formula_fields'] ?? []) as $f) {
                if (preg_match_all('/\[([^\]]+)\]/', (string) ($f['expression'] ?? ''), $m)) {
                    foreach ($m[1] as $code) {
                        if (! isset($selected[$code]) && $selected !== []) {
                            $add('error', 'DF_FORMULA_FIELD_NOT_SELECTED', '数据流「'.$d['name'].'」的公式引用了 input 没选的字段 '.$code, $key);
                        }
                    }
                }
            }
        }
    }

    private function docgenCycles(PortablePackage $pkg, callable $add): void
    {
        $edges = [];
        foreach ($pkg->ofType('docgen') as $k => $r) {
            if (! empty($r['data']['config']['conditions'])) {
                continue;
            }
            // K1：只在来源单据被「驳回」时生成（auto.on=rejected）或只能手工生成（auto.enabled=false）的规则要有人操作才走这条边，
            // 「检查不通过 → 重新整改」这类退回环不算无条件成环
            $auto = (array) ($r['data']['config']['auto'] ?? []);
            if (($auto['on'] ?? 'approved') === 'rejected' || (array_key_exists('enabled', $auto) && $auto['enabled'] === false)) {
                continue;
            }
            $s = (string) ($r['data']['source_column_id']['$ref'] ?? '');
            $t = (string) ($r['data']['target_column_id']['$ref'] ?? '');
            if ($s !== '' && $t !== '') {
                $edges[$s][] = [$t, $k];
            }
        }
        $visit = function (string $n, array $stack) use (&$visit, $edges, $add): void {
            foreach ($edges[$n] ?? [] as [$t, $rule]) {
                if (in_array($t, $stack, true)) {
                    $add('error', 'DOCGEN_CYCLE', '单据转换规则无条件成环（'.implode(' → ', array_merge($stack, [$t])).'）', $rule);

                    continue;
                }
                if (count($stack) < 20) {
                    $visit($t, array_merge($stack, [$t]));
                }
            }
        };
        foreach (array_keys($edges) as $n) {
            $visit($n, [$n]);
        }
    }

    /**
     * 版本 lint（04 §1.5、M3 §6.1）：patch 只改文案样式；minor 只增不删；major 有删除或类型变更，必须带 migration 且 compat.breaking=true。
     *
     * @return list<array{level: string, code: string, msg: string, ref: ?string}>
     */
    public function versionLint(PortablePackage $prev, PortablePackage $next): array
    {
        $out = [];
        $pv = self::semver((string) ($prev->manifest['package']['version'] ?? '0.0.0'));
        $nv = self::semver((string) ($next->manifest['package']['version'] ?? '0.0.0'));
        if ($nv <= $pv) {
            $out[] = ['level' => 'error', 'code' => 'VERSION_NOT_INCREASED', 'msg' => '新版本号必须大于上一版', 'ref' => null];
        }
        $breaking = [];
        $added = false;
        foreach ($prev->objects as $k => $o) {
            if (! $next->has($k)) {
                $breaking[] = '删除了「'.$o['name'].'」（'.$k.'）';
            }
        }
        foreach ($next->objects as $k => $o) {
            if (! $prev->has($k)) {
                $added = true;
            }
        }
        foreach ($prev->ofType('form') as $k => $f) {
            $n = $next->get($k);
            if ($n === null) {
                continue;
            }
            $old = (new DiffBuilder())->fieldsByCode($f['data']['fieldSchema'] ?? []);
            $new = (new DiffBuilder())->fieldsByCode($n['data']['fieldSchema'] ?? []);
            foreach ($old as $code => $x) {
                if (! isset($new[$code])) {
                    $breaking[] = '表单「'.$f['name'].'」删除了字段「'.($x['label'] ?? $code).'」';
                } elseif (($x['type'] ?? '') !== ($new[$code]['type'] ?? '')) {
                    $compatible = FieldTypes::compatible((string) ($x['type'] ?? ''), (string) ($new[$code]['type'] ?? ''));
                    $breaking[] = '表单「'.$f['name'].'」字段「'.($x['label'] ?? $code).'」类型 '.$x['type'].' → '.$new[$code]['type'].($compatible ? '（兼容）' : '（不兼容）');
                }
            }
            if (array_diff_key($new, $old) !== []) {
                $added = true;
            }
        }
        if ($breaking !== []) {
            if ($nv[0] <= $pv[0]) {
                $out[] = ['level' => 'error', 'code' => 'VERSION_BUMP_TOO_SMALL', 'msg' => '有删除或类型变更，必须升大版本：'.implode('；', array_slice($breaking, 0, 5)), 'ref' => null];
            }
            if ($next->ofType('migration') === []) {
                $out[] = ['level' => 'error', 'code' => 'MIGRATION_REQUIRED', 'msg' => '大版本有破坏性变更，必须带数据迁移（migrations/）', 'ref' => null];
            }
            if (! ($next->manifest['compat']['breaking'] ?? false)) {
                $out[] = ['level' => 'error', 'code' => 'BREAKING_NOT_DECLARED', 'msg' => '有破坏性变更，manifest.compat.breaking 必须为 true', 'ref' => null];
            }
        } elseif ($added && $nv[0] === $pv[0] && $nv[1] === $pv[1]) {
            $out[] = ['level' => 'warning', 'code' => 'VERSION_PATCH_ADDS', 'msg' => '新增了对象或字段，建议升小版本（minor）而不是补丁版本', 'ref' => null];
        }

        return $out;
    }

    /** @return array{0: int, 1: int, 2: int} */
    public static function semver(string $v): array
    {
        preg_match('/^(\d+)\.(\d+)\.(\d+)/', $v, $m);

        return [(int) ($m[1] ?? 0), (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
    }
}
