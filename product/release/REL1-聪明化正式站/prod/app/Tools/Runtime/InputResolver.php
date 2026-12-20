<?php

namespace App\Tools\Runtime;

use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;

/**
 * 把前端送来的原始入参（表单控件值）按 ParamSpec 规整并展平成文字；图片取成 base64。
 *
 * 表单控件值的形状（与 vueweb runtime 一致）：
 *   图片 / 文件：[{url, name, size, ...}] 或 ["https://..."] 或 "https://..."
 *   成员 / 部门：[{id, name}] / {id, name} / "张三"
 *   明细表：     [{col: v, ...}]
 *   关联记录：   {id, title/name/display} 或 [{...}]
 *   整张表单：   {fieldId: value}（可附 __labels: {fieldId: 字段名}）
 */
class InputResolver
{
    public function __construct(
        private readonly ImageFetcher $images,
        private readonly FileTextExtractor $files,
    ) {}

    /**
     * @param  array<string, mixed>  $raw  key → 控件值
     * @param  bool  $fetchImages  false = 只校验不下载（估算用）
     * @param  bool  $strict  false = 必填项没给也不报错（工作流里只试运行一个节点时，用不到的输入可以不填）
     */
    public function resolve(ToolDefinition $def, array $raw, bool $fetchImages = true, bool $strict = true): ResolvedInputs
    {
        $values = [];
        $texts = [];
        $images = [];
        $warnings = [];
        $maxImages = max(1, (int) config('tools.image.max_count', 6));
        $budget = max(1000, (int) config('tools.max_input_chars', 20000));

        foreach ($def->inputs as $spec) {
            $value = $raw[$spec->key] ?? $spec->default;
            if ($this->isEmpty($value)) {
                if ($spec->required && $strict) {
                    throw ToolException::missing($spec->label);
                }
                $values[$spec->key] = null;
                $texts[$spec->key] = '';

                continue;
            }

            if ($spec->isImage()) {
                $urls = $this->urls($value);
                if ($urls === [] && $spec->required && $strict) {
                    throw ToolException::missing($spec->label);
                }
                if ($spec->type === 'image') {
                    $urls = array_slice($urls, 0, 1);
                }
                $values[$spec->key] = $urls;
                $texts[$spec->key] = count($urls).' 张图片';
                foreach ($urls as $u) {
                    if (count($images) >= $maxImages) {
                        $warnings[] = "图片超过 {$maxImages} 张，只处理前 {$maxImages} 张";
                        break;
                    }
                    if ($fetchImages) {
                        $images[] = ['key' => $spec->key, 'label' => $spec->label] + $this->images->fetch($u);
                    } else {
                        $images[] = ['key' => $spec->key, 'label' => $spec->label, 'mime' => '', 'base64' => '', 'bytes' => 0, 'source' => $u];
                    }
                }

                continue;
            }

            if ($spec->isFile()) {
                $fileList = $this->fileList($value);
                if ($spec->type === 'file') {
                    $fileList = array_slice($fileList, 0, 1);
                }
                $values[$spec->key] = $fileList;
                if (! $fetchImages) {
                    // 估算：不下载，只报文件名
                    $texts[$spec->key] = implode('、', array_map(static fn (array $f): string => $f['name'], $fileList)) ?: '（文件）';

                    continue;
                }
                $chunks = [];
                foreach ($fileList as $f) {
                    $extracted = $this->files->extract($f);
                    if (! empty($extracted['warning'])) {
                        $warnings[] = "「{$spec->label}」{$extracted['name']}：".$extracted['warning'];
                    }
                    $body = trim((string) ($extracted['text'] ?? ''));
                    $chunks[] = $body === ''
                        ? '【文件：'.$extracted['name'].'】（无文字）'
                        : '【文件：'.$extracted['name']."】\n".$body;
                }
                $texts[$spec->key] = implode("\n\n", $chunks);

                continue;
            }

            $normalized = $this->normalize($spec, $value);
            $values[$spec->key] = $normalized;
            $texts[$spec->key] = $this->flatten($spec, $normalized);
        }

        // 总字符预算：按比例截各个长文本
        $total = array_sum(array_map('mb_strlen', $texts));
        if ($total > $budget) {
            arsort($texts);
            foreach ($texts as $k => $t) {
                if ($total <= $budget) {
                    break;
                }
                $len = mb_strlen($t);
                $cut = max(200, $len - ($total - $budget));
                if ($cut < $len) {
                    $texts[$k] = mb_substr($t, 0, $cut).'…（已截断）';
                    $total -= $len - mb_strlen($texts[$k]);
                    $warnings[] = "「{$def->input($k)?->label}」内容过长已截断";
                }
            }
            $ordered = [];
            foreach ($def->inputs as $spec) {
                $ordered[$spec->key] = $texts[$spec->key] ?? '';
            }
            $texts = $ordered;
        }

        return new ResolvedInputs($values, $texts, $images, array_values(array_unique($warnings)));
    }

    /**
     * 把一个已经有类型的值（工作流里上游节点的输出）规整并展平成文字，口径与表单入参一致。
     *
     * @return array{0: mixed, 1: string} [规整后的值, 给模型看的文字]
     */
    public function flattenValue(ParamSpec $spec, mixed $value): array
    {
        if ($this->isEmpty($value) || $spec->isImage() || $spec->isFile()) {
            return [null, ''];
        }
        $normalized = $this->normalize($spec, $value);

        return [$normalized, $this->flatten($spec, $normalized)];
    }

