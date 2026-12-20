<?php

namespace App\Modules\Delegation\Support;

use App\Support\PartnerException;

/**
 * 委托范围（scope_json）的规范化与校验。范围只会让权限「更小」：网关按它放行，token 本身又被钉在客户企业上，
 * 所以这里填了别家企业的系统 id 也碰不到别家数据（网关按 token 企业改写 X-Company-Id）。
 *
 * 形状：{systems:[{system_id, system_name?, mode:new|modify|data|reference_only, columns:[{column_id, column_name?, ops:[view|create|update|delete]}]}],
 *        objects:{publish_config, data_factory, ai_tools, ai_studio}, sensitive_fields:[{system_id, column_id, field_code, field_name?, mask_rule}],
 *        with_sample_data, bulk_delete_confirm}
 * 「导出」永远不在操作里（P5 §3.6），传了也会被丢掉。
 */
final class Scope
{
    public const OPS = ['view', 'create', 'update', 'delete'];
    public const MODES = ['new', 'modify', 'data', 'reference_only'];
    public const TYPES = ['build_new', 'modify', 'data'];
    // 与网关 Jdy2DelegationMasker 的规则名一致；phone 是 mobile 的别名，未知规则一律整段打码（宁严）
    public const MASK_RULES = ['mobile', 'id_card', 'bank_card', 'email', 'name', 'full'];

    /**
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    public static function normalize(mixed $raw, array $types): array
    {
        $raw = is_array($raw) ? $raw : [];
        $errors = [];
        $systems = [];
        $seen = [];
        foreach ((array) ($raw['systems'] ?? []) as $i => $s) {
            if (! is_array($s)) {
                continue;
            }
            $sid = (int) ($s['system_id'] ?? 0);
            $mode = (string) ($s['mode'] ?? (in_array('data', $types, true) ? 'data' : 'modify'));
            if ($sid <= 0 || ! in_array($mode, self::MODES, true)) {
                $errors["scope.systems.$i"] = ['系统或模式不对'];

                continue;
            }
            $key = $sid.':'.$mode;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $cols = [];
            foreach ((array) ($s['columns'] ?? []) as $c) {
                $cid = (int) (is_array($c) ? ($c['column_id'] ?? 0) : 0);
                if ($cid <= 0) {
                    continue;
                }
                $ops = array_values(array_intersect(self::OPS, array_map('strval', (array) ($c['ops'] ?? []))));
                if ($mode === 'data' && $ops === []) {
                    continue;
                }
                // 能改能删的前提是能看到
                if ($ops !== [] && ! in_array('view', $ops, true)) {
                    array_unshift($ops, 'view');
                }
                $cols[$cid] = ['column_id' => $cid, 'column_name' => self::str($c['column_name'] ?? null, 64), 'ops' => $ops];
            }
            if ($mode === 'data' && $cols === []) {
                $errors["scope.systems.$i.columns"] = ['数据维护要勾选到栏目和操作'];

                continue;
            }
            $systems[] = ['system_id' => $sid, 'system_name' => self::str($s['system_name'] ?? null, 64), 'mode' => $mode, 'columns' => array_values($cols)];
        }

        $hasMode = static fn (string $m) => count(array_filter($systems, static fn ($s) => $s['mode'] === $m)) > 0;
        if (in_array('data', $types, true) && ! $hasMode('data')) {
            $errors['scope.systems'][] = '数据维护委托至少选一个系统的栏目';
        }
        if (in_array('modify', $types, true) && ! $hasMode('modify')) {
            $errors['scope.systems'][] = '修改已有系统至少选一个系统';
        }
        if (! in_array('data', $types, true) && $hasMode('data')) {
            $errors['scope.systems'][] = '没有勾数据维护类型，不能给数据权限';
        }

        $objects = (array) ($raw['objects'] ?? []);
        $build = in_array('build_new', $types, true) || in_array('modify', $types, true);
        $objects = [
            'publish_config' => $build && (bool) ($objects['publish_config'] ?? false),
            'data_factory' => $build && (bool) ($objects['data_factory'] ?? false),
            'ai_tools' => $build && (bool) ($objects['ai_tools'] ?? false),
            'ai_studio' => $build && (bool) ($objects['ai_studio'] ?? false),
        ];

        $sensitive = [];
        foreach ((array) ($raw['sensitive_fields'] ?? []) as $f) {
            if (! is_array($f) || (int) ($f['system_id'] ?? 0) <= 0 || (int) ($f['column_id'] ?? 0) <= 0) {
                continue;
            }
            $code = (string) ($f['field_code'] ?? '');
            if ($code === '' || preg_match('/^[A-Za-z0-9_\-.]{1,64}$/', $code) !== 1) {
                continue;
            }
            $rule = (string) ($f['mask_rule'] ?? 'full');
            $rule = $rule === 'phone' ? 'mobile' : $rule;
            $sensitive[] = [
                'system_id' => (int) $f['system_id'], 'column_id' => (int) $f['column_id'], 'field_code' => $code,
                'field_name' => self::str($f['field_name'] ?? null, 64), 'mask_rule' => in_array($rule, self::MASK_RULES, true) ? $rule : 'full',
            ];
        }

        if ($errors !== []) {
            throw PartnerException::validation($errors, '委托范围不完整');
        }

        return [
            'systems' => $systems,
            'objects' => $objects,
            'sensitive_fields' => $sensitive,
            'with_sample_data' => $build && (bool) ($raw['with_sample_data'] ?? false),
            'bulk_delete_confirm' => max(0, min(10000, (int) ($raw['bulk_delete_confirm'] ?? 50))),
        ];
    }

    /** @param list<string> $types */
    public static function needsSandbox(array $types): bool
    {
        return in_array('build_new', $types, true) || in_array('modify', $types, true);
    }

    /** @param list<string> $types */
    public static function hasData(array $types): bool
    {
        return in_array('data', $types, true);
    }

    /** @return list<int> 修改已有系统（要克隆、要加设计锁）的系统 */
    public static function modifySystemIds(array $scope): array
    {
        return array_values(array_unique(array_map(static fn ($s) => (int) $s['system_id'],
            array_filter((array) ($scope['systems'] ?? []), static fn ($s) => ($s['mode'] ?? '') === 'modify'))));
    }

    /** 网关 delegate-context 用的数据范围 */
    public static function dataScope(array $scope): array
    {
        $systems = [];
        foreach ((array) ($scope['systems'] ?? []) as $s) {
            if (($s['mode'] ?? '') !== 'data') {
                continue;
            }
            $systems[] = ['system_id' => (int) $s['system_id'], 'columns' => array_map(static fn ($c) => ['column_id' => (int) $c['column_id'], 'ops' => array_values($c['ops'])], (array) $s['columns'])];
        }

        return $systems;
    }

    private static function str(mixed $v, int $max): ?string
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }

        return mb_substr(trim($v), 0, $max);
    }
}
