<?php

namespace App\Domain\Requirements;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 对话修改里的硬要求：一轮修改（或一份方案）一个实例。
 *
 * 顺序：换掉 options_from → 试应用模型的操作 → 核对结果 → 第一次不合格带着具体错误打回 → 还不合格就补几条操作改对 → 在回复里说清楚。
 * 补的也是 ModifyOps 词汇里的操作，走同一个 BlueprintPatcher，所以版本、撤回、「改了什么」的展示都不用另写。
 */
final class ModifyRequirements
{
    private bool $redone = false;

    /** @var list<array<string, mixed>> */
    public array $results = [];

    /**
     * @param  bool  $canRedo  后面还有没有模型可以重做；「同意方案」时没有，直接由程序改对
     */
    public function __construct(public readonly array $set, private readonly bool $canRedo = true) {}

    /** 第一次不合格才打回。返回 true 表示这次应当把错误交给模型 */
    public function shouldRedo(): bool
    {
        if (! $this->canRedo || $this->redone) {
            return false;
        }

        return $this->redone = true;
    }

    /**
     * 把操作里的 options_from 换成真实选项；选项太多要关联基础资料表的，在前面补一条建表操作。
     *
     * @param  array<int, mixed>  $ops
     * @return array{ops: list<array<string, mixed>>, errors: list<string>}
     */
    public function resolve(Blueprint $blueprint, array $ops): array
    {
        $enforcer = $this->enforcer($blueprint);
        $errors = [];
        $out = [];
        $added = [];

        foreach ($ops as $op) {
            if (! is_array($op)) {
                continue;
            }

            foreach (array_keys($op) as $k) {
                if (is_string($k) && str_starts_with($k, '__')) {
                    unset($op[$k]);
                }
            }

            $bases = [];
            $formKey = is_scalar($op['formKey'] ?? null) ? (string) $op['formKey'] : '';

            if (is_array($op['set'] ?? null)) {
                $label = null;

                foreach ($blueprint->fields($formKey) as $f) {
                    if ((string) ($f['id'] ?? '') === (string) (is_scalar($op['fieldId'] ?? null) ? $op['fieldId'] : '')) {
                        $label = (string) ($f['label'] ?? '');

                        // 只说了选项来源、原来又不是选择控件：补上「下拉」，不然选项没处放
                        if ((isset($op['set']['options_from']) || isset($op['set']['optionsFrom'])) && ! isset($op['set']['type']) && ! FieldTypeVocabulary::supportsOptions((string) ($f['type'] ?? ''))) {
                            $op['set']['type'] = 'select';
                        }
                    }
                }
                $op['set'] = $enforcer->resolveNode($op['set'], $errors, $bases, $formKey, $label);
            }
            if (is_array($op['field'] ?? null)) {
                $op['field'] = $enforcer->resolveNode($op['field'], $errors, $bases, $formKey);
            }
            if (is_array($op['fields'] ?? null)) {
                $op['fields'] = array_map(fn ($f) => is_array($f) ? $enforcer->resolveNode($f, $errors, $bases) : $f, $op['fields']);
            }

            foreach ($bases as $key => $base) {
                if (! isset($added[$key])) {
                    $added[$key] = true;
                    $out[] = self::baseOp($blueprint, $base, $formKey);
                }
            }
            $out[] = $op;
        }

        return ['ops' => $out, 'errors' => $errors];
    }

