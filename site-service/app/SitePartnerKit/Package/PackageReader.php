<?php

namespace App\SitePartnerKit\Package;

use ZipArchive;

/**
 * 包 → 文件表（path => 原始字节）。两种来源：zip（上传 / Q1 传 base64）、文件表 JSON（工作台在线编辑）。
 * 这里只做**容器层**检查（大小、数量、压缩比、路径、软链、重名）；内容规则在 KitValidator。
 * 任何容器层错误都直接返回 null（不尝试「修好」一个可疑的包）。
 */
final class PackageReader
{
    /** 允许的位置（Q2-包格式 §1） */
    public const NAME = '[a-z0-9][a-z0-9_-]{0,59}';

    public const PATTERNS = [
        '#^manifest\.json$#',
        '#^schema\.json$#',
        '#^style\.css$#',
        '#^fixture\.json$#',
        '#^README\.md$#',
        '#^templates/'.self::NAME.'\.mustache$#',
        '#^screenshots/(desktop|mobile)\.(png|jpg|jpeg|webp)$#',
        '#^images/'.self::NAME.'\.(png|jpg|jpeg|webp|gif)$#',
    ];

    /** 每类文件的大小上限（字节） */
    public static function limitFor(string $path): int
    {
        return match (true) {
            $path === 'manifest.json' => 16 * 1024,
            $path === 'schema.json' => 64 * 1024,
            $path === 'fixture.json' => 256 * 1024,
            $path === 'style.css' => 100 * 1024,
            $path === 'README.md' => 20 * 1024,
            str_starts_with($path, 'templates/') => 64 * 1024,
            default => 1024 * 1024,   // 图片、截图
        };
    }

    public static function isBinary(string $path): bool
    {
        return str_starts_with($path, 'images/') || str_starts_with($path, 'screenshots/');
    }

