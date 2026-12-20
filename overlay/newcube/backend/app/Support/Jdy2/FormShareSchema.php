<?php

namespace App\Support\Jdy2;

/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接给「没登录的人」看的表单结构，以及他提交上来的值能留下哪些。
 *
 * 去掉的字段：
 *   1. 需要登录身份或会读到企业其他数据的：选成员 / 选部门（会读通讯录）、选择数据 / 查询（读别的表单的记录）、
 *      附件 / 图片（上传接口要登录）。这些字段如果是必填，这张表单不能分享（blocked 里列出名字）。
 *   2. 设计器里设成隐藏、页面又用不着的（同 XB RuntimeDefinitionFields::forEmployee 的口径：没有公式 / 默认值 / 联动、
 *      也没有别的保留字段提到它）。
 *   3. 上面两类字段下面的子字段。
 * 表单级只留标题、布局、按钮这几项（前端事件、外部样式不给）。
 *
 * 提交时只收留下来的字段：主表按字段编码，子表按「子表字段 id → 行 → 列编码」，其余一律丢掉，再交给 forms-service
 * 走和登录提交同一条保存 / 校验路径（必填、只读、数字规整、流水号都在那边）。
 */
final class FormShareSchema
{
    public const LOGIN_ONLY = [
        'member_picker', 'member_multi', 'department_picker', 'department_multi',
        'select_data', 'query', 'attachment', 'image_upload',
    ];

    /** 不存值的容器 / 装饰 */
    private const NO_VALUE = ['subform', 'tabs', 'divider'];

    private const FORM_KEYS = ['title', 'layoutMode', 'hiddenFieldPolicy', 'buttonConfig'];

    /**
     * @param  array<string, mixed>  $schema  forms-service 定义接口的 schema（formSchema + fieldSchema）
     * @return array{schema: array<string, mixed>, blocked: list<string>, allowed: array{root: array<string, true>, subforms: array<string, array<string, true>>}}
     */
    public static function forPublic(array $schema): array
    {
        $fields = array_values(array_filter(is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [], 'is_array'));
        $byId = [];
        foreach ($fields as $f) {
            if (is_string($f['id'] ?? null) && $f['id'] !== '') {
                $byId[$f['id']] = $f;
            }
        }

        $drop = [];
        $blocked = [];
        foreach ($byId as $id => $f) {
            if (in_array((string) ($f['type'] ?? ''), self::LOGIN_ONLY, true)) {
                $drop[$id] = true;
                if (! empty($f['required']) && ! self::hidden($f, $byId)) {
                    $blocked[] = trim((string) ($f['label'] ?? '')) ?: (string) ($f['code'] ?? $id);
                }
            }
        }
        foreach (self::unneededHidden($byId) as $id) {
            $drop[$id] = true;
        }
        // 被去掉的字段下面的子字段也去掉
        foreach ($byId as $id => $f) {
            for ($p = (string) ($f['parentId'] ?? ''), $i = 0; $p !== '' && $i < 32; $p = (string) ($byId[$p]['parentId'] ?? ''), $i++) {
                if (isset($drop[$p])) {
                    $drop[$id] = true;
                    break;
                }
                if (! isset($byId[$p])) {
                    break;
                }
            }
        }

        $kept = [];
        $root = [];
        $subforms = [];
        foreach ($fields as $f) {
            $id = (string) ($f['id'] ?? '');
            if ($id === '' || isset($drop[$id])) {
                continue;
            }
            $kept[] = $f;
            $type = (string) ($f['type'] ?? '');
            if ($type === 'subform') {
                $subforms[$id] ??= [];
                continue;
            }
            if (in_array($type, self::NO_VALUE, true)) {
                continue;
            }
            $code = self::code($f);
            $sub = self::subformOf($f, $byId);
            if ($sub !== null) {
                $subforms[$sub][$code] = true;
            } else {
                $root[$code] = true;
            }
        }

        $form = is_array($schema['formSchema'] ?? null) ? array_intersect_key($schema['formSchema'], array_flip(self::FORM_KEYS)) : [];

        return [
            'schema' => ['formSchema' => $form, 'fieldSchema' => $kept],
            'blocked' => array_values(array_unique($blocked)),
            'allowed' => ['root' => $root, 'subforms' => $subforms],
        ];
    }

    /**
     * 只留允许的字段；子表最多 200 行。
     *
     * @param  array{root: array<string, true>, subforms: array<string, array<string, true>>}  $allowed
     * @return array{0: array<string, mixed>, 1: array<string, list<array<string, mixed>>>}
     */
    public static function filterValues(array $allowed, mixed $rootValues, mixed $subformValues): array
    {
        $root = is_array($rootValues) ? array_intersect_key($rootValues, $allowed['root']) : [];
        $subs = [];
        foreach (is_array($subformValues) ? $subformValues : [] as $sid => $rows) {
            if (! isset($allowed['subforms'][(string) $sid]) || ! is_array($rows)) {
                continue;
            }
            $cols = $allowed['subforms'][(string) $sid];
            $lines = [];
            foreach (array_slice(array_values($rows), 0, 200) as $row) {
                if (is_array($row)) {
                    $lines[] = array_intersect_key($row, $cols);
                }
            }
            $subs[(string) $sid] = $lines;
        }

        return [$root, $subs];
    }

    private static function code(array $f): string
    {
        $code = trim((string) ($f['code'] ?? ''));

        return $code !== '' ? $code : (string) ($f['id'] ?? '');
    }

    private static function subformOf(array $f, array $byId): ?string
    {
        for ($p = (string) ($f['parentId'] ?? ''), $i = 0; $p !== '' && isset($byId[$p]) && $i < 32; $p = (string) ($byId[$p]['parentId'] ?? ''), $i++) {
            if (($byId[$p]['type'] ?? '') === 'subform') {
                return $p;
            }
        }

        return null;
    }

    /**
     * 隐藏且页面用不着的字段（XB RuntimeDefinitionFields::forEmployee 同一口径）。
     *
     * @param  array<string, array<string, mixed>>  $byId
     * @return list<string>
     */
    private static function unneededHidden(array $byId): array
    {
        $keep = [];
        $hidden = [];
        foreach ($byId as $id => $f) {
            if (! self::hidden($f, $byId) || self::computes($f) || self::column($f, $byId)) {
                $keep[$id] = true;
            } else {
                $hidden[$id] = $f;
            }
        }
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

        return array_map('strval', array_keys($hidden));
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

    private static function column(array $f, array $byId): bool
    {
        $p = (string) ($f['parentId'] ?? '');
        for ($i = 0; $i < 32 && $p !== '' && isset($byId[$p]); $i++) {
            if (($byId[$p]['type'] ?? '') === 'subform') {
                return ! self::hidden($byId[$p], $byId);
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
