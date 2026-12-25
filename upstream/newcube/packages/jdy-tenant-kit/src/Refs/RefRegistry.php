<?php

namespace Jdy2\TenantKit\Refs;

use Jdy2\TenantKit\Support\Ids;

/**
 * 引用登记表：对象内容里哪些键是「跨对象的数字 id」，读出时换成逻辑键，写回时再解析成目标库的 id。
 *
 * 依据 product/04 §1.3 首版清单，结合线上数据核对（2026-12-07 只读查询 jdy2_company_1）：
 *  - 表单字段 select_data / 默认值数据联动：specialSettings(.defaultLinkage).sourceSystemId / sourceColumnId / sourceDefinitionId
 *  - 看板 / 聚合页：同名键 + systemId / columnId / definitionId（表单直连数据源）
 *  - 字段 id（fld_x）、字段 code、审批节点 id 是对象内部标识，**不动**
 *  - 成员 / 部门 id：沙箱按原 id 镜像客户组织，同一企业内不需要映射，原样保留；伙伴号段（≥90 亿）由 lint 拦截
 * 按「键名」匹配而不是按固定路径：上游给设计器加新的引用位置时，只要还叫这些名字就自动覆盖；
 * 叫别的名字的会被 leakScan 抓出来（导出作品时的硬闸门）。
 */
final class RefRegistry
{
    /** 键名 → 逻辑键前缀 */
    public const KEY_RULES = [
        'sourceSystemId' => 'sys',
        'sourceColumnId' => 'col',
        'sourceDefinitionId' => 'def',
        'systemId' => 'sys',
        'columnId' => 'col',
        'definitionId' => 'def',
        'sourceAppId' => 'sys',
        'targetSystemId' => 'sys',
        'targetColumnId' => 'col',
    ];

    /**
     * 读出方向：数字 id → {"$ref": "..."}。
     * def 引用换成「它所在栏目的表单」form:{column}（定义 id 每存一版就变，栏目不变）；查不到栏目时保留 def#id 便于 lint 报出。
     *
     * @param  callable(int): ?int  $definitionColumn  definition_id → column_id
     */
    public function encode(mixed $data, callable $definitionColumn): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && isset(self::KEY_RULES[$k]) && (is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0) {
                $kind = self::KEY_RULES[$k];
                $id = (int) $v;
                if ($kind === 'def') {
                    $col = $definitionColumn($id);
                    $data[$k] = ['$ref' => $col !== null ? 'form:'.$col : 'def#'.$id];
                } else {
                    $data[$k] = ['$ref' => $kind.':'.$id];
                }
            } elseif (is_array($v)) {
                $data[$k] = $this->encode($v, $definitionColumn);
            }
        }

        return $data;
    }

    /**
     * 写回方向：{"$ref"} → 目标库 id。
     *
     * @param  callable(string): ?int  $resolve  逻辑键 → id（新建对象查 id_map，已有对象直接取键里的 id，form: 查最新 definition_id）
     */
    public function decode(mixed $data, callable $resolve): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        if (count($data) === 1 && isset($data['$ref']) && is_string($data['$ref'])) {
            $ref = $data['$ref'];
            if (str_starts_with($ref, 'def#')) {
                return (int) substr($ref, 4);
            }

            return $resolve($ref);
        }
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->decode($v, $resolve);
            }
        }

        return $data;
    }

    /** @return list<string> 内容里出现的全部逻辑引用 */
    public function refsIn(mixed $data): array
    {
        $out = [];
        $walk = static function (mixed $v) use (&$walk, &$out): void {
            if (! is_array($v)) {
                return;
            }
            if (count($v) === 1 && isset($v['$ref']) && is_string($v['$ref'])) {
                $out[] = $v['$ref'];

                return;
            }
            foreach ($v as $x) {
                $walk($x);
            }
        };
        $walk($data);

        return array_values(array_unique($out));
    }

    /**
     * 泄漏扫描：在已编码的内容里找「还以裸数字出现的」源企业 id（product/04 §1.3 硬闸门）。
     * 用于伙伴把沙箱新建系统另存为作品之前；同企业内的委托发布只作提示。
     *
     * @param  array<int, string>  $needles  数字 => 说明（如 42 => '栏目 id'）
     * @return list<array{path: string, value: int, what: string}>
     */
    public function leakScan(mixed $data, array $needles, string $path = '$'): array
    {
        $hits = [];
        if (is_array($data)) {
            if (count($data) === 1 && isset($data['$ref'])) {
                return [];
            }
            foreach ($data as $k => $v) {
                $hits = array_merge($hits, $this->leakScan($v, $needles, $path.'.'.$k));
            }
        } elseif ((is_int($data) || (is_string($data) && ctype_digit($data))) && isset($needles[(int) $data]) && (int) $data > 100) {
            // ≤100 的小整数（序号、字号、列宽）误报太多，不扫
            $hits[] = ['path' => $path, 'value' => (int) $data, 'what' => $needles[(int) $data]];
        }

        return $hits;
    }

    /**
     * 找伙伴号段成员（≥ 90 亿）：任何整数或纯数字串都算。
     *
     * @return list<string> 命中路径
     */
    public function partnerMembers(mixed $data, string $path = '$'): array
    {
        $hits = [];
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $hits = array_merge($hits, $this->partnerMembers($v, $path.'.'.$k));
            }
        } elseif ((is_int($data) || (is_string($data) && ctype_digit($data) && strlen($data) <= 19)) && Ids::isPartnerMember($data)) {
            $hits[] = $path;
        }

        return $hits;
    }
}
