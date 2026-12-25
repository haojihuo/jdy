<?php

namespace Jdy2\TenantKit\Portable;

/**
 * 看板「统计范围」缺省时怎么比较。只用于比较，绝不把补出来的值写进包或客户看板。
 *
 * 企业服务第一次保存看板时，没写统计范围的会补成「按查看人的数据权限」（DashboardDataScope::onSave）。
 * 所以同一份看板，包里没有这个值，装进企业再读回来就有了；直接比哈希会误判成「改过」。
 * 规则和企业服务是两个程序里的两份代码，由 tests/Contract/dashboard-data-scope.json 锁成一致：那边改了，用例会红。
 *
 * 老看板存着的「没有这个值」意思是按全部数据，和这里补出来的不是一回事，所以比较之外的地方不要用本类。
 */
final class DashboardDefaults
{
    /** 这份看板内容第一次保存后的样子（只管统计范围）。不认识的值原样留着：企业服务会拒收，比较时也该算不同 */
    public static function firstSave(array $schema): array
    {
        $settings = is_array($schema['globalSettings'] ?? null) ? $schema['globalSettings'] : [];
        $settings['dataScope'] ??= 'viewer';
        $schema['globalSettings'] = $settings;

        return $schema;
    }

    public static function applies(array $o): bool
    {
        return ($o['type'] ?? '') === 'page' && ($o['data']['kind'] ?? 'dashboard') === 'dashboard' && is_array($o['data']['schema'] ?? null);
    }

    /** 看板里明写的统计范围；没写 = null */
    public static function scope(array $o): mixed
    {
        return self::applies($o) && is_array($o['data']['schema']['globalSettings'] ?? null) ? ($o['data']['schema']['globalSettings']['dataScope'] ?? null) : null;
    }

    /** 包里的对象装进企业、第一次保存后的哈希：看板先补缺省，其他对象照旧。只给「包」这一侧用，读回来的那一侧用原哈希 */
    public static function storedHash(array $o): string
    {
        if (self::applies($o)) {
            $o['data']['schema'] = self::firstSave($o['data']['schema']);
        }

        return PortablePackage::objectHash($o);
    }

    /** 企业里读回来的 $now 是不是还等于包里的 $pkg：原样一致（规则上线前装的老看板），或只差系统自动补的缺省 */
    public static function untouched(array $pkg, array $now): bool
    {
        return in_array(PortablePackage::objectHash($now), [PortablePackage::objectHash($pkg), self::storedHash($pkg)], true);
    }
}
