<?php

namespace App\Release;

/**
 * 一张表单要导出的列：最新一版的字段在前；老单据用过、现在已经没有的字段跟在后面，标「旧字段」。
 * 单据里的键多数是字段 code，少数是字段 id，两种都认。
 */
final class ExportFields
{
    /** 只用来排版，不存数据 */
    private const LAYOUT = ['divider', 'query', 'tabs', 'tab', 'button', 'subform'];

    /** @var array<string, array{keys: list<string>, label: string, type: string, options: array<string, string>}> */
    public array $main = [];

    /** @var array<string, array{keys: list<string>, label: string, columns: array<string, array{keys: list<string>, label: string, type: string, options: array<string, string>}>}> */
    public array $subs = [];

    /** @param list<array<int, mixed>> $schemas 新的在前 */
    public function __construct(array $schemas)
    {
        foreach ($schemas as $n => $fields) {
            $this->merge($fields, $n > 0);
        }
        $seen = [];
        foreach ($this->main as $k => $f) {
            $this->main[$k]['label'] = self::once($seen, $f['label'], $f['keys'][0]);
        }
        foreach ($this->subs as $k => $s) {
            $in = [];
            foreach ($s['columns'] as $c => $f) {
                $this->subs[$k]['columns'][$c]['label'] = self::once($in, $f['label'], $f['keys'][0]);
            }
        }
    }

    /** @param array<string, mixed> $values @param list<string> $keys */
    public static function pick(array $values, array $keys): mixed
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $values)) {
                return $values[$k];
            }
        }

        return null;
    }

    /** @param array<int, mixed> $fields */
    private function merge(array $fields, bool $old): void
    {
        $byId = [];
        foreach ($fields as $f) {
            if (is_array($f) && is_scalar($f['id'] ?? null) && trim((string) $f['id']) !== '') {
                $byId[trim((string) $f['id'])] = $f;
            }
        }
        uasort($byId, static fn (array $a, array $b): int => (int) ($a['order'] ?? 0) <=> (int) ($b['order'] ?? 0));
        foreach ($byId as $id => $f) {
            if (($f['type'] ?? '') === 'subform') {
                $key = $this->known($this->subs, self::keys($id, $f));
                if ($key === null) {
                    $key = self::keys($id, $f)[0];
                    $this->subs[$key] = ['keys' => self::keys($id, $f), 'label' => self::label($f, $id).($old ? '（旧字段）' : ''), 'columns' => []];
                } else {
                    $this->subs[$key]['keys'] = array_values(array_unique([...$this->subs[$key]['keys'], ...self::keys($id, $f)]));
                }
            }
        }
        foreach ($byId as $id => $f) {
            $type = (string) ($f['type'] ?? '');
            if (in_array($type, self::LAYOUT, true)) {
                continue;
            }
            $col = ['keys' => self::keys($id, $f), 'label' => self::label($f, $id).($old ? '（旧字段）' : ''), 'type' => $type, 'options' => self::options($f)];
            $sub = self::subformOf($f, $byId);
            if ($sub === null) {
                if (($k = $this->known($this->main, $col['keys'])) === null) {
                    $this->main[$col['keys'][0]] = $col;
                } else {
                    $this->main[$k]['options'] += $col['options']; // 老单据里可能存着现在已经删掉的选项
                }
            } else {
                $key = $this->known($this->subs, self::keys($sub, $byId[$sub]));
                $columns = &$this->subs[$key]['columns'];
                if (($k = $this->known($columns, $col['keys'])) === null) {
                    $columns[$col['keys'][0]] = $col;
                } else {
                    $columns[$k]['options'] += $col['options'];
                }
                unset($columns);
            }
        }
    }

    /** @param array<string, array{keys: list<string>}> $have @param list<string> $keys */
    private function known(array $have, array $keys): ?string
    {
        foreach ($have as $k => $f) {
            if (array_intersect($f['keys'], $keys) !== []) {
                return (string) $k;
            }
        }

        return null;
    }

    /** 在哪个子表里（中间可能隔着标签页之类的容器）；null = 主表 @param array<string, array<string, mixed>> $byId */
    private static function subformOf(array $f, array $byId): ?string
    {
        for ($i = 0; $i < 20; $i++) {
            $p = $f['parentId'] ?? null;
            if (! is_scalar($p) || ! isset($byId[trim((string) $p)])) {
                return null;
            }
            $f = $byId[trim((string) $p)];
            if (($f['type'] ?? '') === 'subform') {
                return trim((string) $p);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $f @return list<string> */
    private static function keys(string $id, array $f): array
    {
        $code = is_scalar($f['code'] ?? null) ? trim((string) $f['code']) : '';

        return array_values(array_unique(array_filter([$code, $id], static fn (string $s): bool => $s !== '')));
    }

    /** @param array<string, mixed> $f */
    private static function label(array $f, string $id): string
    {
        $l = is_scalar($f['label'] ?? null) ? trim((string) $f['label']) : '';

        return $l !== '' ? $l : self::keys($id, $f)[0];
    }

    /** @param array<string, mixed> $f @return array<string, string> 值 => 文字 */
    private static function options(array $f): array
    {
        $out = [];
        foreach ((array) ($f['specialSettings']['options'] ?? $f['options'] ?? []) as $o) {
            if (is_array($o) && is_scalar($o['label'] ?? null) && is_scalar($o['value'] ?? $o['id'] ?? $o['label'])) {
                $out['='.($o['value'] ?? $o['id'] ?? $o['label'])] = (string) $o['label'];
            }
        }

        return $out;
    }

    /** @param array<string, true> $seen */
    private static function once(array &$seen, string $label, string $key): string
    {
        $try = isset($seen[$label]) ? $label.'（'.$key.'）' : $label;
        for ($i = 2; isset($seen[$try]); $i++) {
            $try = $label.'（'.$key.'-'.$i.'）';
        }
        $seen[$try] = true;

        return $try;
    }
}
