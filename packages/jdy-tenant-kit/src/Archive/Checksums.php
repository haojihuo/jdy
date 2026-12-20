<?php

namespace Jdy2\TenantKit\Archive;

use Jdy2\TenantKit\Support\Canonical;

/**
 * checksums.json：覆盖 signature.json（和它自己）以外的全部文件，{alg: sha256, files: {路径: 十六进制}}，按路径排序。
 * 签名只签 manifest + checksums 的规范化字节，所以改任何一个文件都会让校验和对不上、进而签名失效（04 §1.6）。
 */
final class Checksums
{
    public const FILE = 'checksums.json';

    public const EXCLUDE = ['checksums.json', 'signature.json'];

    /** @param array<string, string> $files 路径 => 字节 @return array{alg: string, files: array<string, string>} */
    public static function compute(array $files): array
    {
        $out = [];
        foreach ($files as $path => $bytes) {
            if (! in_array($path, self::EXCLUDE, true)) {
                $out[(string) $path] = hash('sha256', $bytes);
            }
        }
        ksort($out, SORT_STRING);

        return ['alg' => 'sha256', 'files' => $out];
    }

    /**
     * @param  array<string, string>  $files  实际读到的文件
     * @return list<string> 不一致的路径（多出来的、缺的、改过的）；空 = 通过
     */
    public static function verify(array $checksums, array $files): array
    {
        $want = (array) ($checksums['files'] ?? []);
        $bad = [];
        foreach ($files as $path => $bytes) {
            if (in_array($path, self::EXCLUDE, true)) {
                continue;
            }
            if (! isset($want[$path])) {
                $bad[] = $path.'（不在校验和清单里）';
            } elseif (! hash_equals((string) $want[$path], hash('sha256', $bytes))) {
                $bad[] = $path.'（内容被改过）';
            }
        }
        foreach ($want as $path => $_) {
            if (! array_key_exists($path, $files)) {
                $bad[] = $path.'（缺失）';
            }
        }

        return $bad;
    }

    /** 签名用的规范化字节 */
    public static function signingBytes(array $manifest, array $checksums): string
    {
        return "jdpkg/1\n".Canonical::json($manifest)."\n".Canonical::json($checksums);
    }
}
