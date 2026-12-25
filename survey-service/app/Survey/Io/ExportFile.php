<?php

namespace App\Survey\Io;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** 导出的临时文件：下载完就删；中途断开留下的，下次导出时把 2 小时前的清掉 */
final class ExportFile
{
    public static function path(string $tag): string
    {
        $dir = storage_path('app/private/exports');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        foreach (glob($dir.'/svio-*.xlsx') ?: [] as $f) {
            if ((int) @filemtime($f) < time() - 7200) {
                @unlink($f);
            }
        }

        return $dir.'/svio-'.$tag.'-'.bin2hex(random_bytes(8)).'.xlsx';
    }

    public static function download(string $path, string $name): BinaryFileResponse
    {
        $name = trim((string) preg_replace('/[\\\\\/:*?"<>|%\x00-\x1f]+/u', '_', $name));

        return response()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }
}
