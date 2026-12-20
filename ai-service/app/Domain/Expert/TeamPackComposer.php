<?php

namespace App\Domain\Expert;

/**
 * 把一支专家团队的知识包拼成一份。
 *
 * 和 PackMerger 不是一回事：那边合并的是同一位专家的多份资料，同 key 就是同一样东西；这边是
 * 几个行业各自的蓝本，同 key 可能毫不相干，不同 key 反而可能是同一张「客户档案」。所以规则是：
 *  - 模块、表单、打印版式、报表各记归属专家（expert_id）；key 撞了而内容不同就改名，不互相覆盖；
 *  - 同一样东西只留一张，字段取并集，其余专家改成引用它（shared_forms / aliases）；
 *  - 主专家在前，有分歧时以主专家的为准。
 *
 * 纯计算，不查库。
 */
final class TeamPackComposer
{
    /**
     * @param  array<int, array{expert_id: int, name: string, role: string, pack: KnowledgePack}>  $experts  主专家在前
     * @param  array<int, string>  $selectedModules  已勾选的模块 key；空 = 还没到勾选这一步
     */
    public static function compose(array $experts, array $selectedModules = []): KnowledgePack
    {
        $selected = array_flip($selectedModules);
        $modules = [];   // key => module（不含 forms）
        $entries = [];   // 逐张表单：expert_id, module, key, origKey, form, owner（归到哪张）
        $formKeys = [];
        $moduleAlias = []; // [expert_id][原 key] => 现 key

        foreach ($experts as $expert) {
            $id = $expert['expert_id'];

            foreach ($expert['pack']->modules() as $module) {
                $origKey = (string) ($module['key'] ?? '');

                if ($origKey === '') {
                    continue;
                }

                $key = self::moduleKey($modules, $module, $origKey, $id);
                $moduleAlias[$id][$origKey] = $key;
                $forms = $expert['pack']->moduleForms($module);

                if (! isset($modules[$key])) {
                    unset($module['forms']);
                    $modules[$key] = ['key' => $key, 'expert_id' => $id, 'expert_name' => $expert['name'], 'form_total' => 0] + $module;
                }

                $modules[$key]['form_total'] += count($forms);

                foreach ($forms as $form) {
                    $entries[] = self::entry($entries, $formKeys, $form, $key, $id);
                }
            }
        }

        $owners = self::electOwners($entries, $selected);
        $alias = []; // [expert_id][原表单 key] => 留下来的 key
        $shared = [];

        foreach ($entries as $i => $entry) {
            $owner = $owners[$entry['group']];
            $alias[$entry['expert_id']][$entry['orig_key']] = $entries[$owner]['key'];

            if ($owner === $i) {
                continue;
            }

            $entries[$owner]['form'] = self::unite($entries[$owner]['form'], $entry['form']);
            $shared[$owner]['used_by'][] = ['expert_id' => $entry['expert_id'], 'module' => $entry['module']];
            $shared[$owner]['aliases'][] = (string) ($entry['form']['name'] ?? '');
            $shared[$owner]['aliases'][] = $entry['orig_key'];
        }

        $sharedForms = [];

        foreach ($shared as $i => $info) {
            $sharedForms[] = [
                'key' => $entries[$i]['key'],
                'name' => (string) ($entries[$i]['form']['name'] ?? ''),
                'expert_id' => $entries[$i]['expert_id'],
                'module' => $entries[$i]['module'],
                'used_by' => array_values(array_unique($info['used_by'], SORT_REGULAR)),
                'aliases' => array_values(array_unique(array_filter($info['aliases']))),
            ];
        }

        foreach (array_keys($modules) as $key) {
            $modules[$key]['forms'] = [];
        }

        $prints = self::printTemplates($experts);

        foreach ($entries as $i => $entry) {
            if ($owners[$entry['group']] !== $i) {
                continue;
            }

            $form = ['key' => $entry['key'], 'expert_id' => $entry['expert_id']] + $entry['form'];
            $hint = (string) ($form['print_hint'] ?? '');
            $form['print_hint'] = $prints['alias'][$entry['expert_id']][$hint] ?? ($form['print_hint'] ?? null);
            $modules[$entry['module']]['forms'][] = self::linkShared($form, $sharedForms);
        }

        return KnowledgePack::fromArray([
            'modules' => array_values($modules),
            'questions' => self::questions($experts),
            'completeness_rules' => self::rules($experts, $selected, $moduleAlias, $alias, $entries, $owners),
            'glossary' => self::glossary($experts),
            'print_templates' => $prints['templates'],
            'data_flows' => self::dataFlows($experts, $alias),
            'shared_forms' => $sharedForms,
        ]);
    }

