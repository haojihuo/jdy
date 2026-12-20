<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 「先分派后整改」「整改完要复查」这类处理步骤：光把步骤插进去，审批人到了那一步什么都填不了，等于只做了一半
 * （复测 R1）。这里按步骤名认出分派 / 整改 / 复查，给还没配过可填项的步骤补上单据里对得上的那几项：
 *   分派 → 负责人、期限；整改 → 整改说明、整改照片；复查 → 复查结论。
 * 只用单据里已有的字段，不替用户新建；对不上的照实列进 missing，回复里说一声。
 */
final class StepFields
{
    /** 步骤名 → 这一步该填的字段（按字段名认） */
    private const RULES = [
        'assign' => [
            'step' => '/(分派|派单|指派|分配|派发)/u',
            'fields' => '/(责任人|负责人|处理人|执行人|整改人|期限|截止|完成时间|要求完成)/u',
            'want' => '负责人和期限',
        ],
        'fix' => [
            'step' => '/(整改|处理|维修|执行)(?!.*(审核|审批|复查|验收))/u',
            'fields' => '/(整改(措施|说明|情况|结果|内容|后)|处理(结果|说明|情况)|完成情况|维修(记录|结果)|(整改|处理|维修)后?(照片|图片)|整改照片)/u',
            'want' => '整改说明和整改照片',
        ],
        'review' => [
            'step' => '/(复查|复核|验收|回访)/u',
            'fields' => '/(复查|复核|验收|回访)/u',
            'want' => '复查结论',
        ],
    ];

    /**
     * @param  list<string>  $formKeys  这次动过审批的单据
     * @return array{ops: list<array>, missing: list<string>}
     */
    public static function fill(Blueprint $after, array $formKeys): array
    {
        $ops = [];
        $missing = [];

        foreach ($after->approvalFlows() as $flow) {
            $formKey = (string) ($flow['__columnKey'] ?? '');

            if (! in_array($formKey, $formKeys, true)) {
                continue;
            }

            $fields = array_values(array_filter($after->fields($formKey), static fn (array $f): bool => ($f['parentId'] ?? null) === null));
            $formName = ChangeDiff::formName($after, $formKey);

            foreach (ChangeDiff::flat(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []) as $node) {
                if (($node['type'] ?? '') !== 'approval' || self::hasEditable($node)) {
                    continue;
                }

                $name = (string) ($node['name'] ?? '');
                $rule = self::ruleFor($name);

                if ($rule === null) {
                    continue;
                }

                // 自动算的、只读的项谁都填不了，不往「能填」里放（复测 D4 · N7）
                $hits = array_values(array_filter($fields, static fn (array $f): bool => preg_match($rule['fields'], (string) ($f['label'] ?? '')) === 1 && ! BlueprintPatcher::computedOrReadonly($f)));

                if ($hits === []) {
                    $missing[] = '「'.$formName.'」的「'.$name.'」这一步该填'.$rule['want'].'，单据里还没有这样的填写项，这一步暂时什么都填不了；要的话跟我说一声，我加上。';

                    continue;
                }

                $ops[] = [
                    'op' => 'set_node_fields',
                    'formKey' => $formKey,
                    'nodeId' => (string) ($node['id'] ?? ''),
                    'fields' => array_map(static fn (array $f): array => ['fieldId' => (string) $f['id'], 'visibility' => 'editable'], $hits),
                ];
            }
        }

        return ['ops' => $ops, 'missing' => $missing];
    }

    /** @return array{step: string, fields: string, want: string}|null */
    private static function ruleFor(string $name): ?array
    {
        // 「区域经理审核」「直属上级审批」这类纯审批步骤不归这里管
        foreach (['review', 'assign', 'fix'] as $key) {
            if (preg_match(self::RULES[$key]['step'], $name) === 1) {
                return self::RULES[$key];
            }
        }

        return null;
    }

    private static function hasEditable(array $node): bool
    {
        foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
            if (is_array($perm) && ($perm['visibility'] ?? '') === 'editable') {
                return true;
            }
        }

        return false;
    }
}
