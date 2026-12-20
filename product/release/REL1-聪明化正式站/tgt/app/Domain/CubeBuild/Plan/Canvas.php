<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\Generation\Contract\FieldDefaults;
use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 一张表单的画布：哪些字段已经在上面、每个字段现在什么样。
 *
 * 两个来源：replay() 把步骤重放一遍，得到「AI 做到了什么样」；CanvasMerge 再把人改过的叠上去。
 */
final class Canvas
{
    /** @var array<string, array<string, mixed>> 代号 => 字段，按画布上的先后 */
    public array $fields = [];

    /** @var array<string, true> 放过、后来没有了的字段（人删的、撤销的），不加回来 */
    public array $gone = [];

    /** @var array<string, array<string, true>> 代号 => 人说了算的设置，不再改 */
    public array $locked = [];

    /** @var array<string, array<string, mixed>> 人自己加的字段，原样带着，一个都不动 */
    public array $human = [];

    /** @var array<string, array<string, mixed>> 代号 => 人定的值，重新打开后由 AI 照着补、还没补上的 */
    public array $redo = [];

    public ?string $name = null;

    /**
     * 新拖进来的字段是什么样
     *
     * @return array<string, mixed>
     */
    public static function fresh(string $type, ?string $parent): array
    {
        $settings = FieldDefaults::for($type);

        return [
            'label' => FieldSupport::label($type), 'type' => $type, 'parent' => $parent,
            'required' => false, 'visible' => true, 'readonly' => false,
            'span' => FieldTypeVocabulary::defaultSpan($type),
            'placeholder' => (string) ($settings['placeholder'] ?? ''),
            'description' => '',
            'options' => FieldTypeVocabulary::supportsOptions($type) ? array_column($settings['options'], 'label') : null,
            'default' => null, 'formula' => '', 'source' => null, 'fill' => [],
        ];
    }

    /**
     * 把步骤重放一遍。status 是 undone 的当成人不要：字段不再加，设置不再改。
     *
     * @param  iterable<array{action: string, params: array<string, mixed>, status?: string}>  $steps
     */
    public static function replay(iterable $steps, ?self $from = null): self
    {
        $c = $from === null ? new self : clone $from;

        foreach ($steps as $step) {
            $p = $step['params'];
            $code = (string) ($p['field'] ?? '');
            $status = $step['status'] ?? '';
            $undone = $status === 'undone';

            if ($step['action'] === 'form.rename') {
                // 没改成的要重来；人撤销、人接手的就不再改名
                $c->name = $status === 'failed' ? $c->name : (string) ($p['name'] ?? '');
            } elseif ($step['action'] === 'field.add') {
                if (in_array($status, ['failed', 'taken_over'], true)) {
                    // 没拖成，或者人接手自己弄：有没有这个字段看画布，这里不下结论
                    continue;
                }
                if ($undone) {
                    $c->gone[$code] = true;
                    unset($c->fields[$code]);
                } elseif (! isset($c->fields[$code])) {
                    $c->fields[$code] = self::fresh((string) $p['type'], $p['into'] ?? null);
                    unset($c->gone[$code]);
                }
            } elseif ($step['action'] === 'field.remove') {
                $c->gone[$code] = true;
                unset($c->fields[$code]);
            } elseif (isset($c->fields[$code]) && ($set = self::effect($step['action'], $p)) !== null) {
                if (in_array($status, ['undone', 'taken_over', 'failed'], true)) {
                    $c->locked[$code][$set[0]] = true;
                } else {
                    $c->fields[$code][$set[0]] = $set[1];
                }
            }
        }

        return $c;
    }

    /**
     * 叠上存下来的字段表：真实编号、人改过的设置（keep）、人定的但要 AI 重新填的（redo）、人加的字段（human）、删掉的字段（gone）。
     *
     * @param  array<string, array<string, mixed>>  $map
     * @param  bool  $midway  这一批还没做完：redo 里补上了的才算数，没补上的留在 $redo
     */
    public function load(array $map, bool $midway = false): void
    {
        $own = array_fill_keys(['human', 'keep', 'redo', 'mine', 'gone', 'at'], true);

        foreach ($map as $code => $row) {
            $code = (string) $code;
            $keep = is_array($row['keep'] ?? null) ? $row['keep'] : [];
            foreach (is_array($row['redo'] ?? null) ? $row['redo'] : [] as $attribute => $value) {
                if ($midway && ($this->fields[$code][$attribute] ?? null) !== $value) {
                    $this->redo[$code][$attribute] = $value;
                } else {
                    $keep[$attribute] = $value;
                }
            }

            if ($row['gone'] ?? false) {
                $this->drop($code);

                continue;
            }
            if ($row['human'] ?? false) {
                $this->human[$code] = array_replace(self::fresh((string) $row['type'], $row['parent'] ?? null), $keep, array_diff_key($row, $own));

                continue;
            }
            if (! isset($this->fields[$code])) {
                if (empty($row['id']) || isset($this->gone[$code])) {
                    continue;
                }
                // 表里有、重放不出来：不知道它的设置是谁定的，一律不动
                $this->fields[$code] = array_replace(self::fresh((string) $row['type'], $row['parent'] ?? null), ['label' => (string) $row['label']]);
                $this->lockAll($code);
            }
            $this->fields[$code] = array_replace($this->fields[$code], $keep, array_diff_key($row, $own, ['label' => true]));
            foreach (array_keys($keep) as $attribute) {
                $this->lock($code, (string) $attribute);
            }
        }
    }

