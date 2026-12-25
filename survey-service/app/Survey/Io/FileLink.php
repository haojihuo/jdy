<?php

namespace App\Survey\Io;

use App\Models\SurveyFile;

/**
 * Excel 里的附件链接：指向平台页面，要登录、要有权管理这份问卷才能下载。
 * 签名只管「30 天后失效」和「没被改过」，不代替权限检查。
 */
final class FileLink
{
    public const DAYS = 30;

    public static function url(string $origin, int $companyId, int $surveyId, string $fileId, int $exp): string
    {
        return $origin.'/survey/stats?'.http_build_query(['id' => $surveyId, 'file' => $fileId, 'exp' => $exp, 'sig' => self::sign($companyId, $surveyId, $fileId, $exp)]);
    }

    public static function check(SurveyFile $f, mixed $exp, mixed $sig): void
    {
        $ok = is_string($exp) && ctype_digit($exp) && strlen($exp) <= 11 && is_string($sig)
            && hash_equals(self::sign((int) $f->company_id, (int) $f->survey_id, (string) $f->file_id, (int) $exp), $sig)
            && (int) $exp >= now()->getTimestamp();
        if (! $ok) {
            throw new IoException('SURVEY_LINK_EXPIRED', '这个附件链接已过期，请重新导出答卷', 403);
        }
    }

    /** 平台地址：页面带来的地址只有主机名和配置一致才用，免得有人往导出的文件里塞外站链接 */
    public static function origin(?string $given): string
    {
        $base = (string) (config('survey.console_base') ?: config('survey.public_base'));
        $b = parse_url($base) ?: [];
        $own = ($b['scheme'] ?? 'https').'://'.($b['host'] ?? 'localhost').(isset($b['port']) ? ':'.$b['port'] : '');
        if ($given === null || preg_match('#^https?://[A-Za-z0-9.-]{1,200}(:\d{1,5})?$#', $given) !== 1) {
            return $own;
        }

        return strcasecmp((string) parse_url($given, PHP_URL_HOST), (string) ($b['host'] ?? '')) === 0 ? $given : $own;
    }

    private static function sign(int $companyId, int $surveyId, string $fileId, int $exp): string
    {
        return substr(hash_hmac('sha256', "survey-file|{$companyId}|{$surveyId}|{$fileId}|{$exp}", (string) config('app.key')), 0, 40);
    }
}
