<?php

namespace App\Support\Jdy2;

/**
 * 网关侧单文件上限（overlay 新增文件）：只守平台硬上限，企业套餐的上限由 oss-service 判（它拿得到权益快照，超了回 402 弹升级）。
 * JDY2_UPLOAD_MAX_MB（MB，缺省 1024）要和 nginx 的 /api/v1/oss/files 那一段、oss-service 用同一个值。
 * 合同附件 20MB、付款凭证 10MB 仍由控制器自己定。
 */
final class UploadLimit
{
    /** @return array{0: int, 1: array<string, string>} [max 规则用的 KB, 校验提示] */
    public static function rule(): array
    {
        $mb = max(20, (int) config('jdy2_dataplane.upload_max_mb', 1024));

        return [$mb * 1024, ['file.max' => '单个文件不能超过 '.$mb.'MB', 'file.uploaded' => '文件没有传完整，或超过了单个文件的上限']];
    }
}
