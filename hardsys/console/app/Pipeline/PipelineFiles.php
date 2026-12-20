<?php

namespace App\Pipeline;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * 流水线工作区的文件读写红线：模型（以及回修）只能写 base-kit `ai-locked.json` 的 `business.allowed`，
 * 永远不能碰 `locked`；路径不许 `..` / 绝对 / 反斜杠 / 控制字符 / 符号链接。
 * glob 语义同 tools/assemble.ps1：`**` 跨目录、`*` 不跨目录。
 */
final class PipelineFiles
{
    /** @var list<string> */
    private array $locked;

    /** @var list<string> */
    private array $allowed;

    /** @param array<string, mixed> $aiLocked ai-locked.json 解码后的内容 */
    public function __construct(array $aiLocked)
    {
        $this->locked = array_values(array_map('strval', (array) ($aiLocked['locked'] ?? [])));
        $this->allowed = array_values(array_map('strval', (array) (($aiLocked['business'] ?? [])['allowed'] ?? [])));
        if ($this->locked === [] || $this->allowed === []) {
            throw new RuntimeException('ai-locked.json 缺 locked / business.allowed');
        }
    }

    public static function fromBaseKit(string $baseKit): self
    {
        $raw = @file_get_contents(rtrim($baseKit, '/').'/ai-locked.json');
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($j)) {
            throw new RuntimeException("读不到 base-kit ai-locked.json：{$baseKit}");
        }

        return new self($j);
    }

    /** @return list<string> */
    public function lockedGlobs(): array
    {
        return $this->locked;
    }

    /** @return list<string> */
    public function allowedGlobs(): array
    {
        return $this->allowed;
    }

    public function isLocked(string $rel): bool
    {
        return $this->matchesAny($rel, $this->locked);
    }

    /** 模型可以写：在 allowed 里、不在 locked 里、路径干净 */
    public function mayWrite(string $rel): bool
    {
        $rel = self::clean($rel);

        return $rel !== null && ! $this->isLocked($rel) && $this->matchesAny($rel, $this->allowed);
    }

    public function write(string $root, string $rel, string $content): string
    {
        $rel = self::clean($rel) ?? throw new RuntimeException("非法路径：{$rel}");
        if (! $this->mayWrite($rel)) {
            throw new RuntimeException("不允许写：{$rel}".($this->isLocked($rel) ? '（ai-locked）' : '（不在 business.allowed）'));
        }
        $abs = rtrim($root, '/').'/'.$rel;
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

    public static function read(string $root, string $rel): ?string
    {
        $rel = self::clean($rel);
        if ($rel === null) {
            return null;
        }
        $abs = rtrim($root, '/').'/'.$rel;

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

    /** glob → 正则：双星加斜杠可空（任意层目录），双星任意，单星不跨斜杠 */
    public static function globToRegex(string $glob): string
    {
        $re = preg_quote($glob, '#');
        $re = str_replace(['\*\*/', '\*\*', '\*'], ['(?:.*/)?', '.*', '[^/]*'], $re);

        return '#^'.$re.'$#';
    }

    /** @param list<string> $globs */
    public function matchesAny(string $rel, array $globs): bool
    {
        foreach ($globs as $g) {
            if (preg_match(self::globToRegex($g), $rel) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 列出目录下全部文件（相对路径，/ 分隔，跳过符号链接与给定顶层目录）。
     *
     * @param  list<string>  $excludeTop
     * @return list<string>
     */
    public static function listFiles(string $root, array $excludeTop = []): array
    {
        $root = rtrim($root, '/');
        if (! is_dir($root)) {
            return [];
        }
        $out = [];
        // 不跟进符号链接（vendor / node_modules 可能是链接，跟进去就是几万个文件），顶层排除目录直接不下钻
        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO),
            static function (\SplFileInfo $info, string $path) use ($root, $excludeTop): bool {
                if ($info->isLink()) {
                    return false;
                }
                $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));

                return ! in_array(explode('/', $rel, 2)[0], $excludeTop, true);
            },
        );
        foreach (new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY) as $path => $info) {
            if ($info->isFile()) {
                $out[] = str_replace('\\', '/', substr((string) $path, strlen($root) + 1));
            }
        }
        sort($out);

        return $out;
    }
}
