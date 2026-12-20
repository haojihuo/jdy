<?php

namespace App\Domain\CubeBuild\Plan;

/**
 * 一张表单：想要的样子 减去 画布现在的样子 = 还要做的步骤。
 *
 * 新表单、接手后继续、以后补字段走的是同一段代码，只是画布的起点不同。
 * 关联带出和公式要等两头的字段都放好，所以先攒着，够条件了马上做。
 */
final class FormSteps
{
    private const SWITCHES = ['required' => '必填', 'visible' => '可见', 'readonly' => '只读'];

    /** @var list<array<string, mixed>> */
    private array $steps = [];

    private Canvas $canvas;

    /** @var list<array{needs: list<string>, field: string, kind: string}> */
    private array $waiting = [];

    /** @var array<string, array<string, mixed>> */
    private array $want = [];

    /** @var list<string> 因为字段被删，跟着不做的，大白话 */
    public array $dropped = [];

    /**
     * @param  callable(string): array<string, string>  $titlesOf  来源表单现在的字段标题：代号 => 标题
     * @param  callable(string): string  $nameOf  来源表单现在的名字
     */
    public function __construct(private readonly RuleBasis $rules, private $titlesOf, private $nameOf) {}

    /**
     * @param  array{key: string, name: string, node_type: string, group: ?string, fields: list<array<string, mixed>>}  $form
     * @param  array<string, true>  $conditionFields  审批条件要用到的字段
     * @return list<array<string, mixed>> 只有字段的步骤，不含新建、打开和保存
     */
    public function fields(array $form, Canvas $canvas, array $conditionFields = []): array
    {
        $this->steps = [];
        $this->waiting = [];
        $this->dropped = [];
        $this->canvas = $canvas;
        $this->want = array_column($form['fields'], null, 'code');
        $existing = $canvas->fields !== [];

        foreach ($form['fields'] as $at => $field) {
            $code = $field['code'];

            if (isset($canvas->gone[$code]) || ($field['parent'] !== null && ! isset($canvas->fields[$field['parent']]))) {
                continue;
            }
            // 人自己已经放了流水号，平台一张表单只让放一个
            if ($field['type'] === 'serial_number' && ! isset($canvas->fields[$code]) && in_array('serial_number', [...array_column($canvas->human, 'type'), ...array_column($canvas->fields, 'type')], true)) {
                continue;
            }

            if (! isset($canvas->fields[$code])) {
                $this->add($field, $existing ? $this->nextOnCanvas($form['fields'], $at) : null, $form, isset($conditionFields[$code]));
            } elseif ($canvas->fields[$code]['type'] !== $field['type']) {
                // 换类型要先删再加，会丢设置，不替用户做
                continue;
            }

            $this->attributes($field, $form);
            $this->flush();
        }

        return $this->steps;
    }

    private function add(array $field, ?string $before, array $form, bool $condition): void
    {
        $type = $field['type'];
        $name = FieldSupport::label($type);
        $label = Text::short($this->title($field));
        $inside = $field['parent'] !== null;

        $say = match (true) {
            $inside => '在子表里放'.$label,
            $type === 'select_data' => "拖入{$name}，直接从".Text::short(($this->nameOf)($field['source']['form'])).'里挑',
            $type === 'divider' => "放一条分割线，隔出{$label}",
            $type === 'subform' => "拖入{$name}，逐行登记{$label}",
            default => "拖入{$name}，".FieldSupport::of($type)['verb'].$label,
        };
        $why = $field['why'] ?? match (true) {
            $condition => '审批要按它分开走',
            $type === 'select_data' => '不用重复录入，也不会写错',
            $type === 'serial_number' => '系统自动编号，不用手填',
            $type === 'subform' => '一张单据可以登记多行',
            $field['formula'] !== '' => '后面设好公式，自动算出来',
            default => null,
        };

        $params = ['field' => $field['code'], 'type' => $type];
        if ($inside) {
            $params['into'] = $field['parent'];
        }
        if ($before !== null) {
            $params['before'] = $before;
        }

        $this->step('field.add', $params, $say, $why, $this->rules->forField($form, $field));
        $this->canvas->fields[$field['code']] = Canvas::fresh($type, $field['parent']);
    }