    private function isEmpty(mixed $v): bool
    {
        if ($v === null) {
            return true;
        }
        if (is_string($v)) {
            return trim($v) === '';
        }
        if (is_array($v)) {
            return $v === [];
        }

        return false;
    }

    /** @return list<string> */
    private function urls(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) && ! isset($value['url']) ? $value : [$value] as $item) {
            if (is_string($item)) {
                $u = trim($item);
            } elseif (is_array($item)) {
                $u = trim((string) ($item['url'] ?? $item['src'] ?? $item['path'] ?? ''));
            } else {
                continue;
            }
            if ($u !== '') {
                $out[] = $u;
            }
        }

        return $out;
    }

    /** @return list<array{name: string, url: string}> */
    private function fileList(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) && ! isset($value['url']) ? $value : [$value] as $item) {
            if (is_string($item)) {
                $out[] = ['name' => basename(parse_url($item, PHP_URL_PATH) ?: $item), 'url' => $item];
            } elseif (is_array($item)) {
                $url = (string) ($item['url'] ?? '');
                if ($url === '') {
                    continue;
                }
                $out[] = ['name' => (string) ($item['name'] ?? basename(parse_url($url, PHP_URL_PATH) ?: $url)), 'url' => $url];
            }
        }

        return $out;
    }

    private function normalize(ParamSpec $spec, mixed $value): mixed
    {
        return match ($spec->type) {
            'number' => is_numeric($value) ? $value + 0 : (is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE)),
            'boolean' => is_bool($value) ? $value : in_array(strtolower(trim((string) (is_scalar($value) ? $value : '1'))), ['1', 'true', 'yes', '是', 'y'], true),
            'multi_enum' => array_values(array_map(static fn ($v): string => is_array($v) ? (string) ($v['label'] ?? $v['value'] ?? '') : (string) $v, is_array($value) ? $value : [$value])),
            'member', 'department' => $this->names($value),
            'record' => $this->names($value),
            'table' => array_values(array_filter(is_array($value) ? $value : [], 'is_array')),
            'json' => is_array($value) ? $value : ['value' => $value],
            default => is_scalar($value) ? (string) $value : (is_array($value) && isset($value['label']) ? (string) $value['label'] : json_encode($value, JSON_UNESCAPED_UNICODE)),
        };
    }

    /** 成员 / 部门 / 关联记录 → 显示名列表 */
    private function names(mixed $value): array
    {
        $items = is_array($value) && ! $this->isAssoc($value) ? $value : [$value];
        $out = [];
        foreach ($items as $it) {
            if (is_array($it)) {
                $n = $it['name'] ?? $it['display_name'] ?? $it['title'] ?? $it['label'] ?? $it['display'] ?? $it['id'] ?? null;
                if ($n !== null && $n !== '') {
                    $out[] = (string) $n;
                }
            } elseif (is_scalar($it) && trim((string) $it) !== '') {
                $out[] = (string) $it;
            }
        }

        return $out;
    }

    private function isAssoc(array $a): bool
    {
        return $a !== [] && array_keys($a) !== range(0, count($a) - 1);
    }

    private function flatten(ParamSpec $spec, mixed $v): string
    {
        return match ($spec->type) {
            'boolean' => $v ? '是' : '否',
            'multi_enum', 'member', 'department', 'record' => implode('、', $v),
            'table' => $this->flattenTable($spec, $v),
            'json' => $this->flattenRecord($v),
            default => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE),
        };
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function flattenTable(ParamSpec $spec, array $rows): string
    {
        if ($rows === []) {
            return '（空）';
        }
        $labels = [];
        foreach ($spec->item as $col) {
            $labels[$col->key] = $col->label;
        }
        $lines = [];
        foreach (array_slice($rows, 0, 200) as $i => $row) {
            $cells = [];
            foreach ($row as $k => $val) {
                if (str_starts_with((string) $k, '__')) {
                    continue;
                }
                $cells[] = ($labels[$k] ?? $k).'：'.$this->scalar($val);
            }
            $lines[] = ($i + 1).'. '.implode('；', $cells);
        }
        if (count($rows) > 200) {
            $lines[] = '…（共 '.count($rows).' 行，仅列出前 200 行）';
        }

        return implode("\n", $lines);
    }

    /** @param  array<string, mixed>  $record */
    private function flattenRecord(array $record): string
    {
        $labels = is_array($record['__labels'] ?? null) ? $record['__labels'] : [];
        $lines = [];
        foreach ($record as $k => $val) {
            if (str_starts_with((string) $k, '__') || $this->isEmpty($val)) {
                continue;
            }
            $lines[] = ($labels[$k] ?? $k).'：'.$this->scalar($val);
        }

        return $lines === [] ? '（空）' : implode("\n", $lines);
    }

    private function scalar(mixed $val): string
    {
        if (is_bool($val)) {
            return $val ? '是' : '否';
        }
        if (is_scalar($val) || $val === null) {
            return (string) $val;
        }
        if (is_array($val)) {
            // 文件 / 图片 / 成员数组 → 名称
            $names = [];
            foreach ($val as $it) {
                if (is_array($it)) {
                    $names[] = (string) ($it['name'] ?? $it['label'] ?? $it['title'] ?? $it['url'] ?? json_encode($it, JSON_UNESCAPED_UNICODE));
                } else {
                    $names[] = (string) $it;
                }
            }

            return implode('、', $names);
        }

        return json_encode($val, JSON_UNESCAPED_UNICODE) ?: '';
    }
}
