<?php

namespace App\FormulaAssist;

/**
 * 这次能引用的字段（前端把设计器里现在的字段带上来，可能还没保存，所以不查库）。
 *
 * ref   公式里的写法：主表「数量」，明细「明细-数量」。运行时只认名字，两个字段写法一样就分不清。
 * kind  num / date / text / choice / multi
 * col   从目标字段看过去是「一列很多行」（目标在主表、它在明细里），只能放进汇总函数
 */
final class FieldBook
{
    private const KINDS = [
        'number' => 'num', 'date_time' => 'date', 'input_text' => 'text', 'textarea' => 'text',
        'radio' => 'choice', 'select' => 'choice', 'checkbox' => 'multi', 'multi_select' => 'multi',
    ];

    /** @var list<array{ref: string, label: string, group: string, kind: string, type: string, col: bool, format: string, options: list<array{label: string, value: string}>}> */
    public array $fields = [];

    /** @var array{ref: string, label: string, group: string, kind: string, type: string, col: bool, format: string, options: list<array{label: string, value: string}>} */
    public array $target;

    /** @var array<string, int> 写法 → 有几个字段这么写 */
    private array $refCount = [];

    /**
     * @param  array<string, mixed>  $target
     * @param  list<array<string, mixed>>  $fields
     */
    public function __construct(array $target, array $fields)
    {
        $this->target = $this->row($target, null);
        foreach ($fields as $f) {
            $row = $this->row($f, $this->target);
            if ($row['label'] === '' || $row['kind'] === '') {
                continue;
            }
            $this->fields[] = $row;
            $this->refCount[$row['ref']] = ($this->refCount[$row['ref']] ?? 0) + 1;
        }
    }

    /** @param array<string, mixed> $f */
    private function row(array $f, ?array $target): array
    {
        $label = trim((string) ($f['label'] ?? ''));
        $group = trim((string) ($f['group'] ?? ''));
        $options = [];
        foreach ((array) ($f['options'] ?? []) as $o) {
            $l = trim((string) (is_array($o) ? ($o['label'] ?? '') : $o));
            $v = trim((string) (is_array($o) ? ($o['value'] ?? $l) : $o));
            if ($l !== '' || $v !== '') {
                $options[] = ['label' => $l !== '' ? $l : $v, 'value' => $v !== '' ? $v : $l];
            }
        }

        return [
            'ref' => $group !== '' ? $group.'-'.$label : $label,
            'label' => $label,
            'group' => $group,
            'kind' => self::KINDS[(string) ($f['type'] ?? '')] ?? '',
            'type' => (string) ($f['type'] ?? ''),
            'col' => $target !== null && $group !== '' && $group !== $target['group'],
            'format' => (string) ($f['format'] ?? ''),
            'options' => $options,
        ];
    }

    /** 公式里的写法 → 字段；没有回 null，重名回 false */
    public function byRef(string $ref): array|false|null
    {
        $hit = null;
        foreach ($this->fields as $f) {
            // 同一张明细里也可以直接写列名（运行时先认本行）
            if ($f['ref'] === $ref || ($f['label'] === $ref && $f['group'] !== '' && $f['group'] === $this->target['group'])) {
                if ($hit !== null) {
                    return false;
                }
                $hit = $f;
            }
        }

        return $hit;
    }

    public function unusable(array $f): ?string
    {
        if (($this->refCount[$f['ref']] ?? 0) > 1) {
            return "表单里有不止一个字段叫「{$f['ref']}」，公式分不清是哪一个。请先把其中一个改个名字。";
        }
        // 目标在明细里时，主表的同名字段会被本行的同名列盖住，公式里取不到
        if ($f['group'] === '' && $this->target['group'] !== '') {
            foreach ($this->fields as $o) {
                if ($o['group'] === $this->target['group'] && $o['label'] === $f['label']) {
                    return "主表的「{$f['label']}」和「{$this->target['group']}」里的列同名，公式里只能取到明细这一行的。请先把其中一个改个名字。";
                }
            }
            if ($this->target['label'] === $f['label']) {
                return "主表的「{$f['label']}」和现在这一列同名，公式分不清。请先把其中一个改个名字。";
            }
        }
        if (preg_match('/[\[\]\r\n]/u', $f['ref']) === 1) {
            return "字段「{$f['label']}」的名字里有方括号，公式里引用不了。请先改个名字。";
        }

        return null;
    }

    /** 给人看的名字 */
    public static function name(array $f): string
    {
        return $f['group'] !== '' ? "{$f['group']}」里的「{$f['label']}" : $f['label'];
    }

    /** @return list<array<string, mixed>> */
    public function ofKind(string $kind, bool $withColumns = false): array
    {
        return array_values(array_filter($this->fields, static fn (array $f): bool => $f['kind'] === $kind && ($withColumns || ! $f['col'])));
    }
}
