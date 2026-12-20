<?php

namespace App\Site\Assets;

use App\Site\Models\Site;
use App\Site\Models\SiteAsset;
use App\Site\Publish\PublishFs;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use Illuminate\Http\UploadedFile;

/**
 * 素材上传（S1-接口 §8）：图片 jpg / png / webp / gif（不收 svg：能带脚本），文件 pdf / doc(x) / xls(x)。
 * 类型按文件内容（finfo）判断，扩展名由我们按类型定，不用客户的文件名；按 sha256 去重。
 * 图片自动出 480 / 960 / 1600 宽的 webp（比原图窄才出），给 $srcset 用（S2）。
 * 文件放 <发布根>/<site_id>/media/，所有版本通过 _media 软链共享。
 */
class AssetService
{
    private const IMAGE = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    private const FILE = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    public function __construct(private readonly PublishFs $fs) {}

    public function store(Site $site, SiteActor $actor, UploadedFile $file): SiteAsset
    {
        if (! $file->isValid()) {
            throw new SiteException(422, 'SITE_ASSET_INVALID', '上传失败');
        }
        $bytes = (int) $file->getSize();
        if ($bytes <= 0 || $bytes > (int) config('site.asset_max_bytes', 10485760)) {
            throw new SiteException(413, 'SITE_ASSET_TOO_LARGE', '文件不能超过 '.round((int) config('site.asset_max_bytes') / 1048576).'MB');
        }
        if (SiteAsset::query()->where('site_id', $site->id)->count() >= (int) config('site.asset_max_per_site', 2000)) {
            throw new SiteException(422, 'SITE_ASSET_LIMIT', '素材数量已达上限');
        }
        $path = (string) $file->getRealPath();
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $isImage = isset(self::IMAGE[$mime]);
        if (! $isImage && ! isset(self::FILE[$mime])) {
            throw new SiteException(422, 'SITE_ASSET_TYPE', '只能上传 jpg / png / webp / gif 图片，或 pdf / Word / Excel 文件');
        }
        $width = null;
        $height = null;
        if ($isImage) {
            $info = @getimagesize($path);
            if (! is_array($info) || $info[0] <= 0 || $info[1] <= 0 || $info[0] > 10000 || $info[1] > 10000 || $info[0] * $info[1] > 50_000_000) {
                throw new SiteException(422, 'SITE_ASSET_IMAGE', '图片无法识别或尺寸过大');
            }
            [$width, $height] = [(int) $info[0], (int) $info[1]];
        }
        $sha = hash_file('sha256', $path);
        $existing = SiteAsset::query()->where('site_id', $site->id)->where('sha256', $sha)->first();
        if ($existing !== null) {
            return $existing;
        }
        $ext = $isImage ? self::IMAGE[$mime] : self::FILE[$mime];
        $media = $this->fs->mediaDir($site->id);
        if (! is_dir($media) && ! @mkdir($media, 0755, true) && ! is_dir($media)) {
            throw new SiteException(500, 'SITE_FS_ERROR', '素材目录不可写');
        }
        $name = substr($sha, 0, 32).'.'.$ext;
        $this->fs->write($media, $name, (string) file_get_contents($path));
        $variants = $isImage ? $this->variants($path, $media, substr($sha, 0, 32), (int) $width, $mime) : [];
        $original = self::displayName($file->getClientOriginalName());

        return SiteAsset::query()->create([
            'site_id' => $site->id,
            'company_id' => $site->company_id,
            'kind' => $isImage ? 'image' : 'file',
            'name' => $original,
            'mime' => $mime,
            'bytes' => $bytes,
            'sha256' => $sha,
            'path' => $site->id.'/media/'.$name,
            'width' => $width,
            'height' => $height,
            'variants' => $variants === [] ? null : $variants,
            'created_by' => $actor->userId,
        ]);
    }

    /** @return array<string, string> */
    private function variants(string $src, string $media, string $base, int $width, string $mime): array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp') || $mime === 'image/gif') {
            return [];
        }
        $img = @imagecreatefromstring((string) file_get_contents($src));
        if ($img === false) {
            return [];
        }
        $h = imagesy($img);
        $out = [];
        foreach ((array) config('site.asset_widths', [480, 960, 1600]) as $w) {
            $w = (int) $w;
            if ($w <= 0 || $w >= $width) {
                continue;
            }
            $nh = max(1, (int) round($h * $w / $width));
            $dst = imagecreatetruecolor($w, $nh);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $w, $nh, $width, $h);
            ob_start();
            imagewebp($dst, null, 80);
            $data = (string) ob_get_clean();
            imagedestroy($dst);
            if ($data === '') {
                continue;
            }
            $name = $base.'-'.$w.'.webp';
            $this->fs->write($media, $name, $data);
            $out[(string) $w] = basename(dirname($media)).'/media/'.$name;
        }
        imagedestroy($img);

        return $out;
    }

    /** 显示用的原文件名：去路径、控制字符，截 100 字 */
    private static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F<>"\'`]/u', '', $name);

        return mb_substr($name !== '' ? $name : 'file', 0, 100);
    }
}
