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

    /** @var array<int, ?string> 复测 F8 · S1：没点明表的弱提示 → 分给的那一张表（formKey）；null = 哪张都不给 */
    private array $hintHome = [];

    /** @var array<string, true> 复测 F24（HK24 · H24-S4）：报表 / 看板里已有的列名（「实退金额合计」），不是单据上的填写项 */
    private array $reportColumns = [];

    public function __construct(private readonly array $set, Blueprint $blueprint)
    {
        $this->forms = self::formsOf($blueprint);
        $this->hintHome = $this->routeHints($blueprint);
        $this->reportColumns = self::reportColumnsOf($blueprint);
    }

    /** @return array<string, true> 报表的输出列名（汇总页的列、数据流指标别名） */
    public static function reportColumnsOf(Blueprint $blueprint): array
    {
        $out = [];
        foreach ((array) $blueprint->get('aggregate_pages', []) as $page) {
            foreach (is_array($page) ? (array) ($page['fields'] ?? []) : [] as $f) {
                if (is_string($f) && trim($f) !== '') {
                    $out[trim($f)] = true;
                }
            }
        }
        $walk = static function ($node) use (&$walk, &$out): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $k => $v) {
                if (in_array($k, ['as', 'aliasName'], true) && is_string($v) && trim($v) !== '') {
                    $out[trim($v)] = true;
                } elseif ($k === 'output_visible_fields' && is_array($v)) {
                    foreach ($v as $x) {
                        if (is_string($x) && trim($x) !== '') {
                            $out[trim($x)] = true;
                        }
                    }
                } elseif (is_array($v)) {
                    $walk($v);
                }
            }
        };
        $walk($blueprint->dataFlows());

        return $out;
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

    /**
     * 接在字段提示词后面的一段；没有原话、没有附件时是空串。
     *
     * 复测 F8 · S1：每张表单只拿到自己的那一份 —— 硬要求只给写明的那张表；没点明表的弱提示只给程序挑出的最相关的一张表。
     * 以前同一份清单发给每一张表，「水压低于0.2MPa要拍照」就在 9 张表里加出 8 个照片项。不传 $formKey 是旧行为（只给测试 / 排查用）。
     */
    public function prompt(?string $formKey = null): string
    {
        $set = $this->set;
        $note = '';

        if ($formKey !== null) {
            $name = $this->forms[$formKey]['name'] ?? $formKey;
            $set['items'] = array_values(array_filter($set['items'], static fn (array $i): bool => $i['form'] !== null && RequirementEnforcer::formMatches($i, $name)));
            $set['hints'] = array_values(array_filter($set['hints'] ?? [], fn (array $h, int $n): bool => ($h['form'] ?? null) !== null
                ? RequirementEnforcer::formMatches($h, $name)
                : ($this->hintHome[$n] ?? null) === $formKey, ARRAY_FILTER_USE_BOTH));
            $note = $set['texts'] !== [] ? '（上面原话里没有点明是哪张表的要求——比如某种情况要拍照、签字、记录——系统只会放进最相关的那一张表的【可能的偏好】里；本表的提示里没有的，不要为它在本表加字段，也不要用原话当字段名。）' : '';
        }

        return implode("\n\n", array_filter([
            trim(RequirementService::words($set)."\n".$note),
            RequirementService::catalog($set, 5000),
            RequirementService::checklist($set),
        ]));
    }

    /** 测试 / 排查用：每条弱提示分给了哪张表 */
    public function hintHomes(): array
    {
        return $this->hintHome;
    }

    /**
     * 没点明表的弱提示，按和每张表的相关程度挑一张（表名最重，其次是这张表的用途和已有字段，再看原话前后句）；
     * 一张都不沾边就哪张都不给。同一条只给一张表，程序不复制。
     *
     * @return array<int, ?string>
     */
    private function routeHints(Blueprint $blueprint): array
    {
        $out = [];
        $columns = $blueprint->formColumns();

        foreach ($this->set['hints'] ?? [] as $n => $hint) {
            if (($hint['form'] ?? null) !== null) {
                continue;
            }
            $said = trim((string) ($hint['scene'] ?? '').' '.(string) ($hint['field'] ?? '').' '.(string) ($hint['quote'] ?? ''));
            $around = self::around((array) ($this->set['texts'] ?? []), (string) ($hint['quote'] ?? ''));
            $measures = preg_match('/\d|高于|低于|大于|小于|超过|不足|不够|检查|巡检|检验|测|量/u', $said) === 1;
            $best = null;
            $top = 0;

            foreach ($columns as $column) {
                $key = (string) ($column['key'] ?? '');
                $name = (string) ($column['name'] ?? '');

                if ($key === '') {
                    continue;
                }
                $labels = implode(' ', array_map(static fn (array $f): string => (string) ($f['label'] ?? ''), $this->forms[$key]['fields'] ?? []));
                $score = 3 * self::overlap($said, $name) + self::overlap($said, (string) ($column['purpose'] ?? '').' '.$labels) + self::overlap($around, $name)
                    + ($measures && preg_match('/巡检|巡查|检验|检查|点检|测量|记录/u', $name) === 1 ? 1 : 0);

                if ($score > $top) {
                    $top = $score;
                    $best = $key;
                }
            }
            $out[$n] = $top >= 2 ? $best : null;
        }

        return $out;
    }

    /** 原话里这一句和它前一句 */
    private static function around(array $texts, string $quote): string
    {
        $probe = mb_substr(trim($quote), 0, 8);

        foreach ($texts as $text) {
            $parts = preg_split('/[。;；\n!！?？]+/u', (string) $text) ?: [];

            foreach ($parts as $i => $part) {
                if ($probe !== '' && str_contains($part, $probe)) {
                    return ($parts[$i - 1] ?? '').' '.$part;
                }
            }
        }

        return '';
    }

    /** 两段话共有的有意义的双字词个数 */
    private static function overlap(string $a, string $b): int
    {
        $stop = ['拍照', '要拍', '照片', '拍一', '一下', '需要', '一个', '要求', '签字', '上传', '附件', '图片', '的话', '时候', '如果', '一旦', '要记', '记一', '的时', '要有', '都要', '低于', '高于', '大于', '小于', '超过', '的要', '要上'];
        $grams = static function (string $t) use ($stop): array {
            $t = (string) preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z]+/u', ' ', $t);
            $out = [];

            foreach (preg_split('/\s+/u', $t) ?: [] as $run) {
                $len = mb_strlen($run);

                if (preg_match('/^[A-Za-z]{2,}$/', $run) === 1) {
                    $out[strtolower($run)] = true;

                    continue;
                }
                for ($i = 0; $i + 1 < $len; $i++) {
                    $g = mb_substr($run, $i, 2);

                    if (! in_array($g, $stop, true)) {
                        $out[$g] = true;
                    }
                }
            }

            return $out;
        };

        return count(array_intersect_key($grams($a), $grams($b)));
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
                // 复测 F6 · S1：解析结果不逼模型加字段，也不由程序代加（解析一错就造出「不合格」这种字段）。
                // 点了名却没建出来的，在 summary() 里照实列进「还差这些」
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
            // 复测 F7 · S1：只有明确起名的才追问「没对上字段」；bind（「部门做成下拉」这种没起名的）没有就算了
            if (! isset($handled[$n]) && $item['form'] !== null && ($item['control'] !== null || $item['source'] !== null || $item['options'] !== [] || ($item['add'] ?? false))
                && ! $this->existsElsewhere($item, $targets) && ! $this->namedOtherwise($item) && ! self::notAField($item)
                && ! isset($this->reportColumns[trim((string) ($item['field'] ?? ''))])) {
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
