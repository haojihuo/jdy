<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;

/**
 * 单据生成规则改前改后差了什么，用业务话说（ChangeDiff 的一段、CapabilityGaps 判「自动生成这次配上了没有」都看它）。
 * kind：added / changed / removed（ChangeDiff 里加前缀 doc_rule_）。
 */
final class DocRuleDiff
{
    /** 比内容时不看的键（给人看的说明、来历） */
    private const IGNORE = ['left_blank', 'origin', 'reason', 'name', '__touched', 'pending'];

    /** @return list<array{kind: string, text: string, names: list<string>, ref: string, source: string, target: string}> */
    public static function items(Blueprint $before, Blueprint $after): array
    {
        $old = self::byKey($before);
        $new = self::byKey($after);
        $out = [];

        foreach ($new as $key => $rule) {
            $names = [DocRules::formName($after, (string) $rule['source']), DocRules::formName($after, (string) $rule['target'])];
            $base = ['names' => $names, 'ref' => 'doc_rule:'.$key, 'source' => (string) $rule['source'], 'target' => (string) $rule['target']];
            // 还没配上的（目标有必填项生成时填不了）：不算配上，单独一类，说清缺什么
            if ($rule['missing'] !== [] && (! isset($old[$key]) || self::content($old[$key]) !== self::content($rule))) {
                $out[] = $base + ['kind' => 'unready', 'text' => DocRules::describe($after, $rule)];

                continue;
            }
            if (! isset($old[$key])) {
                $out[] = $base + ['kind' => 'added', 'text' => '新增自动生成单据：'.DocRules::describe($after, $rule)];

                continue;
            }
            if (self::content($old[$key]) !== self::content($rule)) {
                $out[] = $base + ['kind' => 'changed', 'text' => '自动生成单据改为：'.DocRules::describe($after, $rule)];
            }
        }

        foreach ($old as $key => $rule) {
            if (! isset($new[$key])) {
                $out[] = [
                    'kind' => 'removed',
                    'text' => '不再自动生成：'.DocRules::formName($before, (string) $rule['source']).' → '.DocRules::formName($before, (string) $rule['target']).'。',
                    'names' => [DocRules::formName($before, (string) $rule['source']), DocRules::formName($before, (string) $rule['target'])],
                    'ref' => 'doc_rule:'.$key,
                    'source' => (string) $rule['source'],
                    'target' => (string) $rule['target'],
                ];
            }
        }

        return $out;
    }

    /** 规则是按业务推断出来的（不是客户在对话里要的） */
    public static function inferred(Blueprint $bp, string $ref): bool
    {
        $rule = self::byKey($bp)[substr($ref, strlen('doc_rule:'))] ?? null;

        return $rule !== null && ($rule['origin'] ?? '') === 'inferred';
    }

    /** 客户看得出的变化：什么时候生成、什么条件、存草稿还是提交、一条还是按行、哪些不带（自动对齐的对应项不算） */
    public static function meaningChanged(Blueprint $before, Blueprint $after, string $ref): bool
    {
        $key = substr($ref, strlen('doc_rule:'));
        $old = self::byKey($before)[$key] ?? null;
        $new = self::byKey($after)[$key] ?? null;
        if ($old === null || $new === null) {
            return true;
        }
        $pick = static function (array $r): string {
            $meaning = array_intersect_key($r, array_flip(self::MEANING));
            // 对话里点名带的项（by=chat）算；字段变了自动重新对上的（by=auto）不算
            foreach (['mappings', 'subforms'] as $k) {
                $meaning[$k] = array_values(array_filter(is_array($r[$k] ?? null) ? $r[$k] : [], static fn ($m): bool => is_array($m) && ($m['by'] ?? '') === 'chat'));
            }

            return (string) json_encode(self::canon($meaning), JSON_UNESCAPED_UNICODE);
        };

        return $pick($old) !== $pick($new);
    }

    /** 客户能说出来的那几项 */
    private const MEANING = ['trigger', 'wanted_auto', 'split', 'row_subform', 'conditions', 'submit_mode', 'no_carry', 'writebacks', 'missing', 'left_blank'];

    /** @return array<string, array<string, mixed>> */
    private static function byKey(Blueprint $bp): array
    {
        $out = [];
        foreach (DocRules::all($bp) as $rule) {
            $rule = DocRules::normalize($bp, $rule);
            $out[$rule['key']] = $rule;
        }

        return $out;
    }

    /** @param array<string, mixed> $rule */
    private static function content(array $rule): string
    {
        return (string) json_encode(self::canon(array_diff_key($rule, array_flip(self::IGNORE))), JSON_UNESCAPED_UNICODE);
    }

    /**
     * 键排好序再比：库里读回来的 JSON（MySQL 按键长排序）和补丁器重建的规则键顺序不同，
     * 内容一样也会被当成「改了」——复测 M2 会话 40 改看板，回复里列出库里早有的推断规则。
     */
    private static function canon(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canon(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
