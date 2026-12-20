<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 三方合并：AI 上次做成的样子（$base）、画布现在的样子（$current）、图纸想要的样子（后面由 FormSteps 比）。
 *
 * 规则只有一条：和 AI 做的不一样的地方，就是人改的，以人为准并锁住；没动过的才按图纸继续。
 */
final class CanvasMerge
{
    private const ATTRIBUTES = ['label' => '标题', 'required' => '必填', 'visible' => '可见', 'readonly' => '只读', 'span' => '宽度', 'placeholder' => '提示文字', 'description' => '说明', 'options' => '选项', 'default' => '默认值', 'formula' => '公式'];

    /** @var list<string> 人改了什么，大白话 */
    public array $changes = [];

    /**
     * @param  array{title?: string, fields: list<array<string, mixed>>}  $current
     * @param  array<string, string>  $refs  代号 => 设计器里的真实编号
     * @param  list<array<string, mixed>>  $wanted  图纸里的字段，用来认出人已经自己加好的
     */
    public function merge(Canvas $base, array $current, array $refs, array $wanted): Canvas
    {
        $this->changes = [];
        $rows = [];
        foreach ($current['fields'] as $row) {
            $rows[(string) ($row['id'] ?? '')] = $row;
        }

        $out = new Canvas;
        $out->gone = $base->gone;
        $out->locked = $base->locked;
        $out->redo = $base->redo;
        $out->name = $base->name;
        $codeOf = [];
        $humanOf = [];
        foreach ($base->human as $code => $field) {
            $humanOf[(string) ($field['id'] ?? '')] = (string) $code;
        }

        foreach ($base->fields as $code => $was) {
            $code = (string) $code;
            $id = $refs[$code] ?? $this->guess($was, $rows, $codeOf);

            if ($id === null || ! isset($rows[$id])) {
                $out->gone[$code] = true;
                $this->changes[] = '您删掉了'.Text::short($was['label']).'，不再加回来';

                continue;
            }
            $codeOf[$id] = $code;
        }

        // 按画布上的顺序放，父字段要先有代号
        foreach ($rows as $id => $row) {
            $id = (string) $id;
            $parentId = $row['parent'] ?? null;
            $parent = $parentId === null || $parentId === '' ? null : ($codeOf[(string) $parentId] ?? $humanOf[(string) $parentId] ?? self::humanCode((string) $parentId));

            if (isset($codeOf[$id])) {
                $code = $codeOf[$id];
                $out->fields[$code] = $this->overlay($code, $base->fields[$code], $row, $out) + ['id' => $id];
                $out->fields[$code]['parent'] = $parent;

                continue;
            }

            if (($code = $this->alreadyAdded($row, $parent, $wanted, $base, $out)) !== null) {
                $codeOf[$id] = $code;
                $out->fields[$code] = $this->asIs($row, $parent) + ['id' => $id];
                $out->lockAll($code);
                $this->changes[] = '您已经加了'.Text::short((string) $row['label']).'，我不再重复加';

                continue;
            }

            $code = $humanOf[$id] ?? self::humanCode($id);
            $out->human[$code] = $this->asIs($row, $parent) + ['id' => $id] + ($base->human[$code] ?? []);
        }

        $title = Text::clean($current['title'] ?? '');
        if ($title !== '' && $base->name !== null && $title !== $base->name) {
            $this->changes[] = '您把表单改名为'.Text::short($title);
        }
        $out->name = $title !== '' && $title !== '未命名表单' ? $title : $base->name;

        return $out;
    }

    /** 回执丢了、没有真实编号时，靠类型和标题认；认不准就当没有 */
    private function guess(array $was, array $rows, array $codeOf): ?string
    {
        $hits = array_filter($rows, static fn (array $r, int|string $id): bool => ! isset($codeOf[$id]) && ($r['type'] ?? '') === $was['type'] && Text::clean($r['label'] ?? '') === $was['label'], ARRAY_FILTER_USE_BOTH);

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    private function alreadyAdded(array $row, ?string $parent, array $wanted, Canvas $base, Canvas $out): ?string
    {
        foreach ($wanted as $field) {
            $code = $field['code'];
            if (! isset($base->fields[$code]) && ! isset($out->gone[$code]) && ! isset($out->fields[$code])
                && $field['parent'] === $parent && $field['label'] === Text::clean($row['label'] ?? '')) {
                return $code;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function overlay(string $code, array $was, array $row, Canvas $out): array
    {
        $now = $was;

        foreach (self::ATTRIBUTES as $attribute => $name) {
            if (! array_key_exists($attribute, $row) || $row[$attribute] === null) {
                continue;
            }
            $value = match (true) {
                $attribute === 'options' => self::optionTexts($row['options']),
                is_bool($was[$attribute]) => (bool) $row[$attribute],
                $attribute === 'formula' => trim((string) $row[$attribute]),
                default => Text::clean($row[$attribute]),
            };
            if ($attribute === 'options' && ! FieldTypeVocabulary::supportsOptions((string) ($row['type'] ?? $was['type']))) {
                continue;
            }
            if ($value === $was[$attribute] || ($attribute === 'default' && $value === '' && $was['default'] === null)) {
                continue;
            }

            $now[$attribute] = $value;
            $out->lock($code, $attribute);
            $this->changes[] = $attribute === 'label'
                ? '您把'.Text::short($was['label']).'改成了'.Text::short($value).'，后面都按这个叫'
                : Text::short($was['label'])."的{$name}按您改的来";
        }

        if (isset($row['type']) && $row['type'] !== $was['type']) {
            $now['type'] = (string) $row['type'];
            $out->lockAll($code);
            $this->changes[] = Text::short($was['label']).'换成了'.FieldSupport::label($now['type']).'，按您的来';
        }

        // 看不懂的键原样带着，整体替换时才不会丢
        return $now + $row;
    }

    /** 人加的字段：认识的填好，不认识的原样带着 */
    private function asIs(array $row, ?string $parent): array
    {
        $type = (string) ($row['type'] ?? '');
        $known = array_intersect_key($row, self::ATTRIBUTES);
        if (isset($known['options'])) {
            $known['options'] = self::optionTexts($known['options']);
        }

        return array_replace(Canvas::fresh($type, $parent), array_filter($known, static fn ($v): bool => $v !== null), ['label' => Text::clean($row['label'] ?? ''), 'parent' => $parent]) + $row;
    }

    /** @return list<string> */
    private static function optionTexts(mixed $options): array
    {
        return array_values(array_map(static fn ($o): string => Text::clean(is_array($o) ? ($o['label'] ?? '') : $o), is_array($options) ? $options : []));
    }

    private static function humanCode(string $id): string
    {
        return 'human_'.substr(md5($id), 0, 10);
    }
}
