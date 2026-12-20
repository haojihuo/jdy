<?php

namespace App\SitePartnerKit\Render;

/**
 * 磁盘位置（config site_kit.storage_root，默认 storage/app/site-kit）：
 *   versions/<id>.zip                 冻结的版本包（提交时写，之后只读）
 *   installed/sections/<type>/        已上架的服务商区块（S1 SectionRegistry 的一个根目录）
 *   installed/themes/<key>/           已上架的服务商主题（S1 ThemeRegistry 的一个根目录）
 *   preview/<随机>/…                  预览临时目录，渲染完即删
 */
final class KitPaths
{
    public static function root(): string
    {
        return rtrim((string) config('site_kit.storage_root', storage_path('app/site-kit')), '/');
    }

    public static function sections(): string
    {
        return self::root().'/installed/sections';
    }

    public static function themes(): string
    {
        return self::root().'/installed/themes';
    }

    public static function versionZip(int $id): string
    {
        return self::root().'/versions/'.$id.'.zip';
    }

    public static function ensure(string $dir): string
    {
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /** 递归删除（只删 site-kit 根目录下面的东西） */
    public static function remove(string $path): void
    {
        $root = realpath(self::root());
        $real = realpath($path);
        if ($root === false || $real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            return;
        }
        if (is_link($real) || is_file($real)) {
            @unlink($real);

            return;
        }
        foreach (scandir($real) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::remove($real.'/'.$f);
            }
        }
        @rmdir($real);
    }
}
