<?php

namespace App\SitePartnerKit\Package;

/**
 * 按文件头认图片类型（不信扩展名）；不收 SVG（能带脚本）。
 */
final class ImageSniffer
{
    public const MAX_SIDE = 4096;

    /** @return string|null png / jpeg / gif / webp */
    public static function type(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'gif',
            strlen($bytes) > 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    public static function mime(string $type): string
    {
        return 'image/'.$type;
    }

    /** 检查：真实类型与扩展名一致、尺寸合理。返回错误说明或 null */
    public static function check(string $path, string $bytes): ?string
    {
        $type = self::type($bytes);
        if ($type === null) {
            return '不是 png / jpg / webp / gif 图片（按文件内容判断；不收 SVG）';
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $want = $ext === 'jpg' ? 'jpeg' : $ext;
        if ($want !== $type) {
            return '扩展名 .'.$ext.' 和真实类型 '.$type.' 不一致';
        }
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || (int) $info[0] < 1 || (int) $info[1] < 1) {
            return '图片读不出尺寸（文件损坏？）';
        }
        if ((int) $info[0] > self::MAX_SIDE || (int) $info[1] > self::MAX_SIDE) {
            return '图片宽高不能超过 '.self::MAX_SIDE;
        }

        return null;
    }

    public static function dataUri(string $bytes): string
    {
        $type = self::type($bytes);

        return $type === null ? '' : 'data:'.self::mime($type).';base64,'.base64_encode($bytes);
    }
}
