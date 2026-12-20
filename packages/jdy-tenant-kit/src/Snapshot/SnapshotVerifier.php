<?php

namespace Jdy2\TenantKit\Snapshot;

use Jdy2\TenantKit\Package\LogicalPackage;

/**
 * 「回滚后与发布前快照一致」的判定：对 pre 快照里的每个对象和本次新建的每个对象比哈希。
 *   - pre 里有的：回滚后必须存在且哈希相同；
 *   - pre 里没有的（新建）：回滚后必须不存在（栏目软删后读出器不再读到它及其下的表单 / 审批 / 打印）。
 * 也用于克隆回环校验（沙箱导出 vs 生产导出，全量比）。
 */
final class SnapshotVerifier
{
    /**
     * @param  list<string>  $extraKeys  需要确认「不存在」的键（新建对象）
     * @return list<array{key: string, expected: ?string, actual: ?string}>
     */
    public function mismatches(LogicalPackage $expected, LogicalPackage $actual, array $extraKeys = [], bool $full = false): array
    {
        $keys = array_keys($expected->objects);
        if ($full) {
            $keys = array_merge($keys, array_keys($actual->objects));
        }
        $keys = array_values(array_unique(array_merge($keys, $extraKeys)));
        sort($keys);
        $out = [];
        foreach ($keys as $k) {
            $e = $expected->hashOf($k);
            $a = $actual->hashOf($k);
            if ($e !== $a) {
                $out[] = ['key' => $k, 'expected' => $e, 'actual' => $a];
            }
        }

        return $out;
    }
}
