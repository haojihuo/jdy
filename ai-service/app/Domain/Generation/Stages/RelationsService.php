<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\OutlinePhase;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldMutator;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 5：解析跨表单关联。
 *
 * 这一步刻意不调模型。字段阶段已经让模型写下了「这个字段指向哪张表单」的意图，
 * 而 mappingRules 两端要的都是字段 id —— 蓝图里所有表单的字段 id 此刻都已存在，
 * 是一道纯查表的活。再问一遍模型只会引入新的幻觉，还要多烧一轮 token。
 *
 * 唯一无法在这里定下来的是 sourceSystemId / sourceColumnId / sourceDefinitionId：
 * 它们是导入建出栏目和表单定义之后才存在的自增 ID，所以保留 __targetFormKey
 * 让导入器做第二趟回填。
 */
class RelationsService
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
    ) {}

    /**
     * @throws StageConflictException
     */
    public function resolve(AiGenSession $session, ?int $userId = null): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Relations);

        // 虽然不调模型，也走一遍 begin/complete：状态机统一，还能挡住重复点击
        $session = $this->sessions->beginGeneration($session, Stage::Relations);

        $current = $this->blueprints->latest($session);
        $validation = new ValidationResult;

        $forms = $current->forms();
        $relations = [];

        foreach ($current->formColumns() as $column) {
            $columnKey = (string) ($column['key'] ?? '');
            $fields = $current->fields($columnKey);

            if ($fields === []) {
                continue;
            }

            $changed = false;

            foreach ($fields as $index => $field) {
                if (($field['type'] ?? '') !== 'select_data') {
                    continue;
                }

                $outcome = $this->resolveField($current, $columnKey, $field, $index, $validation);

                $fields[$index] = $outcome['field'];
                $changed = true;

                if ($outcome['relation'] !== null) {
                    $relations[] = $outcome['relation'];
                }
            }

            if ($changed) {
                $forms[$columnKey]['fieldSchema'] = array_values($fields);
            }
        }

        $blueprint = $current
            ->with('forms', $forms)
            ->with('relations', $relations)
            ->with('relation_notes', $validation->toArray()['issues']);

        return $this->sessions->completeGeneration($session, Stage::Relations, $blueprint, $userId ?? $session->user_id);
    }

    /**
     * @return array{field: array, relation: array|null}
     */
    private function resolveField(
        Blueprint $blueprint,
        string $columnKey,
        array $field,
        int $index,
        ValidationResult $validation,
    ): array {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $path = 'forms.'.$columnKey.'.fieldSchema.'.$index;
        $label = (string) ($field['label'] ?? $field['code'] ?? '');

        $wanted = (string) ($settings['__targetFormKey'] ?? '');
        $targetKey = $this->matchTargetColumn($blueprint, $wanted, $label);

        if ($targetKey === null && OutlinePhase::later($blueprint) !== []) {
            // 分期的系统：那张表留到以后再加。改成文字框照样能录，留着关联就是指向一张没有的表
            $changes = [];
            $validation->add(ValidationIssue::warning(
                'relation.postponed',
                "字段「{$label}」要关联的表单这一期没有建，先按文字填写；以后加上那张表单，再说一声把它改成关联即可。",
                $path,
            ));

            return ['field' => FieldMutator::apply($field, ['type' => 'input_text'], $changes), 'relation' => null];
        }

        if ($targetKey === null) {
            $validation->add(ValidationIssue::warning(
                'relation.unresolved',
                "关联字段「{$label}」找不到目标表单".($wanted !== '' ? "（{$wanted}）" : '').'，导入后需要手工选择数据源。',
                $path,
            ));

            unset($settings['__targetFormKey'], $settings['__mappingRules']);
            $field['specialSettings'] = $settings;

            return ['field' => $field, 'relation' => null];
        }

        $targetColumn = $blueprint->findColumn($targetKey);
        $targetFields = $blueprint->fields($targetKey);

        // 目标表单还没生成字段：关联留着但内容无从解析
        if ($targetFields === []) {
            $validation->add(ValidationIssue::warning(
                'relation.target_empty',
                "关联字段「{$label}」指向的表单「".($targetColumn['name'] ?? $targetKey).'」还没有字段，关联内容留空。',
                $path,
            ));
        }

        $settings['__targetFormKey'] = $targetKey;
        $settings['sourceFormName'] = (string) ($targetColumn['name'] ?? $targetKey);

        $settings['selectedDisplayFields'] = $this->resolveDisplayFields(
            $settings['selectedDisplayFields'] ?? [],
            $targetFields,
        );
        $settings['displayFieldsText'] = implode("\n", $settings['selectedDisplayFields']);

        // 中间态只有字段刚生成时才有。改动之后重跑到这里时它早就删了，这时要留住已有的规则：
        // 按空的重算会把「选了设备自动带出名称」全部清掉，自检还看不出来
        $mapping = array_key_exists('__mappingRules', $settings)
            ? $this->resolveMappingRules(
                $settings['__mappingRules'],
                $targetFields,
                $blueprint->fields($columnKey),
                $label,
                $path,
                $validation,
            )
            : $this->keepMappingRules($settings['mappingRules'] ?? [], $targetFields, $blueprint->fields($columnKey));

        $settings['mappingRules'] = $mapping;
        // 配过映射才算「已配置」，前端据此决定要不要提示用户去补
        $settings['processConfigured'] = $mapping !== [];

        unset($settings['__mappingRules']);
        $field['specialSettings'] = $settings;

        return [
            'field' => $field,
            'relation' => [
                'from_form_key' => $columnKey,
                'from_field_code' => (string) ($field['code'] ?? ''),
                'from_field_id' => (string) ($field['id'] ?? ''),
                'to_form_key' => $targetKey,
                'display_fields' => $settings['selectedDisplayFields'],
                'mapping_count' => count($mapping),
            ],
        ];
    }

    private function matchSharedForm(Blueprint $blueprint, string $wanted): ?string
    {
        $needle = $this->fold($wanted);
        $shared = $blueprint->get('shared_forms');

        foreach ($needle !== '' && is_array($shared) ? $shared : [] as $form) {
            $key = (string) ($form['key'] ?? '');
            $aliases = array_map(fn ($alias): string => $this->fold((string) $alias), (array) ($form['aliases'] ?? []));

            if (in_array($needle, $aliases, true) && $blueprint->isFormColumn($key)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * 目标表单匹配：先认 key，再认名字。
     *
     * 模型写错 key 的情况不少（写成模块 key、写成中文名、少个前缀），但它写的
     * 名字通常是对的，所以退化到按名字匹配比直接放弃有用得多。
     */
    private function matchTargetColumn(Blueprint $blueprint, string $wanted, string $fieldLabel): ?string
    {
        $formColumns = $blueprint->formColumns();

        if ($formColumns === []) {
            return null;
        }

        if ($wanted !== '') {
            foreach ($formColumns as $column) {
                if ((string) ($column['key'] ?? '') === $wanted) {
                    return $wanted;
                }
            }

            // 少写/多写 frm_ 前缀
            $alternatives = [
                'frm_'.$wanted,
                (string) preg_replace('/^frm_/', '', $wanted),
            ];

            foreach ($formColumns as $column) {
                if (in_array((string) ($column['key'] ?? ''), $alternatives, true)) {
                    return (string) $column['key'];
                }
            }

            // 写成了名字或模块 key
            $needle = $this->fold($wanted);

            foreach ($formColumns as $column) {
                if ($this->fold((string) ($column['name'] ?? '')) === $needle
                    || $this->fold((string) ($column['module'] ?? '')) === $needle) {
                    return (string) $column['key'];
                }
            }
        }

        // 几位专家合做时，同一张资料表被合并过：按被并掉的那张的名字或 key 找到留下来的那张
        $byAlias = $this->matchSharedForm($blueprint, $wanted);

        if ($byAlias !== null) {
            return $byAlias;
        }

        // 最后一招：字段名里包含某张表单的名字，例如「关联客户档案」→ 客户档案
        $labelFolded = $this->fold($fieldLabel);

        if ($labelFolded !== '') {
            $best = null;
            $bestLength = 0;

            foreach ($formColumns as $column) {
                $name = $this->fold((string) ($column['name'] ?? ''));

                if ($name !== '' && mb_strlen($name) > $bestLength && str_contains($labelFolded, $name)) {
                    $best = (string) $column['key'];
                    $bestLength = mb_strlen($name);
                }
            }

            return $best;
        }

        return null;
    }

    /**
     * 选择弹窗里展示的列。设计器按「字段 label」匹配，所以这里要落成目标表单
     * 真实存在的 label；对不上的丢掉，全丢光就取目标表单前两个可录入字段。
     *
     * @param  array<int, array>  $targetFields
     * @return array<int, string>
     */
    private function resolveDisplayFields(mixed $wanted, array $targetFields): array
    {
        $available = [];

        foreach ($targetFields as $field) {
            // 子表单子字段不能当展示列
            if (($field['parentId'] ?? null) !== null) {
                continue;
            }

            if (! FieldTypeVocabulary::isDataBearing((string) ($field['type'] ?? ''))) {
                continue;
            }

            $available[$this->fold((string) ($field['label'] ?? ''))] = (string) ($field['label'] ?? '');
        }

        $resolved = [];

        foreach (is_array($wanted) ? $wanted : [] as $candidate) {
            $folded = $this->fold((string) $candidate);

            if (isset($available[$folded]) && ! in_array($available[$folded], $resolved, true)) {
                $resolved[] = $available[$folded];
            }
        }

        if ($resolved === []) {
            $resolved = array_slice(array_values($available), 0, 2);
        }

        return $resolved;
    }

    /**
     * 把语义映射翻译成设计器的 mappingRules。
     *
     * sourceFieldId 是目标表单里的字段 id，targetFieldId 是本表单里的字段 id ——
     * 两端都是 id 而不是 code，这是最容易写错的地方。
     *
     * @param  array<int, array>  $targetFields
     * @param  array<int, array>  $ownFields
     * @return array<int, array>
     */
    private function resolveMappingRules(
        mixed $wanted,
        array $targetFields,
        array $ownFields,
        string $fieldLabel,
        string $path,
        ValidationResult $validation,
    ): array {
        if (! is_array($wanted) || $wanted === []) {
            return [];
        }

        $targetIndex = $this->indexFields($targetFields);
        $ownIndex = $this->indexFields($ownFields);

        $rules = [];
        $seen = [];

        foreach ($wanted as $i => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $source = $this->lookupField($targetIndex, (string) ($rule['from'] ?? ''));
            $target = $this->lookupField($ownIndex, (string) ($rule['to'] ?? ''));

            // F4（HK4 N5）：模型常按本表的字段编码去写对方表单的字段（equipment_no ↔ 对方叫 gauge_no / 计量编号），
            // 先按本表那个字段的名字、再按相近的名字（同类型、主表字段、唯一最像）在对方表单里找；找到就纠正并记一笔
            // 本表这一项已经有别的规则在带了，就不替模型猜（那条多半是写错的重复规则），照旧报出来
            if ($source === null && $target !== null && ! isset($seen[$target['id']])) {
                $source = $this->closestField($targetFields, $target, (string) ($rule['from'] ?? ''));
                if ($source !== null) {
                    $validation->add(ValidationIssue::info(
                        'relation.mapping_corrected',
                        "关联字段「{$fieldLabel}」的回填规则：对方表单没有「".($rule['from'] ?? '')."」，按名字对上「{$source['label']}」带到「{$target['label']}」。",
                        $path,
                    ));
                }
            } elseif ($target === null && $source !== null) {
                $target = $this->closestField($ownFields, $source, (string) ($rule['to'] ?? ''));
            }

            if ($source === null || $target === null) {
                $missing = $source === null ? (string) ($rule['from'] ?? '') : (string) ($rule['to'] ?? '');
                $into = $target !== null ? $target['label'] : $missing;

                // 不静默丢：记成「带不出」，自检（RelationRules）会汇总成一条提醒给客户看
                $validation->add(ValidationIssue::warning(
                    'relation.mapping_unresolved',
                    $source === null
                        ? "关联字段「{$fieldLabel}」选了以后带不出「{$into}」：对方表单没有对应的字段（「{$missing}」），这一项要手填，或在设计器里补上带出规则。"
                        : "关联字段「{$fieldLabel}」的回填规则要带到本表的「{$missing}」，本表没有这个字段，已忽略该条。",
                    $path,
                ));

                continue;
            }

            // 同一个目标字段被填两次，后写的会盖掉前面的，留第一条就好
            if (isset($seen[$target['id']])) {
                continue;
            }

            $seen[$target['id']] = true;

            $rules[] = [
                'id' => 'map_'.($i + 1).'_'.substr(md5($source['id'].$target['id']), 0, 6),
                'sourceFieldId' => $source['id'],
                'sourceDisplayPath' => $source['label'],
                'sourceType' => $source['type'],
                'targetFieldId' => $target['id'],
                'targetFieldLabel' => $target['label'],
            ];
        }

        return $rules;
    }

    /**
     * 在 $fields 里找和 $like 意思一样的字段（F4 HK4 N5）：
     *   1. 名字（忽略标点）一样，或和 $hint 一样；
     *   2. 同一类数据（数字对数字、日期对日期、文字对文字）的主表字段里，名字两字片段重合最多、且唯一最多的那个；
     *      括号里的单位不一样（「校准周期（月）」对「校准周期（天）」）不算，宁可报出来让人手填。
     *
     * @param  array<int, array>  $fields
     * @param  array{id: string, label: string, type: string}  $like
     * @return array{id: string, label: string, type: string}|null
     */
    private function closestField(array $fields, array $like, string $hint): ?array
    {
        $family = self::family($like['type']);
        $wantLabel = $this->fold($like['label']);
        $wantHint = $this->fold($hint);
        $unit = self::unit($like['label']);
        $best = null;
        $bestScore = 0.0;
        $tie = false;

        foreach ($fields as $field) {
            if (($field['parentId'] ?? null) !== null || (string) ($field['id'] ?? '') === '') {
                continue;
            }
            $entry = ['id' => (string) $field['id'], 'label' => (string) ($field['label'] ?? ''), 'type' => (string) ($field['type'] ?? '')];
            if (self::family($entry['type']) !== $family || $family === '') {
                continue;
            }
            if (self::unit($entry['label']) !== $unit) {
                continue;
            }
            $label = $this->fold($entry['label']);
            if ($label === $wantLabel || ($wantHint !== '' && $label === $wantHint)) {
                return $entry;
            }
            $score = $this->likeness($wantLabel, $label);
            if ($score > $bestScore) {
                [$best, $bestScore, $tie] = [$entry, $score, false];
            } elseif ($score > 0 && abs($score - $bestScore) < 1e-9) {
                $tie = true;
            }
        }

        return $best !== null && ! $tie && $bestScore >= 0.2 ? $best : null;
    }

    /** 名字两字片段的重合度（交集 / 并集）；「设备」「本次」「上次」这类修饰词不算 */
    private function likeness(string $a, string $b): float
    {
        $pa = self::pieces($a);
        $pb = self::pieces($b);
        if ($pa === [] || $pb === []) {
            return 0.0;
        }
        $common = count(array_intersect($pa, $pb));

        return $common === 0 ? 0.0 : $common / count(array_unique(array_merge($pa, $pb)));
    }

    /** @return list<string> */
    private static function pieces(string $folded): array
    {
        $folded = (string) preg_replace('/^(?:设备|仪器|本次|当前|所属|关联|对应)/u', '', $folded);
        $out = [];
        for ($i = 0; $i < mb_strlen($folded) - 1; $i++) {
            $out[] = mb_substr($folded, $i, 2);
        }

        return array_values(array_unique($out));
    }

    private static function family(string $type): string
    {
        return match (true) {
            in_array($type, ['number', 'money', 'amount', 'percent', 'rate'], true) => 'number',
            in_array($type, ['date_time', 'date', 'datetime', 'time'], true) => 'date',
            in_array($type, ['input_text', 'textarea', 'select', 'radio', 'serial_number', 'rich_text'], true) => 'text',
            in_array($type, ['member_picker', 'member'], true) => 'member',
            in_array($type, ['department_picker', 'department'], true) => 'department',
            default => '',
        };
    }

    /** 名字里括号中的单位（天 / 月 / % …），没有就是空串 */
    private static function unit(string $label): string
    {
        return preg_match('/[（(]([^（）()]{1,8})[）)]\s*$/u', $label, $m) === 1 ? mb_strtolower(trim($m[1])) : '';
    }

    /**
     * 重跑时留住已有的带出规则，只去掉两端字段已经不在的。
     * 那张表单重新生成过的话字段 id 会变，按名字能对上就换成新的。
     *
     * @param  array<int, array>  $targetFields
     * @param  array<int, array>  $ownFields
     * @return array<int, array>
     */
    private function keepMappingRules(mixed $existing, array $targetFields, array $ownFields): array
    {
        $sources = array_column($targetFields, null, 'id');
        $targets = array_column($ownFields, null, 'id');
        $sourceIndex = $this->indexFields($targetFields);
        $targetIndex = $this->indexFields($ownFields);
        $kept = [];

        foreach (is_array($existing) ? $existing : [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $source = $this->sameField($sources, $sourceIndex, $rule['sourceFieldId'] ?? '', $rule['sourceDisplayPath'] ?? '');
            $target = $this->sameField($targets, $targetIndex, $rule['targetFieldId'] ?? '', $rule['targetFieldLabel'] ?? '');

            if ($source === null || $target === null) {
                continue;
            }

            if ($source['id'] === ($rule['sourceFieldId'] ?? null) && $target['id'] === ($rule['targetFieldId'] ?? null)) {
                // 源头改过类型（复测 N1：店名改成从门店档案选），规则里记的类型跟着换，平台按它取值
                if (array_key_exists('sourceType', $rule) && (string) ($source['type'] ?? '') !== '') {
                    $rule['sourceType'] = (string) $source['type'];
                }
                $kept[] = $rule;

                continue;
            }

            $kept[] = [
                'sourceFieldId' => (string) $source['id'],
                'sourceDisplayPath' => (string) ($source['label'] ?? ''),
                'sourceType' => (string) ($source['type'] ?? ''),
                'targetFieldId' => (string) $target['id'],
                'targetFieldLabel' => (string) ($target['label'] ?? ''),
            ] + $rule;
        }

        return $kept;
    }

    /**
     * 编号和名字都对得上才算原来那个字段。编号是按顺序排的，表单重做后同一个编号可能已经是别的字段，
     * 所以名字不同时先按名字找；名字也找不到，才当成字段改过名，按编号认。
     *
     * @param  array<string, array>  $byId
     * @param  array<string, array{id: string, label: string, type: string}>  $index
     */
    private function sameField(array $byId, array $index, mixed $id, mixed $label): ?array
    {
        $found = $byId[(string) $id] ?? null;

        if ($found !== null && $this->fold((string) ($found['label'] ?? '')) === $this->fold((string) $label)) {
            return $found;
        }

        return $this->lookupField($index, (string) $label) ?? $found;
    }

    /**
     * @param  array<int, array>  $fields
     * @return array<string, array{id: string, label: string, type: string}>
     */
    private function indexFields(array $fields): array
    {
        $index = [];

        foreach ($fields as $field) {
            $entry = [
                'id' => (string) ($field['id'] ?? ''),
                'label' => (string) ($field['label'] ?? ''),
                'type' => (string) ($field['type'] ?? ''),
            ];

            if ($entry['id'] === '') {
                continue;
            }

            // code 和 label 都能查到同一个字段：模型写映射时两种都可能用
            foreach ([$field['code'] ?? '', $field['label'] ?? ''] as $alias) {
                $folded = $this->fold((string) $alias);

                if ($folded !== '' && ! isset($index[$folded])) {
                    $index[$folded] = $entry;
                }
            }
        }

        return $index;
    }

    /**
     * @param  array<string, array{id: string, label: string, type: string}>  $index
     * @return array{id: string, label: string, type: string}|null
     */
    private function lookupField(array $index, string $needle): ?array
    {
        $folded = $this->fold($needle);

        return $folded === '' ? null : ($index[$folded] ?? null);
    }

    /** 忽略大小写、空白、下划线和常见标点后比较 */
    private function fold(string $value): string
    {
        $folded = mb_strtolower(trim($value));

        return (string) preg_replace('/[\s_\-\x{3000}（）()、,，.。]+/u', '', $folded);
    }
}
