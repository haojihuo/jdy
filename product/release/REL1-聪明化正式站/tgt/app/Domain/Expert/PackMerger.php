<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Contract\FieldTypeVocabulary;
use Illuminate\Support\Str;

/**
 * 把多个知识包片段合并成一份知识包。
 *
 * 合并发生在两个地方，用的是同一套规则：
 *  - 一篇资料内部，各段抽取结果合并成这一篇的 compiled_json；
 *  - 一个专家名下所有资料的 compiled_json 合并成新一版 pack_json。
 *
 * 重复是常态而不是异常：同一个模块在总则和分则里都会提到，两份不同资料也会都
 * 讲到风险分级管控。所以合并的核心不是「去重」而是**取信息量更大的那一份**：
 * 同 key 的模块保留描述更全的，表单按 key 并集，字段按 code 并集。这样多喂一份
 * 资料只会让知识包更厚，不会互相冲掉。
 */
class PackMerger
{
    /**
     * @param  array<int, array<string, mixed>|null>  $fragments
     * @return array<string, mixed>
     */
    public function merge(array $fragments): array
    {
        $modules = [];
        $questions = [];
        $rules = [];
        $glossary = [];
        $prints = [];

        foreach ($fragments as $fragment) {
            if (! is_array($fragment)) {
                continue;
            }

            $this->mergeModules($modules, $fragment['modules'] ?? []);
            $this->mergeKeyed($questions, $fragment['questions'] ?? [], 'key');
            $this->mergeRules($rules, $fragment['completeness_rules'] ?? []);
            $this->mergeKeyed($glossary, $fragment['glossary'] ?? [], 'term');
            $this->mergePrintTemplates($prints, $fragment['print_templates'] ?? []);
        }

        return [
            'modules' => array_values($modules),
            'questions' => array_values($questions),
            'completeness_rules' => array_values($rules),
            'glossary' => array_values($glossary),
            'print_templates' => array_values($prints),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $into
     */
    private function mergeModules(array &$into, mixed $incoming): void
    {
        foreach ($this->rows($incoming) as $raw) {
            $module = $this->normalizeModule($raw);
            $key = $module['key'];

            if ($key === '') {
                continue;
            }

            if (! isset($into[$key])) {
                $into[$key] = $module;

                continue;
            }

            $into[$key] = $this->combineModule($into[$key], $module);
        }
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function combineModule(array $existing, array $incoming): array
    {
        $forms = [];

        foreach ([$existing['forms'], $incoming['forms']] as $list) {
            foreach ($list as $form) {
                $key = (string) $form['key'];

                $forms[$key] = isset($forms[$key])
                    ? $this->combineForm($forms[$key], $form)
                    : $form;
            }
        }

        return [
            'key' => $existing['key'],
            'name' => $this->richer($existing['name'], $incoming['name']),
            // 冲突时取更重要的那一档：一份资料说它是核心，就按核心办
            'priority' => $this->strongerPriority($existing['priority'], $incoming['priority']),
            'purpose' => $this->richer($existing['purpose'], $incoming['purpose']),
            'regulation_refs' => $this->unionStrings($existing['regulation_refs'], $incoming['regulation_refs']),
            'forms' => array_values($forms),
        ];
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function combineForm(array $existing, array $incoming): array
    {
        $fields = [];

        foreach ([$existing['fields'], $incoming['fields']] as $list) {
            foreach ($list as $field) {
                $code = (string) $field['code'];

                // 同 code 取选项更全、说明更全的那一版
                $fields[$code] = isset($fields[$code])
                    ? $this->combineField($fields[$code], $field)
                    : $field;
            }
        }

        return [
            'key' => $existing['key'],
            'name' => $this->richer($existing['name'], $incoming['name']),
            // flow_form 优先：一份资料说要审批，就按要审批算
            'node_type' => $existing['node_type'] === 'flow_form' || $incoming['node_type'] === 'flow_form'
                ? 'flow_form'
                : 'form',
            'purpose' => $this->richer($existing['purpose'], $incoming['purpose']),
            'fields' => array_values($fields),
            'approval_hint' => $this->firstNonEmpty($existing['approval_hint'], $incoming['approval_hint']),
            'print_hint' => $this->firstNonEmpty($existing['print_hint'], $incoming['print_hint']),
            'reports' => $this->unionStrings($existing['reports'], $incoming['reports']),
            'alerts' => $this->unionStrings($existing['alerts'], $incoming['alerts']),
        ];
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function combineField(array $existing, array $incoming): array
    {
        return [
            'code' => $existing['code'],
            'label' => $this->richer($existing['label'], $incoming['label']),
            'type' => $existing['type'],
            // 有一份资料说必填就必填：字段基线是下限，宽松一侧不该赢
            'required' => $existing['required'] || $incoming['required'],
            'options' => $this->unionStrings($existing['options'], $incoming['options']),
        ];
    }

    /**
     * 按某个键去重的简单列表（问题库、术语表）。
     *
     * @param  array<string, array<string, mixed>>  $into
     */
    private function mergeKeyed(array &$into, mixed $incoming, string $keyName): void
    {
        foreach ($this->rows($incoming) as $row) {
            $key = trim((string) ($row[$keyName] ?? ''));

            if ($key === '') {
                continue;
            }

            // 先到先得：问题与术语没有「更全」的客观标准，反复覆盖只会让结果
            // 随资料顺序漂移
            $into[$key] ??= ['__key' => $key] + $row;
            unset($into[$key]['__key']);
        }
    }

    /** @param array<string, array<string, mixed>> $into */
    private function mergeRules(array &$into, mixed $incoming): void
    {
        foreach ($this->rows($incoming) as $rule) {
            $kind = (string) ($rule['kind'] ?? '');

            $identity = match ($kind) {
                'module_required' => 'module:'.($rule['module'] ?? ''),
                'field_required' => 'field:'.($rule['form'] ?? '').'.'.($rule['code'] ?? ''),
                default => '',
            };

            if ($identity === '' || str_ends_with($identity, ':') || str_ends_with($identity, '.')) {
                continue;
            }

            $into[$identity] ??= $rule;
        }
    }

    // ---------- 规范化 ----------

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeModule(array $raw): array
    {
        $priority = (string) ($raw['priority'] ?? KnowledgePack::PRIORITY_RECOMMENDED);

        return [
            'key' => $this->slug($raw['key'] ?? '', ''),
            'name' => trim((string) ($raw['name'] ?? '')),
            'priority' => in_array($priority, [
                KnowledgePack::PRIORITY_CORE,
                KnowledgePack::PRIORITY_RECOMMENDED,
                KnowledgePack::PRIORITY_OPTIONAL,
            ], true) ? $priority : KnowledgePack::PRIORITY_RECOMMENDED,
            'purpose' => trim((string) ($raw['purpose'] ?? '')),
            'regulation_refs' => $this->strings($raw['regulation_refs'] ?? []),
            'forms' => $this->normalizeForms($raw['forms'] ?? []),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function normalizeForms(mixed $incoming): array
    {
        $forms = [];

        foreach ($this->rows($incoming) as $raw) {
            $key = $this->slug($raw['key'] ?? '', 'frm_');

            if ($key === '') {
                continue;
            }

            $forms[] = [
                'key' => $key,
                'name' => trim((string) ($raw['name'] ?? '')),
                'node_type' => ($raw['node_type'] ?? '') === 'flow_form' ? 'flow_form' : 'form',
                'purpose' => trim((string) ($raw['purpose'] ?? '')),
                'fields' => $this->normalizeFields($raw['fields'] ?? []),
                'approval_hint' => $this->nullableString($raw['approval_hint'] ?? null),
                'print_hint' => $this->nullableString($raw['print_hint'] ?? null),
                'reports' => $this->strings($raw['reports'] ?? []),
                'alerts' => $this->strings($raw['alerts'] ?? []),
            ];
        }

        return $forms;
    }

    /** @return array<int, array<string, mixed>> */
    private function normalizeFields(mixed $incoming): array
    {
        $fields = [];

        foreach ($this->rows($incoming) as $raw) {
            $code = $this->slug($raw['code'] ?? '', '');
            // 类型走生成器那套同一份词表与别名表：模型在这里吐 "date" 的概率
            // 跟在字段阶段一样高，没必要放到下游才纠
            $type = FieldTypeVocabulary::normalize($raw['type'] ?? null);

            if ($code === '' || $type === null) {
                continue;
            }

            $fields[] = [
                'code' => $code,
                'label' => trim((string) ($raw['label'] ?? '')) ?: $code,
                'type' => $type,
                'required' => (bool) ($raw['required'] ?? false),
                // 不支持选项的类型别留着 options，下游会当脏数据
                'options' => FieldTypeVocabulary::supportsOptions($type)
                    ? $this->strings($raw['options'] ?? [])
                    : [],
            ];
        }

        return $fields;
    }

    /**
     * 打印版式按 code 合并。骨架更完整的那份留下 —— 投喂资料时模型可能只抽到
     * 一个名字，手写知识包里才有真正能展开的 blocks。
     *
     * @param  array<string, array<string, mixed>>  $into
     */
    private function mergePrintTemplates(array &$into, mixed $incoming): void
    {
        foreach ($this->rows($incoming) as $raw) {
            $code = $this->slug($raw['code'] ?? '', '');

            if ($code === '' || ! is_array($raw['skeleton'] ?? null)) {
                continue;
            }

            $candidate = [
                'code' => $code,
                'name' => trim((string) ($raw['name'] ?? $code)),
                'description' => trim((string) ($raw['description'] ?? '')),
                'skeleton' => $raw['skeleton'],
            ];

            if (! isset($into[$code])) {
                $into[$code] = $candidate;

                continue;
            }

            $existingBlocks = count($into[$code]['skeleton']['blocks'] ?? []);
            $incomingBlocks = count($candidate['skeleton']['blocks'] ?? []);

            if ($incomingBlocks > $existingBlocks) {
                $into[$code] = $candidate;
            }
        }
    }

    // ---------- 小工具 ----------

    /** @return array<int, array<string, mixed>> */
    private function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function slug(mixed $raw, string $prefix): string
    {
        $slug = Str::snake(trim((string) $raw));
        $slug = strtolower((string) preg_replace('/[^a-z0-9_]/i', '_', $slug));
        $slug = trim((string) preg_replace('/_+/', '_', $slug), '_');

        if ($slug === '' || preg_match('/^[a-z]/', $slug) !== 1) {
            return '';
        }

        return $prefix !== '' && ! str_starts_with($slug, $prefix) ? $prefix.$slug : $slug;
    }

    /** @return array<int, string> */
    private function strings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_string($item) || is_numeric($item)) {
                $text = trim((string) $item);

                if ($text !== '') {
                    $out[] = $text;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array<int, string>  $a
     * @param  array<int, string>  $b
     * @return array<int, string>
     */
    private function unionStrings(array $a, array $b): array
    {
        return array_values(array_unique(array_merge($a, $b)));
    }

    /** 两段文字取更长的那一段：抽取结果的差别几乎总是「一句 vs 一个词」 */
    private function richer(string $a, string $b): string
    {
        return mb_strlen($b) > mb_strlen($a) ? $b : $a;
    }

    private function firstNonEmpty(?string $a, ?string $b): ?string
    {
        return $a !== null && $a !== '' ? $a : ($b !== '' ? $b : null);
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function strongerPriority(string $a, string $b): string
    {
        $rank = [
            KnowledgePack::PRIORITY_OPTIONAL => 0,
            KnowledgePack::PRIORITY_RECOMMENDED => 1,
            KnowledgePack::PRIORITY_CORE => 2,
        ];

        return ($rank[$b] ?? 1) > ($rank[$a] ?? 1) ? $b : $a;
    }
}
