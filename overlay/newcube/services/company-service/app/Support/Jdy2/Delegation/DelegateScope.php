<?php

namespace App\Support\Jdy2\Delegation;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：一张委托单在一家企业里的范围（系统 → 栏目 → 操作），纯计算，不碰库。
 *
 * scope_json 形状（partner-service 下发，见 F 包接口约定 §3）：
 *   {systems:[{system_id, mode:'data'|'modify'|'new'|'reference_only', columns:[{column_id, ops:['view','create','update','delete']}]}]}
 * 不认识的操作、非正整数 id 一律丢掉；没写的就是没有（默认拒绝）。
 */
final class DelegateScope
{
    public const OPS = ['view', 'create', 'update', 'delete'];

    /** @var array<int, array{mode: string, columns: array<int, list<string>>}> */
    private array $systems = [];

    public function __construct(mixed $scope, public readonly string $mode)
    {
        $list = is_array($scope) ? ($scope['systems'] ?? []) : [];
        if (! is_array($list)) {
            return;
        }
        foreach ($list as $sys) {
            if (! is_array($sys)) {
                continue;
            }
            $sid = (int) ($sys['system_id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $cols = [];
            foreach ((array) ($sys['columns'] ?? []) as $col) {
                if (! is_array($col)) {
                    continue;
                }
                $cid = (int) ($col['column_id'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }
                $ops = array_values(array_intersect(self::OPS, array_map('strval', (array) ($col['ops'] ?? []))));
                $cols[$cid] = array_values(array_unique(array_merge($cols[$cid] ?? [], $ops)));
            }
            $this->systems[$sid] = ['mode' => (string) ($sys['mode'] ?? 'data'), 'columns' => $cols];
        }
    }

    public static function fromJson(?string $json, string $mode): self
    {
        $decoded = $json !== null && $json !== '' ? json_decode($json, true) : null;

        return new self($decoded, $mode);
    }

    public function isSandbox(): bool
    {
        return $this->mode === 'sandbox';
    }

    /** @return list<int> */
    public function systemIds(): array
    {
        return array_keys($this->systems);
    }

    public function hasSystem(int $systemId): bool
    {
        return isset($this->systems[$systemId]);
    }

    /** @return list<int> 至少有一种操作的栏目 */
    public function columnIds(int $systemId): array
    {
        $out = [];
        foreach ($this->systems[$systemId]['columns'] ?? [] as $cid => $ops) {
            if ($ops !== []) {
                $out[] = (int) $cid;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function ops(int $systemId, int $columnId): array
    {
        return $this->systems[$systemId]['columns'][$columnId] ?? [];
    }

    /**
     * 对 effective-access 的回答：范围外返回 null（调用方回 403）。
     * 数据范围给 manage_all —— 委托按「栏目 × 操作」授权，不按「本人 / 本部门」：影子成员自己没有任何数据，
     * 给 manage_own 等于什么都看不到。is_super_admin 永远 false（流程表单已提交数据只有真超管能删）。
     *
     * @return array<string, mixed>|null
     */
    public function effectiveAccess(int $systemId, int $columnId): ?array
    {
        $ops = $this->ops($systemId, $columnId);
        if ($ops === []) {
            return null;
        }

        return [
            'data_scope' => 'manage_all',
            'created_by_user_ids' => null,
            'can_create' => in_array('create', $ops, true),
            'can_read' => in_array('view', $ops, true),
            'can_mutate' => in_array('update', $ops, true) || in_array('delete', $ops, true),
            'is_super_admin' => false,
            'jdy2_delegate_ops' => $ops,
        ];
    }

    /**
     * 把「系统列表」裁剪到范围内（列表项按 id 字段认）。
     *
     * @param  array<int, mixed>  $items
     * @return list<mixed>
     */
    public function filterSystems(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $id = is_array($item) ? (int) ($item['id'] ?? 0) : (is_object($item) ? (int) ($item->id ?? 0) : 0);
            if ($id > 0 && $this->hasSystem($id)) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
