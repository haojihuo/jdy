<?php

namespace App\Jdy2;

use App\Jdy2Rules\FormRuleEngine;

/**
 * jdy2 overlay（S05-04 / 05 / 07 / 09 / 14）：表单实例写入前后的几条补充规矩。
 * 全部由 patches.d/99z-xb-forms.mjs 在 FormInstanceService 里各插一行调用，上游的写入流程不变。
 */
final class InstanceWritePolicy
{
    /** 一次最多写多少行子表（和详情接口最多读回的行数一致） */
    private const MAX_ROWS = 10000;

    private const MAX_DEPTH = 40;

    /** 一次提交所有文字加起来的上限；Mongo 单文档上限 16MB，超了原来是 500 */
    private const MAX_BYTES = 12 * 1024 * 1024;

    /** 表单里没有的字段，单个值最大多少 */
    private const MAX_UNKNOWN_BYTES = 64 * 1024;

    /**
     * S05-05：只读、长度、流水号都按这张表单最新一版定义判断。
     * 请求里的 definition_id 可以是任意旧版，按它判断就能绕开后来加的只读。没有最新版（读不到）时退回请求的那一版。
     *
     * @param  array<int, array<string, mixed>>  $requested
     * @return array<int, array<string, mixed>>
     */
    public static function schema(int $companyId, int $systemId, int $columnId, array $requested): array
    {
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $requested;
        }
        $latest = app(FormRuleEngine::class)->forCompany($companyId)->latestFieldSchema($systemId, $columnId);

        if ($latest === null || $latest === []) {
            return $requested;
        }
        // 最新版里已经没有的字段接在后面：老页面带着它们提交时，数字整理、富文本清理照样管得到
        $known = [];
        foreach ($latest as $f) {
            foreach (is_array($f) ? self::keys($f) : [] as $k) {
                $known[$k] = true;
            }
        }
        foreach ($requested as $f) {
            if (is_array($f) && ! isset($known[trim((string) ($f['id'] ?? ''))]) && ! isset($known[trim((string) ($f['code'] ?? ''))])) {
                $latest[] = $f;
            }
        }

