<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

use RuntimeException;

/** 只在一次导出自己的目录里用的几个文件动作。写失败一律抛错（磁盘满时绝不能当成写好了）。 */
final class Fs
{
    public static function mkdir(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('export: mkdir failed');
        }
    }

    /** 先写临时文件再改名：中途断电也只会是旧的或新的 */
    public static function putJson(string $file, mixed $data): void
    {
        $tmp = $file.'.tmp';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json) !== strlen($json) || ! @rename($tmp, $file)) {
            throw new RuntimeException('export: write failed');
        }
    }

    /** @return array<mixed>|null */
    public static function json(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        return is_array($d) ? $d : null;
    }

    /** @return resource */
    public static function open(string $file, string $mode)
    {
        $h = @fopen($file, $mode);
        if ($h === false) {
            throw new RuntimeException('export: open failed');
        }

        return $h;
    }

    /** @param resource $h */
    public static function write($h, string $bytes): void
    {
        if (@fwrite($h, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('export: write failed');
        }
    }

    /** @param resource $h */
    public static function close($h): void
    {
        if (! fflush($h) || ! fclose($h)) {
            throw new RuntimeException('export: write failed');
        }
    }

    /** @param resource $h */
    public static function line($h, mixed $data): void
    {
        self::write($h, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n");
    }

    /** @return \Generator<int, array<mixed>> 一行一条 */
    public static function lines(string $file): \Generator
    {
        if (! is_file($file)) {
            return;
        }
        $h = self::open($file, 'rb');
        try {
            while (($line = fgets($h)) !== false) {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($h);
        }
    }

    /**
     * 边读边写，返回 [字节数, sha256]。
     *
     * @param  resource  $in
     * @return array{int, string}
     */
    public static function pump($in, string $to, ?callable $tick = null): array
    {
        $out = self::open($to, 'wb');
        $hash = hash_init('sha256');
        $n = 0;
        while (! feof($in)) {
            $buf = fread($in, 1 << 20);
            if ($buf === false) {
                throw new RuntimeException('export: read failed');
            }
            self::write($out, $buf);
            hash_update($hash, $buf);
            $n += strlen($buf);
            if ($tick !== null) {
                $tick();
            }
        }
        self::close($out);

        return [$n, hash_final($hash)];
    }

    /** 删掉一个目录；不跟着软链接走 */
    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::remove($path.'/'.$f);
            }
        }
        @rmdir($path);
    }
}
