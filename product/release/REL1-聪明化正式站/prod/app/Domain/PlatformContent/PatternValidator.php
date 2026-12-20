<?php

namespace App\Domain\PlatformContent;

use App\Models\AiPattern;
use InvalidArgumentException;

/**
 * 模式库（审批流 / 打印骨架）的 JSON 校验。AiPatternSeeder 写库前与平台后台保存时用的是同一份（A4 §2.5「复用 seeder 的校验」）。
 *
 * 词汇表照 PatternCatalog 头注释与 ApprovalFlowBuilder / PrintTemplateBuilder 实际认得的取值：
 *   审批：settings.revokeRule ∈ none|before_approve|any；steps[].type ∈ approval|threshold；
 *         approval.approver ∈ initiator|form_member|form_member2|dept_leader:1..10；strategy ∈ all|any|order；
 *         threshold.branches[] = {name, operator, thresholdIndex, steps[]}（steps 只能是 approval）。
 *   打印：cols / colsMm 列宽数组；blocks[].type ∈ PrintTemplateBuilder 的 match 分支。
 * 校验不通过的骨架生成时会被构建器悄悄退化（审批人退回主管、未知区块被丢掉），所以在保存时就拦下。
 */
final class PatternValidator
{
    public const KINDS = [AiPattern::KIND_APPROVAL_FLOW, AiPattern::KIND_PRINT_TEMPLATE];

    public const REVOKE_RULES = ['none', 'before_approve', 'any'];

    public const STRATEGIES = ['all', 'any', 'order'];

    public const OPERATORS = ['gte', 'gt', 'lte', 'lt', 'eq', 'neq'];

    public const PRINT_BLOCKS = [
        'title', 'header_pairs', 'subform_table', 'footer_block', 'signature_row', 'spacer',
        'static_text', 'column_fields', 'label_rows', 'checkbox_row', 'grid',
    ];

    public const MAX_JSON_BYTES = 65535;

    /**
     * 整条记录（入库字段）的校验。
     *
     * @param  array<string, mixed>  $row  kind, code, name, category, description, skeleton_json, param_schema, keywords, sort_order, is_active
     * @return list<string> 错误列表（空 = 通过）
     */
    public static function errors(array $row): array
    {
        $e = [];
        $kind = $row['kind'] ?? null;
        if (! in_array($kind, self::KINDS, true)) {
            $e[] = 'kind 只能是 approval_flow（审批流）或 print_template（打印骨架）';
        }
        $code = $row['code'] ?? null;
        if (! is_string($code) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $code) !== 1) {
            $e[] = 'code 须为小写字母开头的 2–64 位小写字母、数字、下划线';
        }
        $name = $row['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
            $e[] = 'name 必填，不超过 128 字';
        }
        if (isset($row['category']) && (! is_string($row['category']) || preg_match('/^[a-z0-9_]{1,64}$/', $row['category']) !== 1)) {
            $e[] = 'category 须为 1–64 位小写字母、数字、下划线';
        }
        if (isset($row['description']) && (! is_string($row['description']) || mb_strlen($row['description']) > 512)) {
            $e[] = 'description 不超过 512 字';
        }
        if (isset($row['keywords'])) {
            $kw = $row['keywords'];
            if (! is_array($kw) || ! array_is_list($kw) || count($kw) > 20) {
                $e[] = 'keywords 须为不超过 20 个的字符串数组';
            } else {
                foreach ($kw as $w) {
                    if (! is_string($w) || trim($w) === '' || mb_strlen($w) > 32) {
                        $e[] = 'keywords 里每个关键词 1–32 字';
                        break;
                    }
                }
            }
        }
        if (isset($row['sort_order']) && (! is_int($row['sort_order']) || $row['sort_order'] < 0 || $row['sort_order'] > 100000)) {
            $e[] = 'sort_order 须为 0–100000 的整数';
        }
        if (array_key_exists('param_schema', $row) && $row['param_schema'] !== null && ! self::isObject($row['param_schema'])) {
            $e[] = 'param_schema 须为 JSON 对象或留空';
        }

