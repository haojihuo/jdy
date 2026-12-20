<?php

namespace App\Proto;

use RuntimeException;

/**
 * 原型工作区的文件读写：只允许写业务白名单（src/pages/**、src/components/**、src/proto/**、router.ts、hardsys.json），
 * 不允许 `..`、绝对路径、符号链接逃逸；模型给什么路径都先过这里。
 */
final class ProtoFiles
{
    /** 模型可以写的位置（相对 web 根） */
    private const MODEL_ALLOWED = ['#^src/pages/[A-Za-z0-9_\-/]+\.(vue|ts)$#', '#^src/components/[A-Za-z0-9_\-/]+\.(vue|ts)$#'];

    /** 程序自己写的位置 */
    private const PROGRAM_ALLOWED = ['#^src/proto/[A-Za-z0-9_\-]+\.ts$#', '#^src/router\.ts$#', '#^hardsys\.json$#'];

    public static function modelMayWrite(string $rel): bool
    {
        return self::clean($rel) !== null && self::matches($rel, self::MODEL_ALLOWED);
    }

    public static function programMayWrite(string $rel): bool
    {
        return self::clean($rel) !== null && (self::matches($rel, self::PROGRAM_ALLOWED) || self::matches($rel, self::MODEL_ALLOWED));
    }

    public static function write(string $webDir, string $rel, string $content): string
    {
        $rel = self::clean($rel) ?? throw new RuntimeException("非法路径：{$rel}");
        if (! self::programMayWrite($rel)) {
            throw new RuntimeException("不允许写：{$rel}");
        }
        $abs = rtrim($webDir, '/').'/'.$rel;
        $dir = dirname($abs);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("建目录失败：{$dir}");
        }
        if (is_link($abs)) {
            throw new RuntimeException("目标是符号链接：{$rel}");
        }
        if (@file_put_contents($abs, $content) === false) {
            throw new RuntimeException("写文件失败：{$rel}");
        }

        return $rel;
    }

    public static function read(string $webDir, string $rel): ?string
    {
        $rel = self::clean($rel);
        if ($rel === null) {
            return null;
        }
        $abs = rtrim($webDir, '/').'/'.$rel;

        return is_file($abs) ? (string) file_get_contents($abs) : null;
    }

    /** 规范化相对路径；含 `..`、绝对、反斜杠、控制字符一律 null */
    public static function clean(string $rel): ?string
    {
        $rel = ltrim(str_replace('\\', '/', trim($rel)), './');
        if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/') || preg_match('/[\x00-\x1f]/', $rel)) {
            return null;
        }

        return $rel;
    }

    /** @param list<string> $patterns */
    private static function matches(string $rel, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (preg_match($p, $rel)) {
                return true;
            }
        }

        return false;
    }
}
