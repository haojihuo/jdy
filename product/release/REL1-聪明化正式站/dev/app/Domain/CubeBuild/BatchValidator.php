<?php

namespace App\Domain\CubeBuild;

/**
 * 存批之前的整批校验（契约 37 · 6.7）。图纸可能受附件里的文字影响，所以不管是谁写的都要过这一关：
 * 动作在表里、参数合格、代号指得到东西、只删自己加的、审批条件覆盖所有情况。
 */
final class BatchValidator
{
    public const KINDS = ['structure' => 'group', 'form' => 'form', 'approval' => 'flow'];

    private const MAX_STEPS = 400;

    /**
     * @param  array<string, mixed>  $batch
     * @param  callable(string $kind, string $key): (array<string, mixed>|null)  $object  查代号：返回 {fields, column_id, origin}，没有返回 null
     * @return list<string> 大白话问题；空 = 合格
     */
    public static function check(array $batch, int $systemAppId, callable $object): array
    {
        $kind = $batch['kind'] ?? null;
        $target = $batch['target'] ?? null;
        $steps = $batch['steps'] ?? null;
        if (! is_string($kind) || ! isset(self::KINDS[$kind])) {
            return ['不认识的批类型'];
        }
        if (! is_array($target) || ($target['kind'] ?? null) !== self::KINDS[$kind] || ! ActionCatalog::key($target['key'] ?? null)
            || ! is_string($target['name'] ?? null) || trim($target['name']) === '' || mb_strlen($target['name']) > 100) {
            return ['没有写清楚要搭的是什么'];
        }
        if (isset($target['column_id']) && (! is_int($target['column_id']) || $target['column_id'] <= 0)) {
            return ['栏目编号不对'];
        }
        if (! is_array($steps) || ! array_is_list($steps) || $steps === [] || count($steps) > self::MAX_STEPS) {
            return ['步骤数量不对'];
        }

        $problems = [];
        foreach ($steps as $i => $step) {
            $action = is_array($step) ? ($step['action'] ?? null) : null;
            if (! is_string($action) || ! ActionCatalog::has($action) || ! ActionCatalog::allowedIn($action, $kind)) {
                $problems[] = '第 '.($i + 1).' 步的动作不允许';

                continue;
            }
            if (($bad = ActionCatalog::checkParams($action, $step['params'] ?? [])) !== null) {
                $problems[] = '第 '.($i + 1).' 步：'.$bad;
            }
            $say = $step['say'] ?? null;
            if (! is_string($say) || trim($say) === '' || mb_strlen($say) > 120) {
                $problems[] = '第 '.($i + 1).' 步没有说明';
            }
        }
        if ($problems !== []) {
            return array_slice($problems, 0, 10);
        }

        return array_slice(match ($kind) {
            'form' => self::form($batch, $steps, $object),
            'approval' => self::approval($steps, $systemAppId, $target, $object),
            default => count($steps) === 1 ? [] : ['一批只能建一个分组'],
        }, 0, 10);
    }

