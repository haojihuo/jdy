<?php

namespace App\Bridge;

/**
 * 普惠智巡 OWNER / ADMIN / MEMBER → 津点云 super_admin / admin / employee。
 * roleMap 优先用绑定下发的（报文里带 roleMap 就缓存到 bridge_tenant），否则用 .env 默认。
 * super_admin 受 BRIDGE_ALLOW_SUPER_ADMIN 门控：关着时一律降为 admin。
 */
final class RoleMapper
{
    public const LEVELS = ['super_admin', 'admin', 'employee'];

    /** @param array<string, string> $defaultMap */
    public function __construct(private readonly array $defaultMap, private readonly bool $allowSuperAdmin) {}

    /** @param array<string, string>|null $roleMap */
    public function map(?string $yhLevel, ?array $roleMap = null): string
    {
        $level = strtoupper(trim((string) $yhLevel));
        if ($level === '') {
            $level = 'MEMBER';
        }
        $map = array_change_key_case(array_merge($this->defaultMap, $roleMap ?? []), CASE_UPPER);
        $target = self::normalize((string) ($map[$level] ?? $map['MEMBER'] ?? 'employee'));
        if ($target === 'super_admin' && ! $this->allowSuperAdmin) {
            $target = 'admin';
        }

        return $target;
    }

    /** member / staff / employee → employee；superadmin / owner → super_admin；其余非法值 → employee */
    public static function normalize(string $v): string
    {
        $v = strtolower(trim($v));
        $v = str_replace(['-', ' '], '_', $v);

        return match ($v) {
            'super_admin', 'superadmin', 'owner' => 'super_admin',
            'admin', 'administrator', 'manager' => 'admin',
            default => 'employee',
        };
    }
}