        return $latest;
    }

    /**
     * S05-04：流水号只由服务端生成。草稿、编辑、审批人改字段时带来的流水号一律丢掉，库里已有的不动。
     * 这里只管主表；子表行里的由 {@see SubformRows} 管。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, mixed>|null  $rootValues
     * @return array<string, mixed>|null
     */
    public static function dropSerials(array $fieldSchema, ?array $rootValues): ?array
    {
        if ($rootValues === null) {
            return null;
        }
        $parents = [];
        foreach ($fieldSchema as $f) {
            if (is_array($f) && isset($f['id'])) {
                $parents[(string) $f['id']] = $f;
            }
        }
        foreach ($fieldSchema as $f) {
            if (! is_array($f) || (string) ($f['type'] ?? '') !== 'serial_number' || self::insideSubform($f, $parents)) {
                continue;
            }
            foreach (self::keys($f) as $k) {
                unset($rootValues[$k]);
            }
        }

        return $rootValues;
    }

    /**
     * S05-14：拒绝会让保存报 500 的数据（嵌套太深、键名带空字符、过大），和往不认识的字段里塞大块内容。
     * 不认识的小字段照旧收下：表单改过字段的老页面、外部写入都可能带着。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public static function assertShape(array $fieldSchema, ?array $rootValues, ?array $subformValues): void
    {
        $bytes = self::measure($rootValues ?? [], 1) + self::measure($subformValues ?? [], 1);
        if ($bytes > self::MAX_BYTES) {
            throw new \InvalidArgumentException('提交的内容太大，请减少文字或把文件改成附件上传');
        }
        $rows = 0;
        foreach ($subformValues ?? [] as $list) {
            $rows += is_array($list) ? count($list) : 0;
        }
        if ($rows > self::MAX_ROWS) {
            throw new \InvalidArgumentException('子表一次最多保存 '.self::MAX_ROWS.' 行');
        }
        if ($fieldSchema === []) {
            return;
        }
        $known = [];
        foreach ($fieldSchema as $f) {
            foreach (is_array($f) ? self::keys($f) : [] as $k) {
                $known[$k] = true;
            }
        }
        foreach ($rootValues ?? [] as $code => $v) {
            if (! isset($known[$code]) && self::measure([$v], 1) > self::MAX_UNKNOWN_BYTES) {
                throw new \InvalidArgumentException('表单里没有「'.mb_substr((string) $code, 0, 40).'」这个字段，不能保存这么大的内容');
            }
        }
        foreach ($subformValues ?? [] as $list) {
            foreach (is_array($list) ? $list : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if ($row !== [] && array_is_list($row)) {
                    throw new \InvalidArgumentException('子表行的格式不对');
                }
                foreach ($row as $code => $v) {
                    if (! isset($known[$code]) && self::measure([$v], 1) > self::MAX_UNKNOWN_BYTES) {
                        throw new \InvalidArgumentException('子表里没有「'.mb_substr((string) $code, 0, 40).'」这一列，不能保存这么大的内容');
                    }
                }
            }
        }
    }

    private static function measure(array $values, int $depth): int
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('提交的内容嵌套太深');
        }
        $n = 0;
        foreach ($values as $k => $v) {
            if (is_string($k)) {
                if (str_contains($k, "\0")) {
                    throw new \InvalidArgumentException('字段名里有不能保存的字符');
                }
                $n += strlen($k);
            }
            $n += is_array($v) ? self::measure($v, $depth + 1) : (is_string($v) ? strlen($v) : 8);
        }

        return $n;
    }

    /**
     * S05-09：单独新增 / 修改一行子表时，这张子表能不能写。返回它的字段编号。
     * 行里的内容由 {@see SubformRows::line()} 管，和整单提交是同一套。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public static function lineTarget(array $fieldSchema, string $subformFieldId, bool $adding): string
    {
        if ($fieldSchema === []) {
            return $subformFieldId;
        }
        $subform = self::subform($fieldSchema, $subformFieldId);
        if ($subform === null) {
            // 修改的是一张已经从表单里删掉的子表的老数据：不拦，也没有只读可言
            if (! $adding) {
                return $subformFieldId;
            }
            throw new \InvalidArgumentException('这张表单里没有这个子表');
        }
        if (self::inherits($subform, self::byId($fieldSchema), 'readonly', true)) {
            throw new \InvalidArgumentException('「'.(trim((string) ($subform['label'] ?? '')) ?: $subformFieldId).'」是只读的，不能修改');
        }

        return trim((string) $subform['id']);
    }

    /**
     * S05-07 / S06-2：审批人保存后只回「存好了」和版本信息，不回整单（里面有对他隐藏的字段）。
     * 电脑端、手机端保存后都不读这里的字段值。
     *
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    public static function approverResult(array $detail): array
    {
        $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];

        return array_intersect_key($detail, array_flip(['mongo_instance_id', 'instance_id', 'definition_id', 'status', 'created_by', 'created_at', 'updated_at']))
            + ['approval' => array_intersect_key($approval, array_flip(['ok', 'skipped', 'reason', 'changed']))];
    }

    /** 提交 / 重新提交的回包：审批实例里不带表单数据（提交人自己的数据在回包主体里已经有了） */
    public static function withoutFlowData(mixed $approval): mixed
    {
        if (is_array($approval)) {
            unset($approval['form_data']);
            if (is_array($approval['instance'] ?? null)) {
                unset($approval['instance']['form_data']);
            }
        }

        return $approval;
    }

    /** 字段能用的键：编号、标识、名称 @return list<string> */
    public static function keys(array $field): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (string $a): string => trim((string) (is_scalar($field[$a] ?? null) ? $field[$a] : '')), ['id', 'code', 'name']),
            static fn (string $v): bool => $v !== ''
        )));
    }

    /** @return array<string, array<string, mixed>> */
    public static function byId(array $fieldSchema): array
    {
        $out = [];
        foreach ($fieldSchema as $f) {
            $id = is_array($f) && is_scalar($f['id'] ?? null) ? trim((string) $f['id']) : '';
            if ($id !== '') {
                $out[$id] = $f;
            }
        }

        return $out;
    }

    /** 按编号、标识或名称找子表；编号优先 */
    public static function subform(array $fieldSchema, string $key): ?array
    {
        $byId = self::byId($fieldSchema);
        if ((string) ($byId[$key]['type'] ?? '') === 'subform') {
            return $byId[$key];
        }
        foreach ($byId as $f) {
            if ((string) ($f['type'] ?? '') === 'subform' && in_array($key, self::keys($f), true)) {
                return $f;
            }
        }

        return null;
    }

    /** 自己或外层容器带着这个设置（只读、不可见） */
    public static function inherits(array $field, array $byId, string $attr, bool $value): bool
    {
        for ($i = 0; $i < 32; $i++) {
            if (($field[$attr] ?? null) === $value) {
                return true;
            }
            $p = trim((string) ($field['parentId'] ?? ''));
            if ($p === '' || ! isset($byId[$p])) {
                return false;
            }
            $field = $byId[$p];
        }

        return false;
    }

    public static function within(array $field, string $containerId, array $byId): bool
    {
        $p = trim((string) ($field['parentId'] ?? ''));
        for ($i = 0; $i < 32 && $p !== '' && isset($byId[$p]); $i++) {
            if ($p === $containerId) {
                return true;
            }
            $p = trim((string) ($byId[$p]['parentId'] ?? ''));
        }

        return false;
    }

    public static function insideSubform(array $field, array $byId): bool
    {
        return self::ownerSubform($field, $byId) !== '';
    }

    /** 所在子表的编号；不在子表里返回空串 */
    public static function ownerSubform(array $field, array $byId): string
    {
        $p = trim((string) ($field['parentId'] ?? ''));
        for ($i = 0; $i < 32 && $p !== '' && isset($byId[$p]); $i++) {
            if ((string) ($byId[$p]['type'] ?? '') === 'subform') {
                return $p;
            }
            $p = trim((string) ($byId[$p]['parentId'] ?? ''));
        }

        return '';
    }
}