    /**
     * 核对改完之后的蓝图。
     *
     * @param  list<string>  $touched  这次动过字段的表单
     * @param  list<string>  $added  这次新建、字段还没生成的表单（它们的要求留给字段阶段核对）
     * @param  array<string, mixed>  $selection
     * @return array{errors: list<string>, ops: list<array<string, mixed>>, lines: list<string>, missing: list<string>}
     */
    public function verify(Blueprint $after, array $touched, array $added, array $selection): array
    {
        $enforcer = $this->enforcer($after);
        $out = ['errors' => [], 'ops' => [], 'lines' => [], 'missing' => []];
        $this->results = [];
        $bases = [];

        foreach ($this->set['items'] as $item) {
            $targets = $this->targets($item, $after, $touched, $selection);

            if ($targets === null) {
                // 字段不存在。新建的表单还没生成字段，留给字段阶段；其余只在用户明说「加」时才补
                if ($added !== [] || ! $this->hasGeneratedForms($after)) {
                    continue;
                }
                $this->addMissing($item, $after, $selection, $enforcer, $bases, $out);

                continue;
            }

            if (is_string($targets)) {
                $out['missing'][] = $targets;

                continue;
            }

            foreach ($targets as [$key, $i]) {
                $field = $after->fields($key)[$i];
                $verdict = $enforcer->judge($item, $field, $key);
                $formName = (string) ($after->findColumn($key)['name'] ?? $key);
                $out['errors'] = [...$out['errors'], ...array_map(static fn (string $e): string => $e.'（formKey='.$key.'，fieldId='.$field['id'].'）', $verdict['errors'])];

                if ($verdict['base'] !== null && ! isset($bases[$verdict['base']['key']])) {
                    $bases[$verdict['base']['key']] = true;
                    $out['ops'][] = self::baseOp($after, $verdict['base'], $key);
                }
                if ($verdict['set'] !== []) {
                    $out['ops'][] = ['op' => 'update_field', 'formKey' => $key, 'fieldId' => (string) $field['id'], 'set' => $verdict['set']];
                }
                if ($verdict['line'] !== '') {
                    $out['lines'][] = '「'.$formName.'」的'.$verdict['line'];
                }
                $out['missing'] = [...$out['missing'], ...$verdict['missing']];
                $this->results[] = ['form' => $formName, 'field' => (string) $field['label'], 'line' => $verdict['line'], 'missing' => $verdict['missing'], 'fixed' => $verdict['set'] !== [], 'quote' => $item['quote']];
            }
        }

        $this->floating($after, $touched, $out);
        $out['lines'] = array_values(array_unique($out['lines']));
        $out['missing'] = array_values(array_unique($out['missing']));

        return $out;
    }

    /** 这一轮有没有说得足够清楚、系统里也对得上字段的要求（模型这时还反问，就该打回） */
    public function isClear(Blueprint $blueprint, array $selection): bool
    {
        foreach ($this->set['items'] as $item) {
            if (is_array($this->targets($item, $blueprint, [], $selection))) {
                return true;
            }
        }

        return false;
    }

    /** 接在 AI 回复后面的说明 */
    public static function appendTo(string $reply, array $verified): string
    {
        $parts = [];

        if ($verified['lines'] !== []) {
            $parts[] = count($verified['lines']) === 1 ? $verified['lines'][0].'。' : "- ".implode("\n- ", array_slice($verified['lines'], 0, 12));
        }
        if ($verified['missing'] !== []) {
            $parts[] = (count($verified['missing']) === 1 ? '' : "还差这些：\n- ").implode("\n- ", array_slice($verified['missing'], 0, 6));
        }

        return $parts === [] ? $reply : trim($reply)."\n\n".implode("\n\n", $parts);
    }

    // ---------- 内部 ----------

    private function enforcer(Blueprint $blueprint): RequirementEnforcer
    {
        return new RequirementEnforcer($this->set['tables'], FieldsStageRequirements::formsOf($blueprint));
    }

    /**
     * 一条要求指的是哪些字段。
     *
     * @return list<array{0: string, 1: int}>|string|null  string = 说不清是哪一个（给用户的话），null = 没有这个字段
     */
    private function targets(array $item, Blueprint $blueprint, array $touched, array $selection): array|string|null
    {
        $found = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $blueprint->fields($key);

            foreach (RequirementEnforcer::match($item, $fields) as $i) {
                $found[] = [$key, $i, Names::score($item['field'], (string) $fields[$i]['label']), (string) ($column['name'] ?? $key), (string) $fields[$i]['label']];
            }
        }

