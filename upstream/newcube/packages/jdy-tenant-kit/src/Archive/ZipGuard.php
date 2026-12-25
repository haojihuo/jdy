<?php

namespace Jdy2\TenantKit\Archive;

/**
 * 压缩包安全（M3 §8.1）：在解压 / 读取任何内容之前先过一遍目录。
 *  - 拒绝 zip-slip（..、绝对路径、反斜杠、盘符、NUL）、符号链接、重名；
 *  - 文件数 ≤ 5000、解压后合计 ≤ 500MB、单个 JSON ≤ 20MB、压缩比炸弹（> 200 倍且 > 1MB）；
 *  - 只允许白名单扩展名；JSON 嵌套深度 ≤ 64（decodeJson 解析时限制）。
 * 包只在内存里按名读取（ZipArchive::getFromName），从不解压到磁盘。
 */
final class ZipGuard
{
    public const MAX_FILES = 5000;

    public const MAX_TOTAL = 500 * 1024 * 1024;

    public const MAX_JSON = 20 * 1024 * 1024;

    public const MAX_DEPTH = 64;

    public const MAX_RATIO = 200;

    public const EXTENSIONS = ['json', 'ndjson', 'md', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'pdf', 'bin', 'xlsx', 'docx', 'txt', 'csv', 'mp4', 'mp3'];

    /** @return list<array{name: string, size: int, csize: int}> */
    public static function inspect(\ZipArchive $zip): array
    {
        $n = $zip->numFiles;
        if ($n > self::MAX_FILES) {
            throw new ArchiveException('ZIP_TOO_MANY_FILES', '包里文件数 '.$n.' 超过上限 '.self::MAX_FILES);
        }
        $total = 0;
        $seen = [];
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                throw new ArchiveException('ZIP_CORRUPT', '读不出第 '.$i.' 个条目');
            }
            $name = (string) $st['name'];
            self::checkName($name);
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                throw new ArchiveException('ZIP_SYMLINK', '包里不允许符号链接', $name);
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            $key = strtolower($name);
            if (isset($seen[$key])) {
                throw new ArchiveException('ZIP_DUPLICATE', '包里有重名文件', $name);
            }
            $seen[$key] = true;
            $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ext, self::EXTENSIONS, true)) {
                throw new ArchiveException('ZIP_EXTENSION', '不允许的文件类型 .'.$ext, $name);
            }
            $size = (int) $st['size'];
            $csize = (int) $st['comp_size'];
            if ($ext === 'json' && $size > self::MAX_JSON) {
                throw new ArchiveException('ZIP_JSON_TOO_LARGE', 'JSON 文件超过 20MB', $name);
            }
            if ($size > 1024 * 1024 && $csize > 0 && $size / $csize > self::MAX_RATIO) {
                throw new ArchiveException('ZIP_BOMB', '压缩比异常（疑似压缩炸弹）', $name);
            }
            $total += $size;
            if ($total > self::MAX_TOTAL) {
                throw new ArchiveException('ZIP_TOO_LARGE', '解压后合计超过 500MB');
            }
            $out[] = ['name' => $name, 'size' => $size, 'csize' => $csize];
        }

        return $out;
    }

    public static function checkName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
            throw new ArchiveException('ZIP_SLIP', '非法路径', $name);
        }
        foreach (explode('/', $name) as $seg) {
            if ($seg === '..' || $seg === '.') {
                throw new ArchiveException('ZIP_SLIP', '路径里不允许 . 或 ..', $name);
            }
        }
        if (strlen($name) > 255) {
            throw new ArchiveException('ZIP_SLIP', '路径过长', $name);
        }
    }

    /** 带深度限制的 JSON 解析 @return array<mixed> */
    public static function decodeJson(string $bytes, string $name): array
    {
        try {
            $v = json_decode($bytes, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new ArchiveException(str_contains($e->getMessage(), 'depth') ? 'JSON_TOO_DEEP' : 'JSON_INVALID', 'JSON 解析失败：'.$e->getMessage(), $name);
        }
        if (! is_array($v)) {
            throw new ArchiveException('JSON_INVALID', 'JSON 顶层必须是对象或数组', $name);
        }

        return $v;
    }
}
