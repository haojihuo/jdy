<?php

namespace App\Rbac;

use Illuminate\Support\Facades\DB;

/**
 * 职责分离（SoD，Y1-权限点.md §3）：一组权限点里同时出现 left 与 right 两边的点 = 冲突。
 * 模式：完整 key，或带 * 通配（fnmatch 语义，`ops:finance:*:create`）。
 * level=block：提交「给员工授角色」时拒绝（超级管理员可带原因强制，记审计）；level=warn：只提示。
 */
final class SodChecker
{
    public const DEFAULT_RULES = [
        'finance_vs_ops_write' => [
            'name' => '财务写与运维写不能同授一人',
            'level' => 'block',
            'left' => ['ops:finance:*:create', 'ops:finance:*:edit', 'ops:finance:*:approve'],
            'right' => ['ops:system:config:edit', 'ops:system:change:*'],
        ],
        'adjust_submit_vs_approve' => [
            'name' => '调账发起与调账审批同授一人',
            'level' => 'warn',
            'left' => ['ops:finance:adjust:create'],
            'right' => ['ops:finance:adjust:approve'],
        ],
    ];

    /**
     * @param  list<string>  $perms
     * @return list<array{code: string, name: string, level: string, left: list<string>, right: list<string>}>
     */
    public static function check(array $perms): array
    {
        $out = [];
        foreach (self::rules() as $r) {
            $left = self::matching($perms, $r['left']);
            $right = self::matching($perms, $r['right']);
            if ($left !== [] && $right !== []) {
                $out[] = ['code' => $r['code'], 'name' => $r['name'], 'level' => $r['level'], 'left' => $left, 'right' => $right];
            }
        }

        return $out;
    }

    /**
     * 一组角色的冲突：含「超级管理员」时不判（超管按定义拥有全部点，SoD 对它没有意义；超管人数另有 ≤3 的管理约束）。
     *
     * @param  list<int>  $roleIds
     * @return list<array{code: string, name: string, level: string, left: list<string>, right: list<string>}>
     */
    public static function checkRoles(array $roleIds): array
    {
        $agg = Directory::permsOfRoles($roleIds);

        return $agg['is_super'] ? [] : self::check($agg['perms']);
    }

    /** @param list<array{level: string}> $conflicts */
    public static function blocked(array $conflicts): bool
    {
        foreach ($conflicts as $c) {
            if ($c['level'] === 'block') {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{code: string, name: string, level: string, left: list<string>, right: list<string>}> */
    public static function rules(): array
    {
        try {
            $rows = DB::table('ops_sod_rules')->where('enabled', true)->orderBy('id')->get();
        } catch (\Throwable) {
            $rows = collect();
        }
        if ($rows->isEmpty()) {
            $out = [];
            foreach (self::DEFAULT_RULES as $code => $r) {
                $out[] = ['code' => $code] + $r;
            }

            return $out;
        }

        return $rows->map(fn ($r) => [
            'code' => (string) $r->code, 'name' => (string) $r->name, 'level' => $r->level === 'block' ? 'block' : 'warn',
            'left' => array_values(array_filter((array) json_decode((string) $r->left, true), 'is_string')),
            'right' => array_values(array_filter((array) json_decode((string) $r->right, true), 'is_string')),
        ])->all();
    }

    /**
     * @param  list<string>  $perms
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private static function matching(array $perms, array $patterns): array
    {
        $hit = [];
        foreach ($perms as $p) {
            foreach ($patterns as $pat) {
                if ($p === $pat || (str_contains($pat, '*') && fnmatch($pat, $p))) {
                    $hit[] = $p;
                    break;
                }
            }
        }
        sort($hit);

        return array_values(array_unique($hit));
    }
}