        $narrow = static function (array $found, callable $keep): array {
            $kept = array_values(array_filter($found, $keep));

            return $kept !== [] ? $kept : $found;
        };
        $strip = static fn (array $found): array => array_map(static fn (array $f): array => [$f[0], $f[1]], $found);

        // 用户点名的表单 / 圈中的表单是硬条件：那里没有就是没有，不能跑到别的表里去改
        if ($item['form'] !== null) {
            $named = array_filter($blueprint->formColumns(), static fn (array $c): bool => RequirementEnforcer::formMatches($item, (string) ($c['name'] ?? '')));

            if ($named !== []) {
                $keys = array_column($named, 'key');
                $found = array_values(array_filter($found, static fn (array $f): bool => in_array($f[0], $keys, true)));
            }
        }

        $scope = self::scopeKeys($blueprint, $selection);

        if ($scope !== []) {
            $found = array_values(array_filter($found, static fn (array $f): bool => in_array($f[0], $scope, true)));
        }
        if ($found === []) {
            return null;
        }

        $selectedIds = ($selection['kind'] ?? '') === 'field' ? array_map('strval', array_filter((array) ($selection['ids'] ?? []), 'is_scalar')) : [];

        if ($selectedIds !== []) {
            $found = $narrow($found, static fn (array $f): bool => in_array((string) $blueprint->fields($f[0])[$f[1]]['id'], $selectedIds, true));
        }

        $best = max(array_column($found, 2));
        $found = $narrow($found, static fn (array $f): bool => $f[2] === $best);

        if (count($found) === 1) {
            return $strip($found);
        }

        // 好几张表都有：模型动了哪张就核对哪张
        $hit = array_values(array_filter($found, static fn (array $f): bool => in_array($f[0], $touched, true)));

        if ($hit !== []) {
            return $strip($hit);
        }