    public function drop(string $code): void
    {
        $this->gone[$code] = true;
        unset($this->fields[$code]);
    }

    /**
     * 写进批里的字段表：AI 的、人加的都在，看不懂的设置原样带着，整体替换也不会丢。
     *
     * @return array<string, array<string, mixed>>
     */
    public function map(): array
    {
        $blank = self::fresh('input_text', null);
        $out = [];

        foreach ([$this->fields, $this->human] as $n => $list) {
            foreach ($list as $code => $f) {
                $row = ['label' => $f['label'], 'type' => $f['type'], 'parent' => $f['parent'], 'id' => $f['id'] ?? null] + array_diff_key($f, $blank);
                $keep = $n === 1 ? array_intersect_key($f, $blank) : array_intersect_key($f, $this->locked[$code] ?? []);
                unset($keep['type'], $keep['parent']);
                if ($n === 1) {
                    $row['human'] = true;
                    unset($keep['label']);
                }
                $redo = $n === 0 ? ($this->redo[$code] ?? []) : [];
                // 数据库存对象不保证先后，顺序单独记
                $out[$code] = $row + ['at' => count($out)] + ($keep !== [] ? ['keep' => $keep] : []) + ($redo !== [] ? ['redo' => $redo] : []);
            }
        }

        foreach (array_keys(array_diff_key($this->gone, $out)) as $code) {
            $out[$code] = ['label' => '已删除', 'type' => 'input_text', 'parent' => null, 'id' => null, 'gone' => true];
        }

        return $out;
    }

    /** @return array<string, string> 能给别的表单选的字段：代号 => 标题 */
    public function sourceTitles(): array
    {
        $out = [];
        foreach ([$this->fields, $this->human] as $list) {
            foreach ($list as $code => $f) {
                if ($f['parent'] === null && $f['visible'] && FieldTypeVocabulary::isDataBearing((string) $f['type']) && ! in_array($f['type'], ['subform', 'rich_text', 'attachment', 'image_upload'], true)) {
                    $out[(string) $code] = (string) $f['label'];
                }
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: mixed}|null 这一步改了哪一项、改成什么 */
    public static function effect(string $action, array $p): ?array
    {
        return match ($action) {
            'field.setLabel' => ['label', $p['value']],
            'field.setPlaceholder' => ['placeholder', $p['value']],
            'field.setDescription' => ['description', $p['value']],
            'field.setSwitch' => [['必填' => 'required', '可见' => 'visible', '只读' => 'readonly'][$p['name']] ?? 'other', (bool) $p['on']],
            'field.setSpan' => ['span', $p['value']],
            'field.setOptions' => ['options', array_values($p['options'])],
            'field.setDefaultOption' => ['default', $p['value']],
            'field.setFormula' => ['formula', $p['formula']],
            'field.setSource' => ['source', ['form' => $p['form'], 'display' => array_values($p['display'])]],
            'field.setFillRules' => ['fill', array_values($p['rules'])],
            default => null,
        };
    }

    public function lockAll(string $code): void
    {
        $this->locked[$code] = array_fill_keys(array_keys(array_diff_key(self::fresh('input_text', null), ['type' => 1, 'parent' => 1])), true);
    }

    public function lock(string $code, string $attribute): void
    {
        $this->locked[$code][$attribute] = true;
        unset($this->redo[$code][$attribute]);
    }

    public function isLocked(string $code, string $attribute): bool
    {
        return isset($this->locked[$code][$attribute]);
    }

    /** @return array<string, true> 这一层已经占用的标题，不算自己 */
    public function titles(?string $parent, string $except = ''): array
    {
        $out = [];
        foreach ([$this->fields, $this->human] as $list) {
            foreach ($list as $code => $f) {
                if ((string) $code !== $except && ($f['parent'] ?? null) === $parent && $f['type'] !== 'divider') {
                    $out[(string) $f['label']] = true;
                }
            }
        }

        return $out;
    }
}
