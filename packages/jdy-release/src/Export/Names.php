<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

/** 包里的文件名。名字来自客户自己填的内容，所以这里是防「解压到包外面」的唯一关口，各服务都用它。 */
final class Names
{
    private const RESERVED = '/^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\.|$)/i';

    /** 一层目录名或文件名：没有斜杠、控制字符、头尾的点；过长截断（留住扩展名） */
    public static function clean(mixed $name, string $fallback, int $max = 60): string
    {
        $s = mb_scrub(is_scalar($name) ? (string) $name : '', 'UTF-8');
        $s = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $s);
        $s = (string) preg_replace('/[\/\\\\:*?"<>|]+/u', '_', $s);
        $s = (string) preg_replace('/\.{2,}/', '_', $s);
        // 不能用 trim：它按字节削，「一」这类最后一个字节和全角空格相同的字会被削坏
        $s = (string) preg_replace('/^[ .\x{3000}]+|[ .\x{3000}]+$/u', '', $s);
        if (mb_strlen($s) > $max) {
            $ext = preg_match('/\.[A-Za-z0-9]{1,8}$/', $s, $m) === 1 ? $m[0] : '';
            $s = rtrim(mb_substr($s, 0, max(1, $max - strlen($ext) - 1)), ' .').'…'.$ext;
        }
        if ($s === '' || $s === '_') {
            return $fallback;
        }

        return preg_match(self::RESERVED, $s) === 1 ? '_'.$s : $s;
    }

    /**
     * 同一层里重名就加序号（不分大小写：Windows 上 a.txt 和 A.txt 是同一个文件）。
     *
     * @param  array<string, true>  $used
     */
    public static function unique(array &$used, string $name): string
    {
        $try = $name;
        for ($i = 2; isset($used[mb_strtolower($try)]); $i++) {
            $try = preg_match('/^(.+)(\.[A-Za-z0-9]{1,8})$/u', $name, $m) === 1 ? $m[1].'-'.$i.$m[2] : $name.'-'.$i;
        }
        $used[mb_strtolower($try)] = true;

        return $try;
    }

    /** 打包前再核一次整条路径 */
    public static function safe(string $path): bool
    {
        if ($path === '' || strlen($path) > 1000 || preg_match('/[\x00-\x1f\\\\]/', $path) === 1) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return preg_match('/^[A-Za-z]:/', $path) !== 1;
    }
}
