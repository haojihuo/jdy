<?php

namespace App\Modules\License\Services;

/** 安装失败原因：installer 给的是技术原文（平台端、日志看），给客户看的用这里翻成能照着做的话 */
final class InstallFailure
{
    /** 客户自己要先处理才装得上（原样重试没用）：额度、权限 */
    public static function needsCustomer(string $raw): bool
    {
        return in_array(self::kind($raw), ['short', 'quota', 'permission'], true);
    }

    public static function explain(?string $raw): string
    {
        $raw = trim((string) $raw);

        return match (self::kind($raw)) {
            'short' => $raw, // 用量自检的原话：哪一项、差多少、怎么办都写清楚了
            'quota' => '企业套餐的额度不够，装不下这个应用。请先升级套餐，或清理不用的系统，再点重试',
            'permission' => '安装账号的权限不够。请用企业超级管理员的账号重新安装',
            'temporary' => '平台服务当时临时出错，这次没有装成功，可以直接重试',
            'text' => $raw,
            default => '处理过程中出错，可以重试；多次不成功请联系平台',
        };
    }

    private static function kind(string $raw): string
    {
        return match (true) {
            $raw === '' => 'unknown',
            str_starts_with($raw, '装不下：') => 'short',
            preg_match('/额度|HTTP 402|QUOTA/iu', $raw) === 1 => 'quota',
            preg_match('/权限|STAFF_FORBIDDEN|HTTP 403/iu', $raw) === 1 => 'permission',
            preg_match('/Server Error|HTTP 5\d\d|query failed|WORKER_INTERRUPTED|worker|timed? ?out|connection|cURL|超时|暂时不可用|没有发出去/iu', $raw) === 1 => 'temporary',
            preg_match('/\p{Han}{2,}/u', $raw) === 1 && preg_match('#https?://|SQLSTATE|Exception#i', $raw) !== 1 => 'text',
            default => 'unknown',
        };
    }
}
