<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * 临时放开「发起人不能复核自己」（只用于客户运维单；代查看、评分规则不受影响）。只认一个截止时间（.env CS_OPS_SELF_REVIEW_UNTIL，ISO 8601 带时区），过点自动恢复双人复核。
 * 写错格式、已过期、或离现在超过 8 天的一律当没配置：不会因为配错变成长期关闭。权限点、二次验证、审计都不受影响。
 */
final class SelfReview
{
    private const MAX_DAYS = 8;

    /** 放开期内返回截止时间，否则 null */
    public static function until(): ?CarbonImmutable
    {
        $v = trim((string) config('custops_ops.self_review_until', ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $v) !== 1) {
            return null;
        }
        try {
            $until = CarbonImmutable::parse($v);
        } catch (Throwable) {
            return null;
        }
        $now = CarbonImmutable::now();

        return $until->gt($now) && $until->lte($now->addDays(self::MAX_DAYS)) ? $until : null;
    }

    /** 单子上给人看的提示；没放开时是空串 */
    public static function notice(): string
    {
        $u = self::until();

        return $u === null ? '' : '【双人复核临时关闭至 '.$u->setTimezone('Asia/Shanghai')->format('m-d H:i').'，提交人可自己通过】';
    }
}
