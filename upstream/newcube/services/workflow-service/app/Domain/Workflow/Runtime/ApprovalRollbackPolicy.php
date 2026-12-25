<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 退回策略：节点上的退回配置怎么读、候选目标怎么挑、重提走向怎么定。
 *
 * 这里只做纯判定，不碰数据库——「哪些节点实际跑过并已通过」由引擎查出来后传进来，
 * 便于把边界情况（老快照没有 rollback 配置、枚举值非法、发起环节作为目标）单独测到。
 */
final class ApprovalRollbackPolicy
{
    /** 退回到发起人的目标标识；发起环节不是快照里的节点，用哨兵值表示 */
    public const TARGET_INITIATOR = '__initiator__';

    private const SCOPES = ['prev', 'all_before'];

    private const RESUME_MODES = ['restart', 'current', 'actor'];

    /**
     * 节点上某个按钮是否启用。
     *
     * 未配置按钮列表时同意/拒绝默认可用；退回等扩展动作必须显式开启，
     * 否则老快照（buttons 里还没有 rollback 项）会凭空多出一个退回入口。
     *
     * @param  array<string, mixed>  $node
     */
    public function isButtonEnabled(array $node, string $action): bool
    {
        $btn = $this->findButton($node, $action);
        if ($btn === null) {
            return in_array($action, ['approve', 'reject'], true);
        }

        return array_key_exists('enabled', $btn) ? (bool) $btn['enabled'] : true;
    }

    /**
     * 读退回配置；缺项按最保守的默认值补齐。
     *
     * @param  array<string, mixed>  $node
     * @return array{scope: string, resumeMode: string, commentRequired: bool}
     */
    public function configOf(array $node): array
    {
        $btn = $this->findButton($node, 'rollback') ?? [];
        $scope = (string) ($btn['scope'] ?? 'all_before');
        $resume = (string) ($btn['resumeMode'] ?? 'restart');

        return [
            'scope' => in_array($scope, self::SCOPES, true) ? $scope : 'all_before',
            'resumeMode' => in_array($resume, self::RESUME_MODES, true) ? $resume : 'restart',
            'commentRequired' => array_key_exists('commentRequired', $btn)
                ? (bool) $btn['commentRequired']
                : true,
        ];
    }

    /**
     * 按配置的范围挑出可退回的目标。
     *
     * @param  array<string, mixed>  $node  执行退回的那个节点
     * @param  list<array{node_id: string, node_name: string}>  $passed  已通过的审批节点，按执行先后排列
     * @return list<array{node_id: string, node_name: string}>
     */
    public function selectTargets(array $node, array $passed): array
    {
        if (! $this->isButtonEnabled($node, 'rollback')) {
            return [];
        }

        $initiator = ['node_id' => self::TARGET_INITIATOR, 'node_name' => '发起人'];

        if ($this->configOf($node)['scope'] === 'prev') {
            // 前面没有已通过的审批节点时，「上一节点」就是发起环节
            $last = $passed === [] ? null : $passed[count($passed) - 1];

            return [$last ?? $initiator];
        }

        return array_merge([$initiator], array_values($passed));
    }

    /**
     * 定下重新提交后的走向。
     *
     * 只有退回给发起人才谈得得上这件事——退给中间节点就是那一级重批，没有重新提交这一步。
     * 节点配的是「由退回操作人选择」时，取操作人当场传上来的选择。
     *
     * @param  array<string, mixed>  $node
     *
     * @throws \InvalidArgumentException 配了由操作人选择、但操作人没给出合法选择
     */
    public function resolveResumeMode(array $node, string $target, ?string $actorChoice): string
    {
        if ($target !== self::TARGET_INITIATOR) {
            return 'restart';
        }

        $mode = $this->configOf($node)['resumeMode'];
        if ($mode !== 'actor') {
            return $mode;
        }

        if (! in_array($actorChoice, ['restart', 'current'], true)) {
            throw new \InvalidArgumentException('resume_mode must be restart or current');
        }

        return $actorChoice;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private function findButton(array $node, string $key): ?array
    {
        $buttons = is_array($node['buttons'] ?? null) ? $node['buttons'] : [];
        foreach ($buttons as $btn) {
            if (is_array($btn) && ($btn['key'] ?? '') === $key) {
                return $btn;
            }
        }

        return null;
    }
}
