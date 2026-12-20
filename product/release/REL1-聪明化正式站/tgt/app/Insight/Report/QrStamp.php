<?php

namespace App\Insight\Report;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * 报告页脚右下角的「扫码查看详情」二维码。
 *
 * 二维码指向手机端报告页（AI_REPORT_VIEW_URL，`{id}` 占位），扫码后先登录再看报告正文。
 * 生成的是 PNG 临时文件，交给 PhpWord 嵌进页脚；render 完由调用方删掉。
 */
class QrStamp
{
    public const TEXT = '扫码查看详情';

    /** 报告的手机端查看地址；未配置 AI_REPORT_VIEW_URL 时返回 null（页脚不印二维码） */
    public static function viewUrl(int $reportId): ?string
    {
        $template = trim((string) config('atomic.report_view_url'));
        if ($template === '') {
            return null;
        }

        return str_contains($template, '{id}')
            ? str_replace('{id}', (string) $reportId, $template)
            : rtrim($template, '/').'/'.$reportId;
    }

    /** 生成二维码 PNG 到临时文件，返回绝对路径 */
    public static function png(string $url, int $scale = 6): string
    {
        $options = new QROptions([
            'version' => QRCode::VERSION_AUTO,
            'eccLevel' => EccLevel::M,
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'scale' => $scale,
            'quietzoneSize' => 1,
            'outputBase64' => false,
            'bgColor' => [255, 255, 255],
            'drawLightModules' => true,
        ]);

        $path = tempnam(sys_get_temp_dir(), 'qr').'.png';
        $bytes = (new QRCode($options))->render($url);
        file_put_contents($path, is_string($bytes) ? $bytes : '');

        return $path;
    }
}