    /** @param list<array<string, mixed>> $steps  @return list<string> */
    private static function form(array $batch, array $steps, callable $object): array
    {
        $out = [];
        $key = $batch['target']['key'];
        $known = $object('form', $key);
        $declared = is_array($batch['fields'] ?? null) ? $batch['fields'] : [];
        // 人建的表单只许引用，不许改（契约 37 · 6.13）
        if (($known['origin'] ?? '') === 'human') {
            return ['这张表单是人建的，AI 只引用、不修改'];
        }
        if (! empty($batch['target']['column_id']) && $batch['target']['column_id'] !== ($known['column_id'] ?? null)) {
            return ['要改的表单不是 AI 在这个系统里建的'];
        }
        // 这张表单已经保存过的字段：同一张表单补存第二次时用
        foreach ($known['fields'] ?? [] as $k => $f) {
            if (! empty($f['id'])) {
                $declared[$k] = $f;
            }
        }
        // 已经在表单里的字段
        $types = $mine = [];
        foreach ($declared as $key => $f) {
            if (! ActionCatalog::key($key) || ! is_array($f)) {
                return ['字段代号不对'];
            }
            if (! empty($f['id'])) {
                $types[$key] = (string) ($f['type'] ?? '');
                // mine 由后台按回执写，规划方写的不算（RunService::replan 会先去掉）
                if (($f['mine'] ?? false) === true) {
                    $mine[$key] = true;
                }
            }
        }
        $options = [];
        $creates = false;
        foreach ($steps as $i => $s) {
            $n = '第 '.($i + 1).' 步：';
            $p = $s['params'] ?? [];
            $action = $s['action'];
            if ($action === 'tree.newForm') {
                if ($creates || $i !== 0) {
                    $out[] = $n.'一批只能新建一张表单，而且要放在最前面';
                }
                $creates = true;
                if (isset($p['group']) && $object('group', $p['group']) === null) {
                    $out[] = $n.'分组还没有安排';
                }
            }
            if ($action === 'tree.openForm' && (($ref = ActionCatalog::ref($p['column_id'], 'column')) !== null ? $ref !== $key : $p['column_id'] !== ($known['column_id'] ?? null))) {
                $out[] = $n.'打开的不是这一批要改的表单';
            }
            if ($action === 'field.add') {
                if (isset($types[$p['field']])) {
                    $out[] = $n.'字段代号重复';
                }
                if (isset($p['into']) && ($types[$p['into']] ?? '') !== 'subform') {
                    $out[] = $n.'只能放进子表单';
                }
                if (isset($p['into']) && $p['type'] === 'subform') {
                    $out[] = $n.'子表单里不能再放子表单';
                }
                $types[$p['field']] = $p['type'];
                $mine[$p['field']] = true;
            } elseif (isset($p['field']) && ! isset($types[$p['field']])) {
                $out[] = $n.'字段「'.$p['field'].'」还不存在';

                continue;
            }
            if (isset($p['before']) && ! isset($types[$p['before']])) {
                $out[] = $n.'要排在前面的字段还不存在';
            }
            $type = $types[$p['field'] ?? ''] ?? '';
            // 人加的字段一个设置都不动，只能拿来当位置参照
            if (isset($p['field']) && $action !== 'field.add' && $action !== 'field.select' && ! isset($mine[$p['field']])) {
                $out[] = $n.'这个字段是人加的，AI 不改它';

                continue;
            }
            $bad = match ($action) {
                'field.setOptions', 'field.setDefaultOption' => ! in_array($type, ActionCatalog::OPTION_TYPES, true),
                'field.setSpan' => in_array($type, ActionCatalog::FULL_ONLY, true),
                'field.setSource', 'field.setFillRules' => $type !== 'select_data',
                'field.setRelation' => ($types[$p['radio']] ?? '') !== 'radio',
                'field.remove' => ! isset($mine[$p['field']]),
                default => false,
            };
            if ($bad) {
                $out[] = $n.($action === 'field.remove' ? '只能删 AI 这次自己加的字段' : '这种字段不能这样设置');
            }
            if ($action === 'field.setOptions') {
                $options[$p['field']] = $p['options'];
            }
            if ($action === 'field.setDefaultOption' && isset($options[$p['field']]) && ! in_array($p['value'], $options[$p['field']], true)) {
                $out[] = $n.'默认值不在选项里';
            }
            if ($action === 'field.setRelation' && isset($options[$p['radio']]) && ! in_array($p['option'], $options[$p['radio']], true)) {
                $out[] = $n.'联动的选项不存在';
            }
            if ($action === 'field.setSource' && $object('form', $p['form']) === null) {
                $out[] = $n.'来源表单不在这次搭建里';
            }
            if ($action === 'field.setFillRules') {
                foreach ($p['rules'] as $r) {
                    if (! isset($types[$r['to']])) {
                        $out[] = $n.'要带出的字段还不存在';
                    }
                }
            }
            if ($action === 'field.remove') {
                unset($types[$p['field']], $mine[$p['field']]);
            }
        }
        if (! $creates && $known === null) {
            $out[] = '没有说明要改哪张表单';
        }
        if (end($steps)['action'] !== 'form.save' || count(array_filter($steps, static fn ($s) => $s['action'] === 'form.save')) !== 1) {
            $out[] = '一张表单要在最后保存一次';
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $steps  @param array<string, mixed> $target  @return list<string> */
    private static function approval(array $steps, int $systemAppId, array $target, callable $object): array
    {
        $out = [];
        $form = is_string($target['form'] ?? null) ? $object('form', $target['form']) : null;
        if ($form === null) {
            return ['审批流没有对应的表单'];
        }
        if (($form['origin'] ?? '') === 'human') {
            return ['这张表单是人建的，审批流请您自己设置'];
        }
        $fields = (array) ($form['fields'] ?? []);
        $nodes = $branches = $approvers = $rules = [];
        $saves = 0;
        foreach ($steps as $i => $s) {
            $n = '第 '.($i + 1).' 步：';
            $p = $s['params'] ?? [];
            $known = static fn ($k) => isset($nodes[$k]) || isset($branches[$k]);
            switch ($s['action']) {
                case 'approval.open':
                    if ($p['system_app_id'] !== $systemAppId) {
                        $out[] = $n.'不是这个系统的审批流';
                    }
                    if (($ref = ActionCatalog::ref($p['column_id'], 'column')) !== null ? $ref !== $target['form'] : ($p['column_id'] !== ($form['column_id'] ?? null))) {
                        $out[] = $n.'打开的不是这张表单的审批流';
                    }
                    break;
                case 'approval.add_node':
                case 'approval.add_condition':
                    if ($known($p['key'])) {
                        $out[] = $n.'代号重复';
                    }
                    if (isset($p['after']) && ! isset($nodes[$p['after']])) {
                        $out[] = $n.'前一个节点还不存在';
                    }
                    if (isset($p['in']) && ! isset($branches[$p['in']])) {
                        $out[] = $n.'分支还不存在';
                    }
                    $nodes[$p['key']] = $s['action'] === 'approval.add_node' ? 'approve' : 'condition';
                    foreach ($p['branches'] ?? [] as $b) {
                        $branches[$b['key']] = ($b['fallback'] ?? false) === true;
                    }
                    break;
                case 'approval.set_approver':
                    if (($nodes[$p['node']] ?? '') !== 'approve') {
                        $out[] = $n.'审批节点还不存在';
                    }
                    if ($p['source'] === 'member' && empty($p['members'])) {
                        $out[] = $n.'没有选审批人';
                    }
                    if ($p['source'] === 'memberField' && ! in_array(self::fieldType($p['field_id'] ?? null, $target['form'], $fields), ActionCatalog::MEMBER_TYPES, true)) {
                        $out[] = $n.'审批人字段不对';
                    }
                    if ($p['source'] === 'deptLeader' && empty($p['level'])) {
                        $out[] = $n.'没有说明找哪一级负责人';
                    }
                    $approvers[$p['node']] = true;
                    break;
                case 'approval.set_branch':
                    if (! isset($branches[$p['branch']])) {
                        $out[] = $n.'分支还不存在';
                        break;
                    }
                    if ((($p['fallback'] ?? false) === true) !== $branches[$p['branch']]) {
                        $out[] = $n.'「其他情况」只能是最后一条';
                        break;
                    }
                    if (! $branches[$p['branch']] && empty($p['rules'])) {
                        $out[] = $n.'没有写条件';
                    }
                    foreach ($p['rules'] ?? [] as $r) {
                        $type = self::fieldType($r['field_id'], $target['form'], $fields);
                        if ($type === null || ! in_array($r['op'], ActionCatalog::CONDITION_OPS[$type] ?? [], true)) {
                            $out[] = $n.'这个字段不能这样作条件';
                        }
                    }
                    $rules[$p['branch']] = true;
                    break;
                case 'approval.set_fields':
                    if (($nodes[$p['node']] ?? '') !== 'approve') {
                        $out[] = $n.'审批节点还不存在';
                    }
                    foreach ($p['fields'] as $f) {
                        if (self::fieldType($f['field_id'], $target['form'], $fields, true) === null) {
                            $out[] = $n.'要设权限的字段不在这张表单里';
                        }
                    }
                    break;
                case 'approval.save_draft':
                    $saves++;
                    if (array_diff_key(array_filter($nodes, static fn ($t) => $t === 'approve'), $approvers) !== []) {
                        $out[] = $n.'还有节点没有审批人';
                    }
                    if (array_diff_key($branches, $rules) !== []) {
                        $out[] = $n.'还有分支没有条件';
                    }
                    break;
            }
        }
        if ($saves !== 1 || $steps[0]['action'] !== 'approval.open') {
            $out[] = '审批流要先打开，最后保存一次草稿';
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $fields */
    private static function fieldType(mixed $ref, string $formKey, array $fields, bool $inSubform = false): ?string
    {
        $key = ActionCatalog::ref($ref, 'field');
        foreach ($fields as $k => $f) {
            if ($key !== null ? $key === $formKey.'.'.$k : (is_string($ref) && $ref !== '' && ($f['id'] ?? null) === $ref)) {
                // 子表里的字段不能作条件、也不能当审批人
                return $inSubform || empty($f['parent']) ? (string) ($f['type'] ?? '') : null;
            }
        }

        return null;
    }
}
