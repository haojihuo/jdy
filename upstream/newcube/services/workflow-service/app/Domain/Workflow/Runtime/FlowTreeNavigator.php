<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 嵌套链式流程树定位：主链 + 条件分支 children。
 */
final class FlowTreeNavigator
{
    /**
     * @return array{chain: list<array>, index: int, parent_node_id: ?string, branch_id: ?string}|null
     */
    public static function locate(array $nodes, string $nodeId): ?array
    {
        return self::locateInChain($nodes, $nodeId, null, null);
    }

    /**
     * @param  list<array>  $chain
     * @return array{chain: list<array>, index: int, parent_node_id: ?string, branch_id: ?string}|null
     */
    private static function locateInChain(array $chain, string $nodeId, ?string $parentNodeId, ?string $branchId): ?array
    {
        foreach ($chain as $i => $node) {
            if (! is_array($node)) {
                continue;
            }
            if ((string) ($node['id'] ?? '') === $nodeId) {
                return [
                    'chain' => $chain,
                    'index' => $i,
                    'parent_node_id' => $parentNodeId,
                    'branch_id' => $branchId,
                ];
            }
            if (($node['type'] ?? '') === 'condition' && is_array($node['branches'] ?? null)) {
                foreach ($node['branches'] as $branch) {
                    if (! is_array($branch) || ! is_array($branch['children'] ?? null)) {
                        continue;
                    }
                    $found = self::locateInChain(
                        $branch['children'],
                        $nodeId,
                        (string) ($node['id'] ?? ''),
                        (string) ($branch['id'] ?? '')
                    );
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }

    public static function findNode(array $nodes, string $nodeId): ?array
    {
        $loc = self::locate($nodes, $nodeId);

        return $loc ? ($loc['chain'][$loc['index']] ?? null) : null;
    }
}