        $skeleton = $row['skeleton_json'] ?? null;
        if (! self::isObject($skeleton) || $skeleton === []) {
            $e[] = 'skeleton_json 须为非空 JSON 对象';

            return $e;
        }
        if (strlen((string) json_encode($skeleton, JSON_UNESCAPED_UNICODE)) > self::MAX_JSON_BYTES) {
            $e[] = 'skeleton_json 太大（上限 64KB）';

            return $e;
        }
        if ($kind === AiPattern::KIND_APPROVAL_FLOW) {
            array_push($e, ...self::approvalErrors($skeleton));
        } elseif ($kind === AiPattern::KIND_PRINT_TEMPLATE) {
            array_push($e, ...self::printErrors($skeleton));
        }

        return $e;
    }

    /** @param array<string, mixed> $row */
    public static function assertValid(array $row): void
    {
        $errors = self::errors($row);
        if ($errors !== []) {
            throw new InvalidArgumentException('模式「'.($row['code'] ?? '?').'」不合法：'.implode('；', $errors));
        }
    }

    /** @return list<string> */
    public static function approvalErrors(array $s): array
    {
        $e = [];
        if (isset($s['settings'])) {
            if (! self::isObject($s['settings'])) {
                $e[] = 'settings 须为对象';
            } elseif (isset($s['settings']['revokeRule']) && ! in_array($s['settings']['revokeRule'], self::REVOKE_RULES, true)) {
                $e[] = 'settings.revokeRule 只能是 '.implode(' / ', self::REVOKE_RULES);
            }
        }
        $steps = $s['steps'] ?? null;
        if (! is_array($steps) || ! array_is_list($steps) || $steps === []) {
            $e[] = 'steps 须为非空数组';

            return $e;
        }
        if (count($steps) > 20) {
            $e[] = 'steps 最多 20 步';
        }
        foreach ($steps as $i => $step) {
            array_push($e, ...self::stepErrors($step, 'steps['.$i.']', true));
        }

        return $e;
    }

    /** @return list<string> */
    private static function stepErrors(mixed $step, string $at, bool $allowThreshold): array
    {
        if (! self::isObject($step)) {
            return [$at.' 须为对象'];
        }
        $e = [];
        $type = $step['type'] ?? null;
        if (! is_string($step['name'] ?? null) || trim($step['name']) === '' || mb_strlen($step['name']) > 64) {
            $e[] = $at.'.name 必填，不超过 64 字';
        }
        if ($type === 'approval') {
            $approver = $step['approver'] ?? null;
            if (! is_string($approver) || ! (in_array($approver, ['initiator', 'form_member', 'form_member2'], true)
                || preg_match('/^dept_leader:([1-9]|10)$/', $approver) === 1)) {
                $e[] = $at.'.approver 只能是 initiator / form_member / form_member2 / dept_leader:1–10';
            }
            if (isset($step['strategy']) && ! in_array($step['strategy'], self::STRATEGIES, true)) {
                $e[] = $at.'.strategy 只能是 '.implode(' / ', self::STRATEGIES);
            }
        } elseif ($type === 'threshold' && $allowThreshold) {
            $branches = $step['branches'] ?? null;
            if (! is_array($branches) || ! array_is_list($branches) || $branches === [] || count($branches) > 10) {
                $e[] = $at.'.branches 须为 1–10 个分支';
            } else {
                foreach ($branches as $j => $b) {
                    $bat = $at.'.branches['.$j.']';
                    if (! self::isObject($b)) {
                        $e[] = $bat.' 须为对象';

                        continue;
                    }
                    if (! is_string($b['name'] ?? null) || trim($b['name']) === '') {
                        $e[] = $bat.'.name 必填';
                    }
                    if (isset($b['operator']) && ! in_array($b['operator'], self::OPERATORS, true)) {
                        $e[] = $bat.'.operator 只能是 '.implode(' / ', self::OPERATORS);
                    }
                    if (isset($b['thresholdIndex']) && (! is_int($b['thresholdIndex']) || $b['thresholdIndex'] < 0 || $b['thresholdIndex'] > 9)) {
                        $e[] = $bat.'.thresholdIndex 须为 0–9 的整数';
                    }
                    $inner = $b['steps'] ?? null;
                    if (! is_array($inner) || ! array_is_list($inner) || $inner === []) {
                        $e[] = $bat.'.steps 须为非空数组';

                        continue;
                    }
                    foreach ($inner as $k => $st) {
                        array_push($e, ...self::stepErrors($st, $bat.'.steps['.$k.']', false));
                    }
                }
            }
        } else {
            $e[] = $at.'.type 只能是 approval'.($allowThreshold ? ' / threshold' : '（分支里不能再嵌分支）');
        }

        return $e;
    }

    /** @return list<string> */
    public static function printErrors(array $s): array
    {
        $e = [];
        $cols = $s['colsMm'] ?? $s['cols'] ?? null;
        if (! is_array($cols) || ! array_is_list($cols) || $cols === [] || count($cols) > 24) {
            $e[] = 'cols（或 colsMm）须为 1–24 个列宽';
        } else {
            foreach ($cols as $w) {
                if (! is_int($w) && ! is_float($w) || $w <= 0 || $w > 2000) {
                    $e[] = '列宽须为 0–2000 之间的数字';
                    break;
                }
            }
        }
        if (isset($s['paper'])) {
            if (! self::isObject($s['paper'])) {
                $e[] = 'paper 须为对象';
            } elseif (isset($s['paper']['orientation']) && ! in_array($s['paper']['orientation'], ['portrait', 'landscape'], true)) {
                $e[] = 'paper.orientation 只能是 portrait / landscape';
            }
        }
        if (isset($s['printOptions']) && ! self::isObject($s['printOptions'])) {
            $e[] = 'printOptions 须为对象';
        }
        if (isset($s['borders']) && $s['borders'] !== 'all') {
            $e[] = 'borders 只能是 all 或不写';
        }
        $blocks = $s['blocks'] ?? null;
        if (! is_array($blocks) || ! array_is_list($blocks) || $blocks === []) {
            $e[] = 'blocks 须为非空数组';

            return $e;
        }
        if (count($blocks) > 60) {
            $e[] = 'blocks 最多 60 个';
        }
        foreach ($blocks as $i => $b) {
            $at = 'blocks['.$i.']';
            if (! self::isObject($b)) {
                $e[] = $at.' 须为对象';

                continue;
            }
            if (! in_array($b['type'] ?? null, self::PRINT_BLOCKS, true)) {
                $e[] = $at.'.type 只能是 '.implode(' / ', self::PRINT_BLOCKS);

                continue;
            }
            if ($b['type'] === 'signature_row' && isset($b['labels'])) {
                $labels = $b['labels'];
                if (! is_array($labels) || ! array_is_list($labels) || count($labels) > 12) {
                    $e[] = $at.'.labels 须为不超过 12 个的字符串数组';
                } else {
                    foreach ($labels as $l) {
                        if (! is_string($l) || mb_strlen($l) > 32) {
                            $e[] = $at.'.labels 每项须为不超过 32 字的文字';
                            break;
                        }
                    }
                }
            }
            if ($b['type'] === 'header_pairs' && isset($b['columns']) && (! is_int($b['columns']) || $b['columns'] < 1 || $b['columns'] > 6)) {
                $e[] = $at.'.columns 须为 1–6 的整数';
            }
        }

        return $e;
    }

    /** JSON 对象（PHP 关联数组；空数组也算） */
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || ! array_is_list($v));
    }
}
