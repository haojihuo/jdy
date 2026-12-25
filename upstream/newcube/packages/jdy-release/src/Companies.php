<?php

declare(strict_types=1);

namespace Jdy2\Release;

/**
 * 不可清理名单（契约 67 §0-4）。写死在程序里：后台、数据库、环境变量都改不掉，要改只能改这个文件并重新发布。
 * 同一个编号在开发服和正式不是同一家企业，所以按环境分开写。契约 60 的单系统清理也引用这一份。
 */
final class Companies
{
    private const NEVER = [
        Site::DEV => [1, 24],
        Site::PROD => [1, 20],
    ];

    /** 开发服只有这里列出的、为测试新建的企业才允许真清除；没列的只列清单 */
    private const DEV_PURGE_OK = [];

    /** 不能真清除的原因；null = 名单这一关过了（其他各关照查） */
    public static function purgeRefusal(?string $site, int $companyId): ?string
    {
        if ($site !== Site::DEV && $site !== Site::PROD) {
            return '认不出当前是哪个环境';
        }
        if ($companyId <= 0) {
            return '企业编号不对';
        }
        if (self::isProtected($site, $companyId)) {
            return '在不可清理名单里';
        }
        if ($site === Site::DEV && ! in_array($companyId, self::DEV_PURGE_OK, true)) {
            return '开发服只允许清除专门新建的测试企业';
        }

        return null;
    }

    public static function isProtected(?string $site, int $companyId): bool
    {
        if (! isset(self::NEVER[(string) $site])) {
            // 认不出环境：两边名单都算
            return in_array($companyId, array_merge(...array_values(self::NEVER)), true);
        }

        return in_array($companyId, self::NEVER[(string) $site], true);
    }

    /** 快进时间（--now）只给开发服的测试企业用 */
    public static function mayTravel(?string $site, int $companyId): bool
    {
        return $site === Site::DEV && in_array($companyId, self::DEV_PURGE_OK, true);
    }
}