    private function attributes(array $field, array $form): void
    {
        $code = $field['code'];
        $title = $this->title($field);
        $name = Text::short($title);

        $this->change($code, 'label', $title, 'field.setLabel', ['value' => $title], '标题改成'.$name);

        if ($field['options'] !== null) {
            $this->change($code, 'options', $field['options'], 'field.setOptions', ['options' => $field['options']], '填好选项：'.Text::listing($field['options']));
        }
        // 人把选项改掉以后，原来的默认值可能已经不在里面
        if ($field['default'] !== null && in_array($field['default'], $this->canvas->fields[$code]['options'] ?? [], true)) {
            $this->change($code, 'default', $field['default'], 'field.setDefaultOption', ['value' => $field['default']], "{$name}默认选".Text::short($field['default'], 8));
        }
        foreach (self::SWITCHES as $attribute => $switch) {
            $on = $field[$attribute];
            $this->change($code, $attribute, $on, 'field.setSwitch', ['name' => $switch, 'on' => $on], $on ? "{$name}设成{$switch}" : "关掉{$name}的{$switch}");
        }
        if ($field['parent'] === null && FieldSupport::hasSpan($field['type'])) {
            $this->change($code, 'span', $field['span'], 'field.setSpan', ['value' => $field['span']], "{$name}宽度调成".($field['span'] === 'full' ? '整行' : $field['span']));
        }
        if (FieldSupport::hasPlaceholder($field['type']) && $field['placeholder'] !== '') {
            $this->change($code, 'placeholder', $field['placeholder'], 'field.setPlaceholder', ['value' => $field['placeholder']], "给{$name}写上填写提示");
        }
        if ($field['description'] !== '') {
            $this->change($code, 'description', $field['description'], 'field.setDescription', ['value' => $field['description']], "给{$name}加一句说明");
        }
        if ($field['source'] !== null) {
            $this->source($field, $name);
        }
        if (($field['fill'] ?? []) !== [] && $field['source'] !== null) {
            $this->waiting[] = ['needs' => array_column($field['fill'], 'to'), 'field' => $code, 'kind' => 'fill'];
        }
        if ($field['formula'] !== '') {
            preg_match_all('/\[@([A-Za-z0-9_]+)\]/', $field['formula'], $m);
            $this->waiting[] = ['needs' => $m[1], 'field' => $code, 'kind' => 'formula'];
        }
    }

    private function source(array $field, string $name): void
    {
        $titles = ($this->titlesOf)($field['source']['form']);
        $display = array_values(array_filter(array_map(static fn (string $c): ?string => $titles[$c] ?? null, $field['source']['display'])));
        $display = $display !== [] ? $display : array_slice(array_values($titles), 0, 2);
        // 选数据时只查勾上的列：要带出的字段不勾上，选完是空的（平台现有行为），所以一并勾上
        $fills = array_values(array_filter(array_map(static fn (array $r): ?string => $titles[$r['from']] ?? null, $field['fill'] ?? [])));
        $display = array_slice(array_values(array_unique([...$display, ...$fills])), 0, 10);
        $form = $field['source']['form'];
        $now = $this->canvas->fields[$field['code']]['source'];
        // 图纸没指定显示什么时，已经选好的就不再换
        if ($display === [] || ($field['source']['display'] === [] && ($now['form'] ?? null) === $form)) {
            return;
        }
        $formName = ($this->nameOf)($form);
        $this->change($field['code'], 'source', ['form' => $form, 'display' => $display], 'field.setSource', ['form' => $form, 'form_name' => $formName, 'display' => $display], "{$name}的来源选".Text::short($formName), '显示'.Text::listing($display, 2));
    }

