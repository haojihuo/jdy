<?php

namespace App\Survey;

/**
 * 答案 → 可读文本（答卷明细 / Excel 导出共用）。
 */
final class AnswerFormatter
{
    /**
     * @param  array<string, mixed>  $question
     * @param  array<string, string>  $others  该题的「其他」填写
     */
    public static function toText(array $question, mixed $value, array $others = []): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        $type = $question['type'];
        // 改过题型的问卷，旧答案和现在的题型对不上（多选的数组遇到单选）：按样子给文字，不能报错
        if (! AnswerShape::fits($type, $value)) {
            return self::loose($question, $value);
        }
        $optLabel = self::labelMap($question['options'] ?? []);
        $rowLabel = self::labelMap($question['rows'] ?? []);
        $withOther = function (string $optId) use ($optLabel, $others): string {
            $label = $optLabel[$optId] ?? $optId;
            if (isset($others[$optId]) && $others[$optId] !== '') {
                $label .= '（'.$others[$optId].'）';
            }

            return $label;
        };

        switch ($type) {
            case QuestionType::RADIO:
            case QuestionType::SELECT:
            case QuestionType::JUDGE:
            case QuestionType::SCALE:
                return $withOther((string) $value);
            case QuestionType::NUMBER:
                return (string) $value.(string) ($question['props']['unit'] ?? '');
            case QuestionType::BLANK:
                $parts = [];
                foreach ($question['rows'] ?? [] as $r) {
                    if (isset($value[$r['id']]) && $value[$r['id']] !== '') {
                        $parts[] = $r['label'].'：'.$value[$r['id']];
                    }
                }

                return implode('；', $parts);
            case QuestionType::SIGNATURE:
                return '已签名';
            case QuestionType::CHECKBOX:
                return implode('；', array_map($withOther, (array) $value));
            case QuestionType::RATING:
                return (string) $value.' / '.($question['props']['max'] ?? 5);
            case QuestionType::NPS:
            case QuestionType::SLIDER:
                return (string) $value.(string) ($question['props']['unit'] ?? '');
            case QuestionType::MATRIX_RADIO:
                $parts = [];
                foreach ((array) $value as $rid => $cid) {
                    $parts[] = ($rowLabel[$rid] ?? $rid).'：'.($optLabel[$cid] ?? $cid);
                }

                return implode('；', $parts);
            case QuestionType::MATRIX_CHECKBOX:
                $parts = [];
                foreach ((array) $value as $rid => $cids) {
                    $parts[] = ($rowLabel[$rid] ?? $rid).'：'.implode('/', array_map(fn ($c) => $optLabel[$c] ?? $c, (array) $cids));
                }

                return implode('；', $parts);
            case QuestionType::SORT:
                $i = 0;

                return implode(' > ', array_map(function ($rid) use ($rowLabel, &$i) {
                    $i++;

                    return $rowLabel[$rid] ?? $rid;
                }, (array) $value));
            case QuestionType::FILE:
                return implode('；', array_map(fn ($f) => is_array($f) ? (string) ($f['name'] ?? $f['file_id'] ?? '') : (string) $f, (array) $value));
            case QuestionType::CONTACT:
                $names = ['name' => '姓名', 'phone' => '手机', 'email' => '邮箱', 'company' => '单位'];
                $parts = [];
                foreach ((array) $value as $k => $v) {
                    $parts[] = ($names[$k] ?? $k).'：'.$v;
                }

                return implode('；', $parts);
            default:
                return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * 不管题型，把答案变成能看的文字：认得的选项 / 行编号换成文字，附件给文件名。
     *
     * @param  array<string, mixed>  $question
     */
    public static function loose(array $question, mixed $value): string
    {
        $label = self::labelMap([...($question['options'] ?? []), ...($question['rows'] ?? [])]);
        $text = function (mixed $v) use (&$text, $label): string {
            if (! is_array($v)) {
                return is_scalar($v) ? ($label[(string) $v] ?? (string) $v) : '';
            }
            if (isset($v['file_id'])) {
                return (string) ($v['name'] ?? $v['file_id']);
            }
            $parts = [];
            foreach ($v as $k => $x) {
                $t = $text($x);
                if ($t !== '') {
                    $parts[] = array_is_list($v) ? $t : ($label[(string) $k] ?? $k).'：'.$t;
                }
            }

            return implode('；', $parts);
        };

        return $text($value);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string>
     */
    public static function labelMap(array $items): array
    {
        $map = [];
        foreach ($items as $it) {
            $map[(string) $it['id']] = (string) $it['label'];
        }

        return $map;
    }
}