    public static function allowedPath(string $path): bool
    {
        foreach (self::PATTERNS as $p) {
            if (preg_match($p, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string>|null */
    public static function fromZip(string $bytes, KitIssues $issues): ?array
    {
        $cfg = (array) config('site_kit', []);
        $maxZip = (int) ($cfg['max_zip_bytes'] ?? 5 * 1024 * 1024);
        if (strlen($bytes) > $maxZip) {
            $issues->error('KIT_TOO_LARGE', '包太大：'.self::mb(strlen($bytes)).'，上限 '.self::mb($maxZip));

            return null;
        }
        if (! class_exists(ZipArchive::class) || strlen($bytes) < 22 || ! str_starts_with($bytes, "PK\x03\x04")) {
            $issues->error('KIT_ZIP_INVALID', '不是有效的 zip 文件');

            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'kitzip');
        if ($tmp === false) {
            $issues->error('KIT_ZIP_INVALID', '无法读取 zip');

            return null;
        }
        try {
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive;
            if ($zip->open($tmp, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                $issues->error('KIT_ZIP_INVALID', '不是有效的 zip 文件');

                return null;
            }
            $raw = [];
            $total = 0;
            $maxFiles = (int) ($cfg['max_files'] ?? 64);
            $maxTotal = (int) ($cfg['max_unzipped_bytes'] ?? 12 * 1024 * 1024);
            $maxRatio = (int) ($cfg['max_ratio'] ?? 100);
            if ($zip->numFiles > $maxFiles * 4) {
                $issues->error('KIT_TOO_LARGE', '包里的文件太多（上限 '.$maxFiles.' 个）');
                $zip->close();

                return null;
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i);
                if ($st === false) {
                    $issues->error('KIT_ZIP_INVALID', 'zip 目录损坏');
                    $zip->close();

                    return null;
                }
                $name = (string) $st['name'];
                if (str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store') {
                    $issues->warn('KIT_FILE_IGNORED', '已忽略系统文件 '.mb_substr($name, 0, 80));

                    continue;
                }
                if (str_ends_with($name, '/')) {
                    continue;   // 目录项
                }
                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000)) {
                    $issues->error('KIT_PATH_INVALID', '包里不能有软链接：'.mb_substr($name, 0, 80), $name);
                    $zip->close();

                    return null;
                }
                $size = (int) $st['size'];
                $comp = max(1, (int) $st['comp_size']);
                if ($size > 64 && intdiv($size, $comp) > $maxRatio) {
                    $issues->error('KIT_ZIP_BOMB', '文件压缩比异常（疑似压缩炸弹）：'.mb_substr($name, 0, 80), $name);
                    $zip->close();

                    return null;
                }
                $total += $size;
                if ($total > $maxTotal) {
                    $issues->error('KIT_TOO_LARGE', '解压后超过 '.self::mb($maxTotal));
                    $zip->close();

                    return null;
                }
                $limit = self::limitFor($name);
                if ($size > $limit) {
                    $issues->error('KIT_FILE_TOO_LARGE', '文件太大：'.mb_substr($name, 0, 80).'（上限 '.self::kb($limit).'）', $name);

                    continue;
                }
                // 按声明大小 + 1 读：解压出来比声明的大 = 篡改过的目录，拒
                $data = $zip->getFromIndex($i, $size + 1);
                if ($data === false || strlen($data) !== $size) {
                    $issues->error('KIT_ZIP_INVALID', '文件读不出来或大小不符：'.mb_substr($name, 0, 80), $name);
                    $zip->close();

                    return null;
                }
                $raw[$name] = $data;
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }

        return self::checkPaths($raw, $issues);
    }

    /**
     * 文件表：{path: "文本"} 或 {path: "base64:..."}（图片必须 base64）。
     *
     * @param  array<mixed>  $files
     * @return array<string, string>|null
     */
    public static function fromFileMap(array $files, KitIssues $issues): ?array
    {
        $cfg = (array) config('site_kit', []);
        $raw = [];
        $total = 0;
        if (count($files) > (int) ($cfg['max_files'] ?? 64)) {
            $issues->error('KIT_TOO_LARGE', '文件太多（上限 '.(int) ($cfg['max_files'] ?? 64).' 个）');

            return null;
        }
        foreach ($files as $path => $content) {
            if (! is_string($path) || ! is_string($content)) {
                $issues->error('KIT_PATH_INVALID', '文件表格式不对');

                return null;
            }
            if (self::isBinary($path)) {
                if (! str_starts_with($content, 'base64:')) {
                    $issues->error('KIT_IMAGE_INVALID', '图片要用 base64: 前缀传：'.mb_substr($path, 0, 80), $path);

                    continue;
                }
                $bin = base64_decode(substr($content, 7), true);
                if ($bin === false) {
                    $issues->error('KIT_IMAGE_INVALID', 'base64 解不开：'.mb_substr($path, 0, 80), $path);

                    continue;
                }
                $content = $bin;
            }
            $total += strlen($content);
            if ($total > (int) ($cfg['max_unzipped_bytes'] ?? 12 * 1024 * 1024)) {
                $issues->error('KIT_TOO_LARGE', '文件总量超过上限');

                return null;
            }
            if (strlen($content) > self::limitFor($path)) {
                $issues->error('KIT_FILE_TOO_LARGE', '文件太大：'.mb_substr($path, 0, 80).'（上限 '.self::kb(self::limitFor($path)).'）', $path);

                continue;
            }
            $raw[$path] = $content;
        }

        return self::checkPaths($raw, $issues);
    }

    /**
     * 路径白名单 + 大小写重名。
     *
     * @param  array<string, string>  $raw
     * @return array<string, string>|null
     */
    private static function checkPaths(array $raw, KitIssues $issues): ?array
    {
        $seen = [];
        $out = [];
        $images = 0;
        foreach ($raw as $path => $data) {
            $path = (string) $path;
            if ($path === '' || strlen($path) > 120 || str_contains($path, '\\') || str_contains($path, '..') || str_starts_with($path, '/')
                || preg_match('/[\x00-\x20\x7F]/', $path) === 1) {
                $issues->error('KIT_PATH_INVALID', '文件路径不合法：'.mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '?', $path) ?? '', 0, 80), mb_substr($path, 0, 80));

                return null;
            }
            $lower = strtolower($path);
            if (isset($seen[$lower])) {
                $issues->error('KIT_PATH_INVALID', '文件名大小写重复：'.$path, $path);

                return null;
            }
            $seen[$lower] = true;
            if (! self::allowedPath($path)) {
                $issues->error('KIT_FILE_UNEXPECTED', '包里不能有这个文件（只认 manifest/schema/fixture/style/README、templates/、screenshots/、images/）：'.mb_substr($path, 0, 80), mb_substr($path, 0, 80));

                continue;
            }
            if (str_starts_with($path, 'images/') && ++$images > (int) config('site_kit.max_images', 40)) {
                $issues->error('KIT_TOO_LARGE', '包内图片最多 '.(int) config('site_kit.max_images', 40).' 张', $path);

                continue;
            }
            $out[$path] = $data;
        }
        ksort($out);

        return $out;
    }

    /**
     * 内容哈希：与 zip 打包方式无关（排序后的 路径 + 每个文件 sha256）。Q1 自己调校验会得到同一个值。
     *
     * @param  array<string, string>  $files
     */
    public static function contentHash(array $files): string
    {
        ksort($files);
        $h = hash_init('sha256');
        foreach ($files as $p => $d) {
            hash_update($h, $p."\0".hash('sha256', $d)."\n");
        }

        return hash_final($h);
    }

    /**
     * 文件表 → zip（固定时间戳、按路径排序，同内容 → 同字节）。
     *
     * @param  array<string, string>  $files
     */
    public static function toZip(array $files): string
    {
        ksort($files);
        $tmp = tempnam(sys_get_temp_dir(), 'kitout');
        if ($tmp === false) {
            throw new \RuntimeException('tempnam failed');
        }
        try {
            $zip = new ZipArchive;
            $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
            foreach ($files as $p => $d) {
                $zip->addFromString($p, $d);
                if (method_exists($zip, 'setMtimeName')) {
                    $zip->setMtimeName($p, 1798761600);   // 2027-01-01，固定
                }
            }
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * 文件表 → API 形状（文本原样、二进制 base64: 前缀）。
     *
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    public static function toFileMap(array $files): array
    {
        $out = [];
        foreach ($files as $p => $d) {
            $out[$p] = self::isBinary($p) ? 'base64:'.base64_encode($d) : $d;
        }

        return $out;
    }

    private static function mb(int $b): string
    {
        return round($b / 1048576, 2).' MB';
    }

    private static function kb(int $b): string
    {
        return $b >= 1048576 ? self::mb($b) : intdiv($b, 1024).' KB';
    }
}
