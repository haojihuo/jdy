<?php

namespace App\Domain\Expert;

use App\Domain\Requirements\TypeGuess;
use App\Models\AiGenSession;
use WeakMap;

/**
 * 需求理解、目录规划阶段用的附件概要：每份附件有哪些工作表、哪些列、什么类型、几个样例。
 *
 * 列名排在最前面、最后才舍得丢：这两个阶段要靠它决定建哪些表单。放不下时先省样例，
 * 还放不下就每份附件各占一份额度，不让第一份大表把后面的全挤掉。
 *
 * 输出是外来内容，调用方负责包进「不可信数据」标签（见 GenericMode::dataBlock）。
 */
final class AttachmentBrief
{
    private const MAX_SHEETS = 20;

    private const MAX_COLUMNS = 60;

    private const MAX_SAMPLES = 3;

    private const SAMPLE_CHARS = 12;

    /** 按模块规划目录时，同一份概要要拼二十几次，而整张表的数据可能有几 MB */
    private static ?WeakMap $cache = null;

    /** @param  array<int, mixed>  $digests  SessionContext::attachmentsDigest 的结果 */
    public static function text(AiGenSession $session, array $digests, int $limit): string
    {
        $signature = $limit.'|'.md5((string) json_encode($digests));
        self::$cache ??= new WeakMap;

        if ((self::$cache[$session]['signature'] ?? null) === $signature) {
            return self::$cache[$session]['text'];
        }

        $text = self::fit(self::collect($digests, app(SessionContextBridge::class)->attachmentTables($session)), $limit);
        self::$cache[$session] = ['signature' => $signature, 'text' => $text];

        return $text;
    }

    /**
     * 识别摘要和程序读出来的表格按附件对到一起；表格以程序读的为准。
     *
     * @return array<int, array<string, mixed>>
     */
    private static function collect(array $digests, array $tables): array
    {
        $files = [];

        foreach ($digests as $i => $digest) {
            if (is_array($digest)) {
                $files[(string) ($digest['id'] ?? 'x'.$i)] = [
                    'filename' => (string) ($digest['filename'] ?? ''),
                    'sheets' => self::digestSheets((array) ($digest['tables'] ?? [])),
                ] + $digest;
            }
        }

        foreach ($tables as $table) {
            $id = (string) $table['attachment_id'];
            $files[$id] ??= ['filename' => $table['filename'], 'summary' => $table['summary'], 'sheets' => []];

            if ($table['sheets'] !== []) {
                $files[$id]['sheets'] = $table['sheets'];
            }

            if ($table['forms'] !== []) {
                $files[$id]['forms'] = $table['forms'];
            }
        }

        return array_values($files);
    }

    private static function fit(array $files, int $limit): string
    {
        foreach ([true, false] as $samples) {
            $parts = array_map(static fn (array $f): string => self::describe($f, $samples), $files);
            $text = implode("\n", $parts);

            if (mb_strlen($text) <= $limit) {
                return $text;
            }
        }

        $mark = '……（已截断）';
        // 短的没用完的额度让给长的
        usort($parts, static fn (string $a, string $b): int => mb_strlen($a) <=> mb_strlen($b));
        $left = $limit;

        foreach ($parts as $i => $part) {
            $share = max(1, intdiv($left, count($parts) - $i) - mb_strlen($mark) - 1);
            $parts[$i] = mb_strlen($part) > $share ? mb_substr($part, 0, $share).$mark : $part;
            $left -= mb_strlen($parts[$i]) + 1;
        }

        return implode("\n", $parts);
    }

    private static function describe(array $file, bool $samples): string
    {
        $lines = ['- 附件「'.$file['filename'].'」'];

        foreach (array_slice($file['sheets'] ?? [], 0, self::MAX_SHEETS) as $sheet) {
            $columns = array_map(static fn (array $c): string => self::column($c, $samples), array_slice($sheet['columns'] ?? [], 0, self::MAX_COLUMNS));

            if ($columns !== []) {
                $rows = (int) ($sheet['row_count'] ?? 0);
                $lines[] = '  工作表「'.($sheet['name'] ?? '').'」'.($rows > 0 ? "（{$rows} 行）" : '').'的列：'.implode('、', $columns);
            }
        }

        foreach (is_array($file['forms'] ?? null) ? $file['forms'] : [] as $form) {
            $fields = [];

            foreach (array_slice(is_array($form['fields'] ?? null) ? $form['fields'] : [], 0, self::MAX_COLUMNS) as $field) {
                $name = self::word(is_array($field) ? ($field['name'] ?? '') : $field, 30);
                $type = is_array($field) ? self::word($field['type'] ?? '', 10) : '';

                if ($name !== '') {
                    $fields[] = $name.($type !== '' ? "（{$type}）" : '');
                }
            }

            $name = self::word(is_array($form) ? ($form['name'] ?? '') : $form, 40);

            if ($name !== '' || $fields !== []) {
                $lines[] = '  单据「'.$name.'」'.($fields !== [] ? '的栏目：'.implode('、', $fields) : '');
            }
        }

        $summary = trim((string) (is_scalar($file['summary'] ?? null) ? $file['summary'] : ''));

        if ($summary !== '') {
            $lines[] = '  说明：'.$summary;
        }

        foreach (['flows' => '流程', 'pages' => '页面要素', 'notes' => '要点'] as $kind => $label) {
            $items = [];

            foreach (array_slice(is_array($file[$kind] ?? null) ? $file[$kind] : [], 0, 30) as $item) {
                $detail = is_array($item) ? array_filter((array) ($item['steps'] ?? $item['elements'] ?? []), 'is_scalar') : [];
                $items[] = self::word(is_array($item) ? ($item['name'] ?? $item['title'] ?? '') : $item, 200)
                    .($detail !== [] ? '：'.implode(' → ', array_map('strval', array_slice($detail, 0, 20))) : '');
            }

            if (($items = array_filter($items)) !== []) {
                $lines[] = "  {$label}：".implode('；', $items);
            }
        }

        return implode("\n", $lines);
    }

    private static function column(array $column, bool $samples): string
    {
        $guess = $column['type_guess'] ?? null;
        $notes = is_string($guess) ? [TypeGuess::label($guess)] : [];
        // 姓名、手机号这类只给列名和类型，不给真实内容
        $values = $samples && is_string($guess) && ! TypeGuess::isPersonal($guess) ? (array) ($column['samples'] ?? []) : [];

        if ($values !== []) {
            $notes[] = '如 '.implode('/', array_map(static fn ($v): string => self::word($v, self::SAMPLE_CHARS), array_slice($values, 0, self::MAX_SAMPLES)))
                // 不说总数的话，模型会把几个样例当成全部取值讲给用户听
                .(($kinds = (int) ($column['distinct_count'] ?? 0)) > self::MAX_SAMPLES ? " 等 {$kinds} 种" : '');
        }

        return self::word($column['name'] ?? '', 30).($notes !== [] ? '（'.implode('，', $notes).'）' : '');
    }

    /**
     * 没有程序读出来的表格时，用识别摘要里的列名。
     *
     * @return array<int, array{name: string, columns: array<int, array{name: string}>}>
     */
    private static function digestSheets(array $tables): array
    {
        $sheets = [];

        foreach ($tables as $table) {
            if (is_array($table)) {
                $names = array_filter((array) ($table['columns'] ?? []), 'is_scalar');
                $sheets[] = ['name' => self::word($table['name'] ?? '', 40), 'columns' => array_map(static fn ($n): array => ['name' => (string) $n], array_values($names))];
            }
        }

        return $sheets;
    }

    private static function word(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), 0, $max) : '';
    }
}
