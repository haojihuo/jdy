<?php

namespace App\Modules\SiteItems\Services;

use App\Support\MarketException;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * 素材包存储：按内容哈希存 <dir>/<sha 前 2 位>/<sha>.zip（同一个包只存一份、不可改）。
 * 盘 = config('market_site_items.disk')（默认 local；生产接 OSS 时配 s3 兼容盘，见 config.php）。
 * 读回时再算一次 sha，对不上当损坏处理（防止存储被篡改后把未审内容带上线）。
 */
final class PackageStore
{
    public function put(string $bytes): array
    {
        $sha = hash('sha256', $bytes);
        $path = $this->path($sha);
        $disk = Storage::disk($this->disk());
        if (! $disk->exists($path)) {
            $disk->put($path, $bytes);
        }

        return ['disk' => $this->disk(), 'path' => $path, 'sha256' => $sha, 'bytes' => strlen($bytes)];
    }

    public function get(string $sha, ?string $disk = null, ?string $path = null): string
    {
        $d = Storage::disk($disk ?: $this->disk());
        $p = $path ?: $this->path($sha);
        if (! $d->exists($p)) {
            throw MarketException::notFound('素材包文件不存在');
        }
        $bytes = (string) $d->get($p);
        if (! hash_equals($sha, hash('sha256', $bytes))) {
            throw new MarketException('SITE_PACKAGE_CORRUPT', '素材包文件校验失败', 500);
        }

        return $bytes;
    }

    /** 取包里的一个文件（截图预览用）；路径要在 manifest 截图清单里，调用方负责白名单 */
    public function entry(string $bytes, string $name): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mks');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive;
        try {
            if ($zip->open($tmp) !== true) {
                return null;
            }
            $data = $zip->getFromName($name);
            $zip->close();

            return $data === false ? null : $data;
        } finally {
            @unlink($tmp);
        }
    }

    public function path(string $sha): string
    {
        return trim((string) config('market_site_items.dir', 'site-packages'), '/').'/'.substr($sha, 0, 2).'/'.$sha.'.zip';
    }

    private function disk(): string
    {
        return (string) config('market_site_items.disk', 'local');
    }
}
