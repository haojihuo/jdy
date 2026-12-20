<?php

namespace App\Domain\Requirements;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldCodeGenerator;
use App\Domain\Generation\Contract\FieldMutator;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\PatchRejectedException;
use App\Domain\Generation\Plan\PlanDiff;

/**
 * 字段阶段（生成新系统）里的硬要求：进提示词 → 换掉 options_from → 核对 → 打回一次 → 程序改对 → 汇总成一句话。
 *
 * 一次字段生成一个实例。每张表单独立核对；同一张表单重做时，上一次的结论整个换掉。
 */
final class FieldsStageRequirements
{
    /** @var array<string, array{name: string, fields: array<int, array>}> */
    private array $forms;

    /** @var array<string, int> 每张表单被打回过几次 */
    private array $tries = [];

    /** @var array<string, array{results: list<array<string, mixed>>, bases: array<string, array>, soft: list<string>, handled: array<int, true>}> */
    private array $done = [];

    public function __construct(private readonly array $set, Blueprint $blueprint)
    {
        $this->forms = self::formsOf($blueprint);
    }

    /** @return array<string, array{name: string, fields: array<int, array>}> */
    public static function formsOf(Blueprint $blueprint): array
    {
        $forms = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key !== '') {
                $forms[$key] = ['name' => (string) ($column['name'] ?? $key), 'fields' => $blueprint->fields($key)];
            }
        }

        return $forms;
    }

    /** 接在字段提示词后面的一段；没有原话、没有附件时是空串 */
    public function prompt(): string
    {
        return implode("\n\n", array_filter([
            RequirementService::words($this->set),
            RequirementService::catalog($this->set, 5000),
            RequirementService::checklist($this->set),
        ]));
    }

    /**
     * 模型交上来的字段：先把 options_from 换成真实选项。
     *
     * @return array{json: array<string, mixed>, errors: list<string>}
     */
    public function resolve(string $key, array $json): array
    {
        $errors = [];
        $bases = [];
        $enforcer = new RequirementEnforcer($this->set['tables'], $this->forms);

        if (is_array($json['fields'] ?? null)) {
            $json['fields'] = array_map(fn ($f) => is_array($f) ? $enforcer->resolveNode($f, $errors, $bases, $key) : $f, $json['fields']);
        }

        $this->done[$key] = ['results' => [], 'bases' => $bases, 'soft' => [], 'handled' => []];

        return ['json' => $json, 'errors' => $errors];
    }

    /**
     * 核对一张表单。第一次控件不对就打回重做，之后由程序直接改对。
     *
     * @param  array{value: mixed, validation: ValidationResult}  $outcome
     * @param  list<string>  $errors  resolve() 里没取到的引用
     * @return array{value: mixed, validation: ValidationResult}
     */
    public function check(string $key, string $formName, array $outcome, array $errors): array
    {
        if (! is_array($outcome['value']) || ! $outcome['validation']->passed()) {
            return $outcome;
        }

        $fields = array_values((array) ($outcome['value']['fieldSchema'] ?? []));
        $enforcer = new RequirementEnforcer($this->set['tables'], $this->forms);
        $fixes = [];
        $adds = [];

        foreach ($this->set['items'] as $n => $item) {
            // 点名了别的表单的要求，不归这张管
            if ($item['form'] !== null && ! RequirementEnforcer::formMatches($item, $formName) && $this->anyFormMatches($item)) {
                continue;
            }

            $hits = RequirementEnforcer::match($item, $fields);

            if ($hits === []) {
                // 只有能确定是这张表单时才要求补字段，否则会给每张表都塞一个「部门」
                if (RequirementEnforcer::formMatches($item, $formName) || count($this->forms) === 1) {
                    $spec = $enforcer->spec($item, $key);

                    if ($spec !== null) {
                        $adds[$n] = $spec;
                        $errors[] = '用户要求这张表单有字段「'.$item['field'].'」（'.($item['control'] !== null ? RequirementService::controlText($item['control']) : '').'），现在没有。';
                    }
                }

                continue;
            }

            foreach ($hits as $i) {
                $verdict = $enforcer->judge($item, $fields[$i], $key);
                $errors = [...$errors, ...$verdict['errors']];
                $fixes[] = [$n, $i, $verdict];
            }
        }

        if ($errors !== [] && ($this->tries[$key] ?? 0) < 1) {
            $this->tries[$key] = ($this->tries[$key] ?? 0) + 1;

            foreach (array_slice($errors, 0, 12) as $message) {
                $outcome['validation']->add(ValidationIssue::error('requirement.unmet', $message, 'forms.'.$key, '按用户的硬要求改这个字段，其它字段不变。'));
            }

            return $outcome;
        }

        $state = &$this->done[$key];
        $state ??= ['results' => [], 'bases' => [], 'soft' => [], 'handled' => []];

        foreach ($fixes as [$n, $i, $verdict]) {
            $state['handled'][$n] = true;
            $before = (string) $fields[$i]['label'];

            try {
                $changes = [];
                $fields[$i] = FieldMutator::apply($fields[$i], $verdict['set'], $changes);
                $fields[$i]['required'] = $verdict['set']['required'] ?? $fields[$i]['required'];
            } catch (PatchRejectedException $e) {
                $verdict['missing'][] = $e->getMessage();
                $verdict['line'] = '';
            }

            if ($verdict['base'] !== null) {
                $state['bases'][$verdict['base']['key']] = $verdict['base'];
            }
            $state['results'][] = ['form' => $formName, 'field' => $before, 'line' => $verdict['line'], 'missing' => $verdict['missing'], 'fixed' => $verdict['set'] !== [], 'quote' => $this->set['items'][$n]['quote']];
        }

        foreach ($adds as $n => $spec) {
            $base = $spec['__base'];
            unset($spec['__base']);
            $fields = [...$fields, ...self::build([$spec], $fields)];
            $state['handled'][$n] = true;
            $at = count($fields) - 1;
            $verdict = $enforcer->judge($this->set['items'][$n], $fields[$at], $key);

            if ($base !== null) {
                $state['bases'][$base['key']] = $base;
            }
            $state['results'][] = ['form' => $formName, 'field' => (string) $fields[$at]['label'], 'line' => $verdict['line'], 'missing' => $verdict['missing'], 'fixed' => true, 'quote' => $this->set['items'][$n]['quote']];
        }

        $fields = $this->soften($fields, $state['soft'], array_column(array_map(static fn (array $f): array => ['i' => $f[1]], $fixes), 'i'));
        unset($state);

        $outcome['value'] = FormDocumentFactory::make((string) ($outcome['value']['formSchema']['title'] ?? $formName), $fields);

        return $outcome;
    }

    /**
     * 收尾：建基础资料表，处理没点名字段的要求，返回新蓝图。
     *
     * @param  list<string>  $targets  这次生成的表单
     */
    public function finish(Blueprint $blueprint, array $targets): Blueprint
    {
        $bases = [];

        foreach ($targets as $key) {
            if ($blueprint->fields($key) !== []) {
                foreach ($this->done[$key]['bases'] ?? [] as $baseKey => $base) {
                    $bases[$baseKey] ??= [$base, $key];
                }
            }
        }

        foreach ($bases as $baseKey => [$base, $from]) {
            $blueprint = self::addBase($blueprint, $base, $from);
        }

        return $this->bindFloating($blueprint, $targets);
    }

    /**
     * 给用户的说明。空串 = 没什么可说。
     */
    public function summary(array $targets): string
    {
        $lines = [];
        $missing = [];
        $soft = [];
        $handled = [];

        foreach ($targets as $key) {
            $state = $this->done[$key] ?? null;

            if ($state === null) {
                continue;
            }
            $handled += $state['handled'];

            foreach ($state['results'] as $r) {
                if ($r['line'] !== '') {
                    $lines[$r['form'].'|'.$r['line']] = '「'.$r['form'].'」的'.$r['line'];
                }
                foreach ($r['missing'] as $m) {
                    $missing[$m] = '「'.$r['form'].'」：'.$m;
                }
            }
            $soft = [...$soft, ...$state['soft']];
        }

        foreach ($this->set['items'] as $n => $item) {
            if (! isset($handled[$n]) && ($item['control'] !== null || $item['source'] !== null || $item['options'] !== [])
                && ! $this->existsElsewhere($item, $targets) && ! $this->namedOtherwise($item) && ! self::notAField($item)) {
                $missing['x'.$n] = '你提到的「'.$item['field'].'」在这些表单里没有对上字段，告诉我加在哪张表里，我来补。';
            }
        }
        foreach ($this->floatingMissing as $m) {
            $missing[$m] = $m;
        }

        $out = [];

        if ($lines !== [] || $this->floatingLines !== []) {
            $all = [...array_values($lines), ...$this->floatingLines];
            $out[] = "按你的要求逐条核对过了：\n- ".implode("\n- ", array_slice($all, 0, 12)).(count($all) > 12 ? "\n- 另外 ".(count($all) - 12).' 条也已核对' : '');
        }
        if ($soft !== []) {
            $out[] = '另外按附件里的数据调整了控件：'.implode('；', array_slice(array_values(array_unique($soft)), 0, 8)).'。';
        }
        if ($missing !== []) {
            $out[] = "还差这些，需要你补充：\n- ".implode("\n- ", array_slice(array_values($missing), 0, 8));
        }

        return implode("\n\n", $out);
    }

    /** @return list<array<string, mixed>> */
    public function results(): array
    {
        return array_merge([], ...array_values(array_map(static fn (array $s): array => $s['results'], $this->done)));
    }

    // ---------- 没点名字段的要求 ----------

    /** @var list<string> */
    private array $floatingLines = [];

    /** @var list<string> */
    private array $floatingMissing = [];

    /**
     * 「做个下拉，选项用附件里的」：没说哪个字段。已经有字段用上了附件里的列就算做到；
     * 没有的话，找一个字段名和附件列名对得上的文本框改成下拉；还是没有就如实说。
     */
    private function bindFloating(Blueprint $blueprint, array $targets): Blueprint
    {
        foreach ($this->set['floating'] as $item) {
            if ($item['source'] === null || (! RequirementParser::isChoice($item['control']) && $item['control'] !== null)) {
                continue;
            }

            $used = [];
            $candidate = null;

            foreach ($targets as $key) {
                foreach ($blueprint->fields($key) as $i => $field) {
                    $from = $field['specialSettings']['__optionsFrom'] ?? null;

                    if (is_array($from)) {
                        $used[] = '「'.($this->forms[$key]['name'] ?? $key).'」的「'.$field['label'].'」已做成下拉，选项 '.$from['count'].' 个，来自'.AttachmentTables::cite($from);
                    } elseif ($candidate === null && ($field['type'] ?? '') === 'input_text') {
                        $column = ($item['source']['column'] ?? null) ?? (string) $field['label'];
                        $hit = Names::score($column, (string) $field['label']) >= 1
                            ? AttachmentTables::resolve($this->set['tables'], ['column' => $column]) : null;

                        if ($hit !== null && ! TypeGuess::isPersonal($hit['type_guess'])) {
                            $candidate = [$key, $i, $hit];
                        }
                    }
                }
            }

            if ($used !== []) {
                $this->floatingLines = array_values(array_unique([...$this->floatingLines, ...array_slice($used, 0, 5)]));

                continue;
            }

            if ($candidate === null) {
                $columns = AttachmentTables::describeColumns($this->set['tables']);
                $this->floatingMissing[] = '你要的「'.mb_substr($item['quote'], 0, 40).'」，我没听出是哪个字段。'
                    .($columns !== '' ? $columns.'。告诉我哪个字段用哪一列，我马上改。' : '而且附件里没有读到表格数据，请确认已上传，最好是 Excel 或 CSV。');

                continue;
            }

            [$key, $i, $hit] = $candidate;
            $fields = $blueprint->fields($key);
            $enforcer = new RequirementEnforcer($this->set['tables'], self::formsOf($blueprint));
            $named = ['field' => $fields[$i]['label'], 'control' => $item['control'] ?? 'select', 'source' => ['file' => null, 'sheet' => null, 'column' => $hit['column'], 'weak' => false]] + $item;
            $verdict = $enforcer->judge($named, $fields[$i], $key);

            try {
                $changes = [];
                $fields[$i] = FieldMutator::apply($fields[$i], $verdict['set'], $changes);
            } catch (PatchRejectedException) {
                continue;
            }

            $blueprint = self::putFields($blueprint, $key, $fields);

            if ($verdict['base'] !== null) {
                $blueprint = self::addBase($blueprint, $verdict['base'], $key);
            }
            $this->floatingLines[] = '「'.($this->forms[$key]['name'] ?? $key).'」的'.$verdict['line'];
        }

        return $blueprint;
    }

    // ---------- 用户没明说时的默认 ----------

    /**
     * 契约第 3 节第 4 条：字段名和附件列名一样、模型却给了文本框或占位 / 残缺选项的，按列里的数据改对。
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @param  list<string>  $notes
     * @param  list<int>  $claimed  用户已经明说过的字段，不碰
     */
    private function soften(array $fields, array &$notes, array $claimed): array
    {
        foreach ($fields as $i => $field) {
            $type = (string) ($field['type'] ?? '');

            if (in_array($i, $claimed, true) || ! in_array($type, ['input_text', 'select', 'radio', 'multi_select', 'checkbox'], true) || isset($field['specialSettings']['__optionsFrom'])) {
                continue;
            }

            $hit = AttachmentTables::resolve($this->set['tables'], ['column' => (string) $field['label']]);

            if ($hit === null || Names::score($hit['column'], (string) $field['label']) < 2) {
                continue;
            }

            $set = [];

            if ($type === 'input_text') {
                $spec = TypeGuess::fieldSpec($hit['type_guess']);

                if ($spec['type'] === 'input_text' || (($field['parentId'] ?? null) !== null && ! FieldTypeVocabulary::canBeSubformChild($spec['type']))
                    || (string) ($field['specialSettings']['formulaText'] ?? '') !== '') {
                    continue;
                }
                $set = $spec + ($spec['type'] === 'select' ? ['options' => $hit['values'], '__optionsFrom' => RequirementEnforcer::provenance($hit)] : []);
            } else {
                $labels = FieldMutator::optionLabels($field);

                // 模型抄了一部分 → 换成全部；模型给的是另一套更细的分类 → 尊重它
                if (count($hit['values']) < 2 || $hit['count'] > AttachmentTables::MAX_OPTIONS || $labels === $hit['values']
                    || (! FieldMutator::hasPlaceholderOptions($field) && array_diff($labels, $hit['values']) !== [])) {
                    continue;
                }
                $set = ['options' => $hit['values'], '__optionsFrom' => RequirementEnforcer::provenance($hit)];
            }

            try {
                $changes = [];
                $fields[$i] = FieldMutator::apply($field, $set, $changes);
                $notes[] = '「'.$field['label'].'」'.($type === 'input_text' ? '改为'.TypeGuess::label($hit['type_guess']) : '的选项换成附件里的全部 '.count($hit['values']).' 个');
            } catch (PatchRejectedException) {
                // 改不了就留着模型给的
            }
        }

        return $fields;
    }

    // ---------- 工具 ----------

    private function anyFormMatches(array $item): bool
    {
        foreach ($this->forms as $form) {
            if (RequirementEnforcer::formMatches($item, $form['name'])) {
                return true;
            }
        }

        return false;
    }

    /** 只重跑一张表单时，别的表单里早就有这个字段 */
    /**
     * 复测 N8：客户说的是常见别名（「店名」），单据里叫「门店名称」：已经有了，不能再说「没有对上」。
     */
    private function namedOtherwise(array $item): bool
    {
        $said = (string) ($item['field'] ?? '');
        foreach ($this->forms as $form) {
            foreach ($form['fields'] as $f) {
                if ($said !== '' && PlanDiff::sameMeaning($said, (string) ($f['label'] ?? ''))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 复测 N8：「整改完了自动生成复查单」这种是一条做不到的规则，已经在「没做到的」里说过，不是缺的填写项 */
    private static function notAField(array $item): bool
    {
        $quote = (string) ($item['quote'] ?? '');
        $said = (string) ($item['field'] ?? '');
        if ($quote === '' || $said === '') {
            return false;
        }
        foreach ([CapabilityGaps::AUTO_CREATE, CapabilityGaps::MIGRATE] as $kind) {
            // 只认这一项的名字就落在那一小句里的：同一句话里别的要求照常核对
            $clause = CapabilityGaps::clause($kind, $quote);
            if ($clause !== null && str_contains($clause, $said)) {
                return true;
            }
        }

        return false;
    }

    private function existsElsewhere(array $item, array $targets): bool
    {
        foreach ($this->forms as $key => $form) {
            if (! in_array($key, $targets, true) && RequirementEnforcer::match($item, $form['fields']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  array<int, array<string, mixed>>  $existing
     * @return array<int, array<string, mixed>>
     */
    private static function build(array $specs, array $existing): array
    {
        $new = (new FieldNormalizer)->normalize($specs, new FieldCodeGenerator(array_column($existing, 'code')))['fields'];
        $next = 0;

        foreach ($existing as $field) {
            $next = preg_match('/^fld_(\d+)$/', (string) ($field['id'] ?? ''), $m) === 1 ? max($next, (int) $m[1]) : $next;
        }

        foreach ($new as $i => $field) {
            $new[$i]['id'] = 'fld_'.(++$next);
            $new[$i]['order'] = count($existing) + $i + 1;
        }

        return $new;
    }

    private static function putFields(Blueprint $blueprint, string $key, array $fields): Blueprint
    {
        $forms = $blueprint->forms();
        $forms[$key] = FormDocumentFactory::make((string) ($forms[$key]['formSchema']['title'] ?? ''), $fields);

        return $blueprint->with('forms', $forms);
    }

    /** 新的基础资料表放进「基础 / 资料」分组；没有就和用它的表单放一起 */
    public static function addBase(Blueprint $blueprint, array $base, string $from): Blueprint
    {
        if ($blueprint->findColumn($base['key']) !== null) {
            return $blueprint;
        }

        $columns = $blueprint->columns();
        $columns[] = [
            'key' => $base['key'],
            'name' => $base['name'],
            'node_type' => 'form',
            'parent_key' => self::baseParent($blueprint, $from),
            'purpose' => $base['purpose'],
            'needs_print' => false,
        ];
        $forms = $blueprint->forms();
        $forms[$base['key']] = FormDocumentFactory::make($base['name'], (new FieldNormalizer)->normalize($base['fields'])['fields']);

        return $blueprint->with('columns', $columns)->with('forms', $forms);
    }

    public static function baseParent(Blueprint $blueprint, string $from): ?string
    {
        foreach ($blueprint->columns() as $column) {
            if (($column['node_type'] ?? '') === 'group' && preg_match('/基础|资料|档案|主数据/u', (string) ($column['name'] ?? '')) === 1) {
                return (string) $column['key'];
            }
        }

        $parent = $blueprint->findColumn($from)['parent_key'] ?? null;

        return is_string($parent) && $parent !== '' ? $parent : null;
    }
}
