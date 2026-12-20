<?php

namespace App\Support;

use App\Jdy2Billing\BillingGate;

/**
 * 单文件上限跟着企业套餐走（overlay 新增文件；计量项 single_file_mb：20 / 50 / 200 / 1024 / 不限）。
 * 上游写死 20MB，付费版本承诺的大文件传不上来。
 *   - 套餐不限 → 平台硬上限 JDY2_UPLOAD_MAX_MB（缺省 1024）；
 *   - 有上限 → 取两者较小的；
 *   - 计费没配置 / 不可用 → 保持上游的 20MB。
 * 正常超限在 Jdy2BillingOssQuota 那里先回 402（带升级信息），这里是兜底。
 */
final class Jdy2UploadLimit
{
    public const FALLBACK_MB = 20;

    /** @return array{0: int, 1: array<string, string>} [max 规则用的 KB, 校验提示] */
    public static function rule(int $companyId): array
    {
        $mb = self::megabytes($companyId);

        return [$mb * 1024, ['file.max' => '单个文件不能超过 '.$mb.'MB', 'file.uploaded' => '文件没有传完整，或超过了单个文件的上限']];
    }

    public static function megabytes(int $companyId): int
    {
        $cap = max(self::FALLBACK_MB, (int) config('jdy2_oss.upload_hard_max_mb', 1024));
        $limit = $companyId > 0 ? BillingGate::effectiveLimit($companyId, 'single_file_mb') : null;
        if ($limit === null) {
            return self::FALLBACK_MB;
        }

        return $limit < 0 ? $cap : min($limit, $cap);
    }
}