    /** 两头都放好了的先做；有一头被人删了的，带出规则去掉那一条，公式整条不设 */
    private function flush(): void
    {
        $left = [];

        foreach ($this->waiting as $item) {
            $possible = array_filter($item['needs'], fn (string $c): bool => isset($this->canvas->fields[$c]) || (isset($this->want[$c]) && ! isset($this->canvas->gone[$c]) && ($this->want[$c]['parent'] === null || ! isset($this->canvas->gone[$this->want[$c]['parent']]))));
            if (array_filter($possible, fn (string $c): bool => ! isset($this->canvas->fields[$c]) || ! $this->settled($c)) !== []) {
                $left[] = $item;

                continue;
            }
            $field = $this->want[$item['field']];
            $name = Text::short($this->title($field));

            if ($item['kind'] === 'formula') {
                if (count($possible) < count($item['needs'])) {
                    $this->dropped[] = $name.'的公式用到了删掉的字段，不再设';

                    continue;
                }
                $text = (string) preg_replace_callback('/\[@([A-Za-z0-9_]+)\]/', fn (array $m): string => '['.$this->reference($m[1]).']', $field['formula']);
                $this->change($field['code'], 'formula', $text, 'field.setFormula', ['formula' => $text], "给{$name}设好公式，自动算", '少填一项，也不会算错');

                continue;
            }

            $titles = ($this->titlesOf)($field['source']['form']);
            $rules = [];
            foreach ($field['fill'] as $rule) {
                if (isset($titles[$rule['from']]) && in_array($rule['to'], $possible, true)) {
                    $rules[] = ['from' => $titles[$rule['from']], 'to' => $rule['to']];
                }
            }
            if ($rules !== []) {
                $this->change($field['code'], 'fill', $rules, 'field.setFillRules', ['rules' => $rules], "选好后，自动带出".Text::listing(array_column($rules, 'from'), 2), '少填一遍，也不会填错');
            }
        }

        $this->waiting = $left;
    }

    /** 标题已经改好了没有：公式按标题引用，标题没改好不能先设 */
    private function settled(string $code): bool
    {
        return ! isset($this->want[$code]) || $this->canvas->isLocked($code, 'label') || $this->canvas->fields[$code]['label'] === $this->title($this->want[$code]);
    }

    private function reference(string $code): string
    {
        $f = $this->canvas->fields[$code];

        return $f['parent'] !== null ? $this->canvas->fields[$f['parent']]['label'].'-'.$f['label'] : $f['label'];
    }

    /** 这个字段最后叫什么：人改过的按人的，没改过的按图纸，撞上人加的字段就加序号 */
    private function title(array $field): string
    {
        $now = $this->canvas->fields[$field['code']] ?? null;
        if ($now !== null && $this->canvas->isLocked($field['code'], 'label')) {
            return $now['label'];
        }
        if ($field['type'] === 'divider') {
            return $field['label'];
        }

        return Text::unique($field['label'], $this->canvas->titles($field['parent'], $field['code']));
    }

    private function change(string $code, string $attribute, mixed $value, string $action, array $params, string $say, ?string $why = null): void
    {
        if ($this->canvas->isLocked($code, $attribute) || $this->canvas->fields[$code][$attribute] === $value) {
            return;
        }
        $this->step($action, ['field' => $code] + $params, $say, $why);
        $this->canvas->fields[$code][$attribute] = $value;
    }

    /** 往已有的画布上补字段时，排在图纸里的下一个字段前面 */
    private function nextOnCanvas(array $fields, int $at): ?string
    {
        foreach (array_slice($fields, $at + 1) as $next) {
            if ($next['parent'] === $fields[$at]['parent'] && isset($this->canvas->fields[$next['code']]) && $this->canvas->fields[$next['code']]['parent'] === $next['parent']) {
                return $next['code'];
            }
        }

        return null;
    }

    private function step(string $action, array $params, string $say, ?string $why = null, ?array $rule = null): void
    {
        $this->steps[] = array_filter(['action' => $action, 'params' => $params, 'say' => $say, 'why' => $why, 'rule' => $rule], static fn ($v): bool => $v !== null);
    }
}
