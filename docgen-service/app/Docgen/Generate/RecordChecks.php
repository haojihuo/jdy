<?php

namespace App\Docgen\Generate;

use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleValidator;

/**
 * 对着一条来源记录的主表值做的几样检查：生成条件满不满足、必须有值的字段有没有空着、成员字段里选的是谁。
 * 不碰数据库、不调接口。规则里只有「等于 / 不等于 / 为空 / 不为空」四种比较，不执行用户写的任何代码。
 */
final class RecordChecks
{
    public function __construct(private readonly ValueMapper $mapper) {}

    /**
     * 生成条件：全部满足才算满足。条件里的字段在表单里找不到了，按不满足算（不生成比乱生成稳妥）。
     *
     * @param  list<array{field: string, op: string, value: string}>  $conditions
     * @param  array<string, mixed>  $rootValues
     */
    public function conditionsMet(array $conditions, FieldCatalog $src, array $rootValues): bool
    {
        foreach ($conditions as $c) {
            $field = $src->get($c['field']);
            if ($field === null) {
                return false;
            }
            $raw = $this->mapper->read($rootValues, $field);
            $ok = match ($c['op']) {
                'empty' => $this->mapper->isEmpty($raw),
                'not_empty' => ! $this->mapper->isEmpty($raw),
                'eq' => $this->same($raw, $c['value'], $field['type']),
                'ne' => ! $this->same($raw, $c['value'], $field['type']),
                'gt', 'gte', 'lt', 'lte' => $this->ordered($raw, $c['op'], $c['value']),
                default => false,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * 必须有值的字段里，哪些是空的（返回字段的名称）。字段在表单里找不到了也算空。
     *
     * @param  list<string>  $required  字段 id
     * @param  array<string, mixed>  $rootValues
     * @return list<string>
     */
    public function emptyRequired(array $required, FieldCatalog $src, array $rootValues): array
    {
        $empty = [];
        foreach ($required as $id) {
            $field = $src->get($id);
            if ($field === null) {
                $empty[] = '（已经不在表单里的字段）';
            } elseif ($this->mapper->isEmpty($this->mapper->read($rootValues, $field))) {
                $empty[] = $field['label'];
            }
        }

        return array_values(array_unique($empty));
    }

    /**
     * 成员字段里选的人。平台的成员选择器单选存一个 {id, name}，多选存它的列表，老数据可能只有一个数；
     * 里面的 id 是组织成员号（iam_user.id），不是平台用户号——只有明写了 user_id 的才是平台用户号。
     * 和上游 workflow-service ApproverResolver::fromMemberField 的认法一致。
     *
     * @return list<array{0: 'platform'|'org', 1: int}>
     */
    public function memberRefs(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        $items = is_array($raw) && ! array_is_list($raw) ? [$raw] : (is_array($raw) ? $raw : [$raw]);
        $refs = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                if (isset($item['user_id']) && is_numeric($item['user_id']) && (int) $item['user_id'] > 0) {
                    $refs['platform:'.(int) $item['user_id']] = ['platform', (int) $item['user_id']];
                } elseif (isset($item['iam_user_id']) && is_numeric($item['iam_user_id']) && (int) $item['iam_user_id'] > 0) {
                    $refs['org:'.(int) $item['iam_user_id']] = ['org', (int) $item['iam_user_id']];
                } elseif (isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0) {
                    $refs['org:'.(int) $item['id']] = ['org', (int) $item['id']];
                }
            } elseif (is_numeric($item) && (int) $item > 0) {
                $refs['org:'.(int) $item] = ['org', (int) $item];
            }
        }

        return array_values($refs);
    }

    /** 数字字段和一个固定的数比大小。字段空着、不是数字：不满足（不生成比乱生成稳妥） */
    private function ordered(mixed $raw, string $op, string $expected): bool
    {
        if (is_bool($raw) || ! is_scalar($raw) || ! is_numeric(trim((string) $raw)) || ! is_numeric(trim($expected))) {
            return false;
        }
        $a = (float) trim((string) $raw);
        $b = (float) trim($expected);

        return match ($op) {
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            'lte' => $a <= $b,
            default => false,
        };
    }

    /** 一个字段的值是不是「等于」规则里写的那个值。数字类字段按数字比（7 = 7.0），别的一律按原文比（007、身份证号、卡号不能认错） */
    private function same(mixed $raw, string $expected, string $type): bool
    {
        // 选项类的值个别地方存成 {label, value}；只有一个元素的列表按那一个元素比
        if (is_array($raw)) {
            if (isset($raw['value']) && is_scalar($raw['value'])) {
                $raw = $raw['value'];
            } elseif (array_is_list($raw) && count($raw) === 1 && is_scalar($raw[0])) {
                $raw = $raw[0];
            } else {
                return false;
            }
        }
        if ($raw === null || is_bool($raw) || ! is_scalar($raw)) {
            return false;
        }
        $text = trim((string) $raw);
        $expected = trim($expected);
        if (in_array($type, RuleValidator::NUMERIC, true) && $text !== '' && is_numeric($text) && is_numeric($expected)) {
            return (float) $text === (float) $expected;
        }

        return $text === $expected;
    }
}