    /** @param array<string, array<string, mixed>> $modules */
    private static function moduleKey(array $modules, array $module, string $key, int $expertId): string
    {
        $name = FormConcept::fold((string) ($module['name'] ?? ''));

        // 同名模块就是同一块业务，表单并进去
        foreach ($modules as $existingKey => $existing) {
            if ($name !== '' && $existing['expert_id'] !== $expertId && FormConcept::fold((string) ($existing['name'] ?? '')) === $name) {
                return (string) $existingKey;
            }
        }

        return isset($modules[$key]) ? $key.'_e'.$expertId : $key;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<string, true>  $used
     * @return array<string, mixed>
     */
    private static function entry(array $entries, array &$used, array $form, string $module, int $expertId): array
    {
        $origKey = (string) ($form['key'] ?? '');
        $group = count($entries);

        foreach ($entries as $existing) {
            if ($existing['expert_id'] !== $expertId && FormConcept::same($existing['form'], $form, true)) {
                $group = $existing['group'];

                break;
            }
        }

        $key = $origKey !== '' ? $origKey : 'frm_e'.$expertId.'_'.count($entries);

        // 归到同一组的只会留下一张，key 相同不算撞
        if (isset($used[$key]) && $used[$key] !== $group) {
            $key .= '_e'.$expertId;
        }

        $used[$key] = $group;

        return ['expert_id' => $expertId, 'module' => $module, 'key' => $key, 'orig_key' => $origKey, 'form' => $form, 'group' => $group];
    }

    /**
     * 每一组同义表单留哪一张：先看模块有没有被勾上，再看谁排在前面（主专家优先）。
     *
     * 必须看勾选 —— 留在一个没勾的模块里，等于两边都没有这张表。
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<string, int>  $selected
     * @return array<int, int> group => entries 的下标
     */
    private static function electOwners(array $entries, array $selected): array
    {
        $owners = [];

        foreach ($entries as $i => $entry) {
            $current = $owners[$entry['group']] ?? null;

            if ($current === null
                || ($selected !== [] && isset($selected[$entry['module']]) && ! isset($selected[$entries[$current]['module']]))) {
                $owners[$entry['group']] = $i;
            }
        }

        return $owners;
    }

    /**
     * 两张同义表单的字段取并集；留下来那张的名字、说明、类型不动。
     *
     * @param  array<string, mixed>  $kept
     * @param  array<string, mixed>  $other
     * @return array<string, mixed>
     */
    private static function unite(array $kept, array $other): array
    {
        $fields = is_array($kept['fields'] ?? null) ? array_values(array_filter($kept['fields'], 'is_array')) : [];
        $codes = array_flip(array_map(static fn (array $f): string => (string) ($f['code'] ?? ''), $fields));
        $labels = array_flip(array_map(static fn (array $f): string => FormConcept::fold((string) ($f['label'] ?? '')), $fields));

        foreach (is_array($other['fields'] ?? null) ? $other['fields'] : [] as $field) {
            if (! is_array($field)
                || isset($codes[(string) ($field['code'] ?? '')])
                || isset($labels[FormConcept::fold((string) ($field['label'] ?? ''))])) {
                continue;
            }

            // 并进来的是另一位专家关心的补充信息，不能因为它把主表变得难填
            $fields[] = ['required' => false] + $field;
        }

        $kept['fields'] = $fields;
        $kept['node_type'] = FormConcept::isFlow($kept) || FormConcept::isFlow($other) ? 'flow_form' : 'form';

        foreach (['approval_hint', 'print_hint'] as $hint) {
            if (trim((string) ($kept[$hint] ?? '')) === '' && trim((string) ($other[$hint] ?? '')) !== '') {
                $kept[$hint] = $other[$hint];
            }
        }

        foreach (['reports', 'alerts'] as $list) {
            $kept[$list] = array_values(array_unique(array_merge((array) ($kept[$list] ?? []), (array) ($other[$list] ?? []))));
        }

        return $kept;
    }

    /**
     * 别的表单里填「客户」的那一格，改成从留下来的客户档案里选。
     *
     * 只留一张却各填各的文字，等于没有打通 —— 合并的意义就在这一步。
     *
     * @param  array<string, mixed>  $form
     * @param  array<int, array<string, mixed>>  $shared
     * @return array<string, mixed>
     */
    private static function linkShared(array $form, array $shared): array
    {
        foreach ($shared as $target) {
            if ($target['key'] === $form['key']) {
                continue;
            }

            $labels = array_flip(FormConcept::referenceLabels((string) $target['name']));

            foreach (is_array($form['fields'] ?? null) ? $form['fields'] : [] as $i => $field) {
                if (is_array($field)
                    && in_array((string) ($field['type'] ?? ''), ['input_text', 'select_data'], true)
                    && isset($labels[FormConcept::fold((string) ($field['label'] ?? ''))])) {
                    $form['fields'][$i] = ['type' => 'select_data', 'target_form_key' => $target['key'], 'target_form_name' => $target['name']] + $field;
                }
            }
        }

        return $form;
    }

    /** @return array<int, array<string, mixed>> */
    private static function questions(array $experts): array
    {
        $questions = [];

        foreach ($experts as $expert) {
            foreach ($expert['pack']->questions() as $question) {
                $key = (string) ($question['key'] ?? '');

                if ($key !== '') {
                    $questions[$key] ??= ['expert_id' => $expert['expert_id']] + $question;
                }
            }
        }

        return array_values($questions);
    }

    /** @return array<int, array<string, mixed>> */
    private static function glossary(array $experts): array
    {
        $terms = [];

        foreach ($experts as $expert) {
            foreach ($expert['pack']->glossary() as $term) {
                $name = (string) ($term['term'] ?? '');

                if ($name !== '') {
                    $terms[$name] ??= ['expert_id' => $expert['expert_id']] + $term;
                }
            }
        }

        return array_values($terms);
    }

    /**
     * 完整度标尺。主专家的全量照旧；子专家只负责用户勾了的那几个模块 ——
     * 请安全专家来补一块，不等于客户要上一整套安全生产标准化。
     *
     * @return array<int, array<string, mixed>>
     */
    private static function rules(array $experts, array $selected, array $moduleAlias, array $formAlias, array $entries, array $owners): array
    {
        $formModule = [];

        foreach ($entries as $i => $entry) {
            if ($owners[$entry['group']] === $i) {
                $formModule[$entry['key']] = $entry['module'];
            }
        }

        $rules = [];

        foreach ($experts as $expert) {
            $id = $expert['expert_id'];
            $isLead = $expert['role'] === ExpertTeam::ROLE_LEAD;

            foreach ($expert['pack']->completenessRules() as $rule) {
                if (isset($rule['module'])) {
                    $rule['module'] = $moduleAlias[$id][(string) $rule['module']] ?? $rule['module'];
                }

                if (isset($rule['form'])) {
                    $rule['form'] = $formAlias[$id][(string) $rule['form']] ?? $rule['form'];
                }

                $module = (string) ($rule['module'] ?? $formModule[(string) ($rule['form'] ?? '')] ?? '');

                if (! $isLead && ! isset($selected[$module])) {
                    continue;
                }

                $identity = implode('|', [$rule['kind'] ?? '', $rule['module'] ?? '', $rule['form'] ?? '', $rule['code'] ?? '']);
                $rules[$identity] ??= $rule;
            }
        }

        return array_values($rules);
    }

    /** @return array{templates: array<int, array<string, mixed>>, alias: array<int, array<string, string>>} */
    private static function printTemplates(array $experts): array
    {
        $templates = [];
        $alias = [];

        foreach ($experts as $expert) {
            $id = $expert['expert_id'];

            foreach ($expert['pack']->printTemplates() as $code => $template) {
                $code = (string) $code;

                if (isset($templates[$code]) && ($templates[$code]['skeleton'] ?? null) !== ($template['skeleton'] ?? null)) {
                    $alias[$id][$code] = $code.'_e'.$id;
                    $code .= '_e'.$id;
                } elseif (isset($templates[$code])) {
                    continue;
                }

                $templates[$code] = ['code' => $code, 'expert_id' => $id] + $template;
            }
        }

        return ['templates' => array_values($templates), 'alias' => $alias];
    }

    /**
     * 报表按专家轮流排：一套系统最多铺十张，全按各自的优先级排的话，主专家会把名额占满，
     * 子专家的模块一张统计都没有。
     *
     * @return array<int, array<string, mixed>>
     */
    private static function dataFlows(array $experts, array $formAlias): array
    {
        $flows = [];

        foreach ($experts as $position => $expert) {
            $id = $expert['expert_id'];
            $rank = 0;

            foreach ($expert['pack']->dataFlows() as $code => $flow) {
                $code = (string) $code;
                $code = isset($flows[$code]) ? $code.'_e'.$id : $code;
                $source = (string) ($flow['source']['form_key'] ?? '');
                $flow['source']['form_key'] = $formAlias[$id][$source] ?? $source;
                $flows[$code] = ['code' => $code, 'expert_id' => $id, 'priority' => ++$rank * 10 + $position] + $flow;
            }
        }

        return array_values($flows);
    }
}
