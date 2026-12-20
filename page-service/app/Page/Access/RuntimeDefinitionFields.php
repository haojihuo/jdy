<?php

namespace App\Page\Access;

/**
 * 和网关 overlay/newcube/backend/app/Support/Jdy2/RuntimeDefinitionFields.php 是同一份，改一处要改两处
 * （DataScopeTest 会比对）。自定义页面用它知道员工看不到哪些字段。
 *
 * jdy2 overlay（S05-10）：员工读表单定义时，去掉设计器里设成隐藏的字段。
 *
 * 不能一律去掉：隐藏字段常用来存「页面算出来的值」（隐藏的成本、合计、默认填好的归属人），页面靠定义去算、去提交；
 * 显示字段的公式、联动、选择数据带出也会引用隐藏字段。这些去掉了，员工存下来的数据就会缺一块。
 * 所以只去掉「页面用不着」的：自己没有公式 / 默认值 / 联动，也没有别的保留字段提到它。
 */
final class RuntimeDefinitionFields
{
    /**
     * @param  array<int, mixed>  $fieldSchema
     * @return list<mixed>
     */
    public static function forEmployee(array $fieldSchema): array
    {
        $byId = [];
        foreach ($fieldSchema as $f) {
            if (is_array($f) && is_string($f['id'] ?? null) && $f['id'] !== '') {
                $byId[$f['id']] = $f;
            }
        }
        $keep = [];
        $hidden = [];
        foreach ($byId as $id => $f) {
            if (! self::hidden($f, $byId) || self::computes($f) || self::column($f, $byId)) {
                $keep[$id] = true;
            } else {
                $hidden[$id] = $f;
            }
        }
        // 保留字段提到了谁，谁也得保留；一直找到没有新增为止
        do {
            $text = '';
            foreach (array_keys($keep) as $id) {
                $text .= json_encode([$byId[$id]['specialSettings'] ?? null, $byId[$id]['relationConfig'] ?? null, $byId[$id]['parentId'] ?? null], JSON_UNESCAPED_UNICODE)."\n";
            }
            $added = false;
            foreach ($hidden as $id => $f) {
                foreach ([$id, (string) ($f['code'] ?? ''), (string) ($f['label'] ?? '')] as $ref) {
                    if ($ref !== '' && str_contains($text, trim((string) json_encode($ref, JSON_UNESCAPED_UNICODE), '"'))) {
                        $keep[$id] = true;
                        unset($hidden[$id]);
                        $added = true;
                        break;
                    }
                }
            }
        } while ($added);

        return array_values(array_filter($fieldSchema, static fn ($f): bool => ! is_array($f) || ! isset($hidden[$f['id'] ?? ''])));
    }

    private static function hidden(array $f, array $byId): bool
    {
        for ($i = 0; $i < 32; $i++) {
            if (($f['visible'] ?? true) === false) {
                return true;
            }
            $p = (string) ($f['parentId'] ?? '');
            if ($p === '' || ! isset($byId[$p])) {
                return false;
            }
            $f = $byId[$p];
        }

        return false;
    }

    /** 子表的列一律留着：子表是整表重写、行没有编号，页面不知道有这一列，一存就把它丢了 */
    private static function column(array $f, array $byId): bool
    {
        $p = (string) ($f['parentId'] ?? '');
        for ($i = 0; $i < 32 && $p !== '' && isset($byId[$p]); $i++) {
            if (($byId[$p]['type'] ?? '') === 'subform') {
                return ! self::hidden($byId[$p], $byId); // 整张子表都隐藏的，页面本来就不提交它
            }
            $p = (string) ($byId[$p]['parentId'] ?? '');
        }

        return false;
    }

    private static function computes(array $f): bool
    {
        foreach ((array) ($f['specialSettings'] ?? []) as $k => $v) {
            $k = (string) $k;
            if ($k === 'defaultMode') {
                if (! in_array($v, [null, '', 'custom'], true)) {
                    return true;
                }
            } elseif (($k === 'formulaText' || str_starts_with($k, 'default')) && ! in_array($v, [null, '', false, []], true)) {
                return true;
            }
        }

        return ! in_array($f['defaultValue'] ?? null, [null, '', []], true);
    }
}
