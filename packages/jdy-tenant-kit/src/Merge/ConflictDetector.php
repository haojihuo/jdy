<?php

namespace Jdy2\TenantKit\Merge;

use Jdy2\TenantKit\Package\LogicalPackage;

/**
 * 冲突检测：生产「现在」的对象指纹 vs 克隆时的基线指纹（P5 §3.4 冲突/风险列）。
 *
 * 有设计锁就不该出现；一旦出现（超管强制解锁、锁漏洞），预检列出，每个对象只给两个选项：
 * 「以沙箱为准覆盖」或「本次不发布这个对象」。字段级三方合并留到二期。
 * 只看本次要动的对象：没动的对象生产改了也不算冲突（发布不会碰它）。
 */
final class ConflictDetector
{
    /**
     * @param  array{items: list<array<string, mixed>>}  $diff
     * @return list<array{key: string, type: string, name: string, reason: string}>
     */
    public function detect(LogicalPackage $base, LogicalPackage $prodNow, array $diff): array
    {
        $out = [];
        foreach ($diff['items'] as $item) {
            $key = (string) $item['key'];
            if (! $base->has($key)) {
                // 新建对象：生产里本来没有，谈不上冲突；但父栏目被删了要报
                $parent = (string) ($item['parent'] ?? '');
                if (str_starts_with($parent, 'col:') && $base->has($parent) && ! $prodNow->has($parent)) {
                    $out[] = ['key' => $key, 'type' => (string) $item['type'], 'name' => (string) $item['name'], 'reason' => '所在栏目在生产里已被删除'];
                }

                continue;
            }
            if (! $prodNow->has($key)) {
                $out[] = ['key' => $key, 'type' => (string) $item['type'], 'name' => (string) $item['name'], 'reason' => '生产里这个对象在克隆之后被删除了'];
            } elseif ($prodNow->hashOf($key) !== $base->hashOf($key)) {
                $out[] = ['key' => $key, 'type' => (string) $item['type'], 'name' => (string) $item['name'], 'reason' => '生产里这个对象在克隆之后被修改过（可能是超管强制解锁后改的）'];
            }
        }

        return $out;
    }
}
