<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ConditionEvaluator;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（P4 审批兜底）：条件分支有没有照顾到所有情况。
 *
 * 认三种写法：
 *   1. 有「其他情况」（isDefault）；
 *   2. 两条互为反面的条件各自能单独让单据通过，比如「为空 或 不为空」「等于 A / 不等于 A」，写在同一条分支或分开写都行；
 *   3. 所有条件只看同一个数字、单选或下拉字段时，把关键值逐个代进真正的求值器，个个都有路走。
 * 其余说不准的一律当没覆盖，提示补「其他情况」。子表字段一行都没有时「为空」「不为空」都不成立，所以不算。
 */
final class BranchCoverage
{
    /** 网关代人点「启用」时带上；AI 发布、应用安装、沙箱合并和回退直接调本服务，不带，只记日志不拦 */
    public const STRICT_HEADER = 'X-Jdy2-Flow-Check';

    private const OPPOSITE = [
        'empty' => ['notEmpty'],
        'eq' => ['ne'],
        'in' => ['notIn'],
        'containsAny' => ['notIn'],
        'contains' => ['notContains'],
    ];

    private const NUMBER_OPS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between', 'empty', 'notEmpty'];

    private const CHOICE_OPS = ['eq', 'ne', 'in', 'notIn', 'empty', 'notEmpty'];

    /**
     * 启用检查用。返回要拦的原因；不是人点的启用只记日志，返回空。
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    public static function enableErrors(array $node): array
    {
        if (self::covered($node)) {
            return [];
        }
        if (request()->headers->get(self::STRICT_HEADER) !== '1') {
            Log::warning('workflow.enable_without_fallback', ['node_id' => $node['id'] ?? null]);

            return [];
        }

        return [self::message($node)];
    }

    /** @param array<string, mixed> $node */
    public static function message(array $node): string
    {
        $names = [];
        foreach (self::branches($node) as $branch) {
            $names[] = trim((string) ($branch['name'] ?? '')) ?: '未命名分支';
        }

        return '条件分支'.self::label($node)
            .($names === [] ? '' : '（里面有：'.implode('、', array_slice($names, 0, 5)).(count($names) > 5 ? ' 等' : '').'）')
            .'没有照顾到所有情况，哪一条都不符合的单据会走不下去。请在这个条件分支上点「补上其他情况」，并设好它往下怎么走，保存后再启用';
    }

    /** @param array<string, mixed> $node */
    public static function label(array $node): string
    {
        return '「'.(trim((string) ($node['name'] ?? '')) ?: '条件分支').'」';
    }

    /** @param array<string, mixed> $node */
    public static function covered(array $node): bool
    {
        $branches = self::branches($node);
        foreach ($branches as $branch) {
            if (! empty($branch['isDefault'])) {
                return true;
            }
        }

        return self::hasOppositePair($branches) || self::coveredBySampling($branches);
    }

    /** @return list<array<string, mixed>> */
    private static function branches(array $node): array
    {
        return array_values(array_filter(is_array($node['branches'] ?? null) ? $node['branches'] : [], 'is_array'));
    }

    /** @return list<array<string, mixed>> */
    private static function rules(array $branch): array
    {
        $rules = $branch['condition']['rules'] ?? null;

        return array_values(array_filter(is_array($rules) ? $rules : [], 'is_array'));
    }

    /** 能单独让分支成立的条件里，有没有一对互为反面的 */
    private static function hasOppositePair(array $branches): bool
    {
        $single = [];
        foreach ($branches as $branch) {
            $rules = self::rules($branch);
            if (count($rules) === 1 || (string) ($branch['condition']['logic'] ?? 'all') === 'any') {
                foreach ($rules as $rule) {
                    if (trim((string) ($rule['fieldId'] ?? '')) !== '' && empty($rule['isSubfield'])) {
                        $single[] = $rule;
                    }
                }
            }
        }
        foreach ($single as $a) {
            foreach ($single as $b) {
                if ((string) $a['fieldId'] !== (string) $b['fieldId']
                    || ! in_array((string) ($b['operator'] ?? ''), self::OPPOSITE[(string) ($a['operator'] ?? '')] ?? [], true)) {
                    continue;
                }
                if ($a['operator'] === 'empty') {
                    return true;
                }
                // 反面那条勾了「未填写」：没填时它不成立，要靠正面那条也勾了才接得住
                if (trim((string) ($a['value'] ?? '')) === trim((string) ($b['value'] ?? ''))
                    && empty($a['includeSubDepts']) === empty($b['includeSubDepts'])
                    && (empty($b['includeEmpty']) || ! empty($a['includeEmpty']))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function coveredBySampling(array $branches): bool
    {
        $rules = array_merge([], ...array_map(self::rules(...), $branches));
        $field = trim((string) ($rules[0]['fieldId'] ?? ''));
        $type = (string) ($rules[0]['fieldType'] ?? '');
        $number = $type === 'number';
        if ($field === '' || (! $number && ! in_array($type, ['select', 'radio'], true))) {
            return false;
        }

        $points = [];
        foreach ($rules as $rule) {
            if (trim((string) ($rule['fieldId'] ?? '')) !== $field || ! empty($rule['isSubfield'])
                || ! in_array((string) ($rule['operator'] ?? ''), $number ? self::NUMBER_OPS : self::CHOICE_OPS, true)) {
                return false;
            }
            foreach ([$rule['value'] ?? '', $rule['value2'] ?? ''] as $raw) {
                $parts = $number ? [(string) $raw] : (preg_split('/[,，]/u', (string) $raw) ?: []);
                foreach (array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== '') as $p) {
                    $points[] = $p;
                }
            }
        }

        $samples = [null];
        if ($number) {
            foreach ($points as $p) {
                if (! is_numeric($p)) {
                    return false;
                }
            }
            $sorted = array_values(array_unique(array_map('floatval', $points)));
            sort($sorted);
            foreach ($sorted as $i => $n) {
                $samples[] = $n;
                $samples[] = $i === 0 ? $n - 1 : ($n + $sorted[$i - 1]) / 2;
            }
            $samples[] = ($sorted === [] ? 0 : end($sorted)) + 1;
        } else {
            $samples = [...$samples, ...array_unique($points), "\0其他选项"];
        }

        $evaluator = new ConditionEvaluator;
        foreach ($samples as $sample) {
            $values = ApprovalFormValues::of([$field => $sample], '');
            $hit = false;
            foreach ($branches as $branch) {
                if ($evaluator->evaluateGroup((array) ($branch['condition'] ?? []), $values)['matched']) {
                    $hit = true;
                    break;
                }
            }
            if (! $hit) {
                return false;
            }
        }

        return true;
    }
}