        return '「'.$item['field'].'」在这些地方都有：'.implode('、', array_slice(array_map(static fn (array $f): string => '「'.$f[3].'」的「'.$f[4].'」', $found), 0, 6)).'。告诉我改哪一个。';
    }

    /** @return list<string> 选区覆盖的表单 */
    private static function scopeKeys(Blueprint $blueprint, array $selection): array
    {
        $formKey = is_scalar($selection['formKey'] ?? null) ? (string) $selection['formKey'] : '';

        if ($formKey !== '') {
            return [$formKey];
        }
        if (($selection['kind'] ?? '') !== 'column') {
            return [];
        }

        $ids = array_map('strval', array_filter((array) ($selection['ids'] ?? []), 'is_scalar'));

        return array_values(array_map(
            static fn (array $c): string => (string) $c['key'],
            array_filter($blueprint->formColumns(), static fn (array $c): bool => in_array((string) $c['key'], $ids, true) || in_array((string) ($c['parent_key'] ?? ''), $ids, true)),
        ));
    }

    private function hasGeneratedForms(Blueprint $blueprint): bool
    {
        foreach ($blueprint->formColumns() as $c) {
            if ($blueprint->fields((string) $c['key']) !== []) {
                return true;
            }
        }

        return false;
    }

    private function addMissing(array $item, Blueprint $after, array $selection, RequirementEnforcer $enforcer, array &$bases, array &$out): void
    {
        if ($item['control'] === null && $item['source'] === null && $item['options'] === []) {
            return;
        }

        $forms = array_values(array_filter($after->formColumns(), static fn (array $c): bool => $after->fields((string) $c['key']) !== []));
        $named = array_values(array_filter($forms, static fn (array $c): bool => RequirementEnforcer::formMatches($item, (string) ($c['name'] ?? ''))));
        $scope = self::scopeKeys($after, $selection);
        $form = match (true) {
            count($named) === 1 => $named[0],
            count($scope) === 1 && $after->fields($scope[0]) !== [] => $after->findColumn($scope[0]),
            count($forms) === 1 => $forms[0],
            default => null,
        };
        $wantsNew = preg_match('/加|新增|增加|添加|新建|补/u', $item['quote']) === 1;

        if ($form === null || ! $wantsNew) {
            $out['missing'][] = '没有找到叫「'.$item['field'].'」的字段'.($form === null ? '，告诉我在哪张表里，或者要不要新加一个。' : '，要不要在「'.$form['name'].'」里新加一个？');

            return;
        }

        $key = (string) $form['key'];
        $spec = $enforcer->spec($item, $key);

        if ($spec === null) {
            return;
        }

        $base = $spec['__base'];
        unset($spec['__base']);

        if ($base !== null && ! isset($bases[$base['key']])) {
            $bases[$base['key']] = true;
            $out['ops'][] = self::baseOp($after, $base, $key);
        }

        $out['errors'][] = '用户要求在「'.$form['name'].'」（formKey='.$key.'）里加字段「'.$item['field'].'」'.($item['control'] !== null ? '，'.RequirementService::controlText($item['control']) : '').'，操作里没有。';
        $out['ops'][] = ['op' => 'add_field', 'formKey' => $key, 'field' => $spec];
        $verdict = $enforcer->judge($item, ['label' => $spec['label'], 'type' => $spec['type'], 'parentId' => null, 'specialSettings' => []], $key);
        $out['lines'][] = '「'.$form['name'].'」新加的'.$verdict['line'];
        $out['missing'] = [...$out['missing'], ...$verdict['missing']];
        $this->results[] = ['form' => (string) $form['name'], 'field' => $spec['label'], 'line' => $verdict['line'], 'missing' => $verdict['missing'], 'fixed' => true, 'quote' => $item['quote']];
    }

    /** 没说是哪个字段的「做个下拉，选项用附件里的」：看模型有没有真的用上附件 */
    private function floating(Blueprint $after, array $touched, array &$out): void
    {
        foreach ($this->set['floating'] as $item) {
            if ($item['source'] === null || ($item['control'] !== null && ! RequirementParser::isChoice($item['control'])) || $this->set['items'] !== []) {
                continue;
            }

            $used = [];

            foreach ($touched as $key) {
                foreach ($after->fields($key) as $f) {
                    if (is_array($from = $f['specialSettings']['__optionsFrom'] ?? null)) {
                        $used[] = '「'.($after->findColumn($key)['name'] ?? $key).'」的「'.$f['label'].'」已做成下拉，选项 '.$from['count'].' 个，来自'.AttachmentTables::cite($from);
                    }
                }
            }

            if ($used !== []) {
                $out['lines'] = [...$out['lines'], ...$used];

                continue;
            }

            $columns = AttachmentTables::describeColumns($this->set['tables']);

            if ($touched !== []) {
                $out['errors'][] = '用户要一个选项来自附件的下拉，但你改的字段没有用 options_from。'.($columns !== '' ? '可以引用的列：'.$columns.'。' : '');
            }
            $out['missing'][] = $columns !== ''
                ? '选项还没有从附件里取：我没听出是哪个字段、用哪一列。'.$columns.'。告诉我对应关系就行。'
                : '附件里没有读到表格数据，选项还没取到；请确认已上传，最好是 Excel 或 CSV。';
        }
    }

    private static function baseOp(Blueprint $blueprint, array $base, string $from): array
    {
        return [
            'op' => 'add_form', 'key' => $base['key'], 'name' => $base['name'], 'nodeType' => 'form',
            'parentKey' => FieldsStageRequirements::baseParent($blueprint, $from),
            'purpose' => $base['purpose'], 'fields' => $base['fields'], '__ready' => true,
            'because' => '选项太多，下拉放不下，需要一张基础资料表来选',
        ];
    }
}
