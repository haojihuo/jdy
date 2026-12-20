<?php

namespace Jdy2\TenantKit\Support;

/**
 * 号段约定（P5 §3.2、§3.3）。
 *
 *  - 沙箱克隆后把各表 AUTO_INCREMENT 抬到 10 亿：沙箱里 id < 10 亿 = 生产里本来就有的对象（改已有），
 *    id ≥ 10 亿 = 伙伴在沙箱新建的（发布时要安装，生产 id 另发）。
 *  - 伙伴员工的影子 iam_user 从 90 亿起发号：任何配置引用这个号段的成员，发布前 lint 一律拦截。
 */
final class Ids
{
    public const NEW_OBJECT_FLOOR = 1_000_000_000;

    public const PARTNER_MEMBER_FLOOR = 9_000_000_000;

    public static function isNew(int|string|null $id): bool
    {
        return is_numeric($id) && (int) $id >= self::NEW_OBJECT_FLOOR;
    }

    public static function isPartnerMember(int|string|null $id): bool
    {
        return is_numeric($id) && (int) $id >= self::PARTNER_MEMBER_FLOOR;
    }

    /** 从逻辑键里取数字 id：col:42 → 42；field:42/fld_3 → 42 */
    public static function of(string $key): int
    {
        if (preg_match('/^[a-z_]+:(\d+)/', $key, $m)) {
            return (int) $m[1];
        }

        return 0;
    }
}
