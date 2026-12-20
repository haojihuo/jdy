<?php

namespace Jdy2\TenantKit\Archive;

use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Support\Canonical;

/**
 * jdpkg/1 打包与读包（M3 §3.2）。
 *
 * 目录：manifest.json、inventory.json、system.json、columns.json、forms/ flows/ prints/<表单>/ pages/ publish/、
 *       datasets/ dataflows/ ai-tools/ messages/ docgen/ qrcodes/ demo/ migrations/、assets/<sha256>.<ext>、checksums.json、signature.json。
 * keys.json **不进包**（只留在平台侧 pkg_builds.keys_json）。
 *
 * 写包确定性：文件按路径排序、JSON 用规范化格式、zip 条目时间固定 —— 同一内容两次打包字节一致（checksums 自然一致）。
 * 读包：ZipGuard 先查目录 → 读 manifest → 校验 checksums → 按 manifest.objects 索引还原对象并逐个核对对象哈希 →
 * 资产按 sha256 核对文件名。任何一步不过抛 ArchiveException，绝不返回半个包。
 */
final class Jdpkg
{
    /** 固定的 zip 条目时间（2026-01-01 00:00:00 UTC） */
    private const MTIME = 1767225600;

    /**
     * 内存里的文件清单（不含 checksums / signature）。
     *
     * @return array<string, string> 路径 => 字节
     */
    public static function files(PortablePackage $pkg): array
    {
        $files = [];
        $index = [];
        $columns = [];
        foreach ($pkg->objects as $key => $o) {
            $type = (string) $o['type'];
            $entry = ['key' => $key, 'type' => $type, 'name' => $o['name'], 'parent' => $o['parent'], 'data' => $o['data'], 'meta' => $o['meta'] === [] ? new \stdClass() : $o['meta']];
            if ($type === 'column') {
                $columns[] = $entry;
                $index[] = ['key' => $key, 'type' => $type, 'file' => 'columns.json', 'hash' => PortablePackage::objectHash($o)];

                continue;
            }
            $path = self::pathOf($key, $type);
            $files[$path] = self::json($entry);
            $index[] = ['key' => $key, 'type' => $type, 'file' => $path, 'hash' => PortablePackage::objectHash($o)];
        }
        if ($columns !== []) {
            // 父在子前、同层按键排序：栏目顺序不进哈希，文件字节也不能依赖内存里的插入顺序
            $depth = static function (array $c) use ($pkg): int {
                $d = 0;
                for ($p = $c['parent']; is_string($p) && str_starts_with($p, 'col:') && $d < 50; $p = $pkg->get($p)['parent'] ?? null) {
                    $d++;
                }

                return $d;
            };
            usort($columns, static fn ($a, $b) => [$depth($a), $a['key']] <=> [$depth($b), $b['key']]);
            $files['columns.json'] = self::json($columns);
        }
        foreach ($pkg->assets as $sha => $a) {
            $files['assets/'.$sha.'.'.$a['ext']] = (string) $a['bytes'];
        }
        usort($index, static fn ($a, $b) => strcmp($a['key'], $b['key']));
        $manifest = $pkg->manifest;
        $manifest['format'] = PortablePackage::FORMAT;
        $manifest['objects'] = $index;
        $manifest['assets'] = array_map(static fn ($sha, $a) => ['sha256' => $sha, 'mime' => $a['mime'], 'ext' => $a['ext'], 'size' => strlen((string) $a['bytes'])], array_keys($pkg->assets), array_values($pkg->assets));
        usort($manifest['assets'], static fn ($a, $b) => strcmp($a['sha256'], $b['sha256']));
        $manifest['content_hash'] = $pkg->contentHash();
        $manifest['integrity'] = ['checksums' => Checksums::FILE, 'signature' => 'signature.json'];
        $files['manifest.json'] = self::json($manifest);
        $files['inventory.json'] = self::json($pkg->inventory === [] ? new \stdClass() : $pkg->inventory);
        ksort($files, SORT_STRING);

        return $files;
    }

    /** 对象业务键 → 包内路径 */
    public static function pathOf(string $key, string $type): string
    {
        $dir = PortablePackage::DIRS[$type] ?? null;
        if ($dir === null) {
            throw new ArchiveException('UNKNOWN_TYPE', '未知的对象类型 '.$type, $key);
        }
        if (str_ends_with($dir, '.json')) {
            return $dir;
        }
        $rest = str_contains($key, ':') ? substr($key, strpos($key, ':') + 1) : $key;
        if (! preg_match('#^[A-Za-z0-9_.\-]+(/[A-Za-z0-9_.\-]+)?$#', $rest) || str_contains($rest, '..')) {
            throw new ArchiveException('BAD_KEY', '业务键不能做文件名：'.$key, $key);
        }

        return $dir.'/'.$rest.'.json';
    }

    /**
     * 打包。$signature 不给 = 草稿包（未签名）。
     *
     * @return string zip 字节
     */
    public static function write(PortablePackage $pkg, ?array $signature = null): string
    {
        $files = self::files($pkg);
        $files[Checksums::FILE] = self::json(Checksums::compute($files));
        if ($signature !== null) {
            $files['signature.json'] = self::json($signature);
        }

        return self::zip($files);
    }

    /** 已有包补签名（package_sign）：manifest / checksums 不动，只加 signature.json */
    public static function withSignature(string $zipBytes, array $signature): string
    {
        $r = self::read($zipBytes);
        $files = $r['files'];
        $files['signature.json'] = self::json($signature);

        return self::zip($files);
    }

    /** 给一个草稿包签名 */
    public static function sign(string $zipBytes, Signer $signer): string
    {
        $r = self::read($zipBytes);

        return self::withSignature($zipBytes, $signer->sign($r['manifest'], $r['checksums']));
    }

    /**
     * 读包并校验。
     *
     * @param  array<string, string>|null  $publicKeys  给了就验签（key_id → base64 公钥），验不过抛 SIGNATURE_INVALID
     * @return array{package: PortablePackage, manifest: array<string, mixed>, checksums: array<string, mixed>, signature: ?array<string, mixed>, signed: bool, files: array<string, string>}
     */
    public static function read(string $zipBytes, ?array $publicKeys = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'jdpkg');
        if ($tmp === false) {
            throw new ArchiveException('IO', '无法创建临时文件');
        }
        try {
            file_put_contents($tmp, $zipBytes);
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) {
                throw new ArchiveException('ZIP_CORRUPT', '不是有效的 zip 包');
            }
            try {
                $entries = ZipGuard::inspect($zip);
                $files = [];
                foreach ($entries as $e) {
                    $bytes = $zip->getFromName($e['name']);
                    if ($bytes === false || strlen($bytes) !== $e['size']) {
                        throw new ArchiveException('ZIP_CORRUPT', '读文件失败', $e['name']);
                    }
                    $files[$e['name']] = $bytes;
                }
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($tmp);
        }
        ksort($files, SORT_STRING);
        if (! isset($files['manifest.json'], $files[Checksums::FILE])) {
            throw new ArchiveException('STRUCTURE', '缺 manifest.json 或 checksums.json');
        }
        $manifest = ZipGuard::decodeJson($files['manifest.json'], 'manifest.json');
        if (($manifest['format'] ?? '') !== PortablePackage::FORMAT) {
            throw new ArchiveException('STRUCTURE', '不是 '.PortablePackage::FORMAT.' 包', 'manifest.json');
        }
        $checksums = ZipGuard::decodeJson($files[Checksums::FILE], Checksums::FILE);
        $bad = Checksums::verify($checksums, $files);
        if ($bad !== []) {
            throw new ArchiveException('CHECKSUM_MISMATCH', '校验和不一致：'.implode('；', array_slice($bad, 0, 5)));
        }
        $signature = isset($files['signature.json']) ? ZipGuard::decodeJson($files['signature.json'], 'signature.json') : null;
        $signed = false;
        if ($publicKeys !== null) {
            if (! Signer::verify($manifest, $checksums, $signature, $publicKeys)) {
                throw new ArchiveException('SIGNATURE_INVALID', $signature === null ? '包没有签名' : '签名验证失败（密钥不对或包被改过）');
            }
            $signed = true;
        }

        $pkg = new PortablePackage(array_diff_key($manifest, array_flip(['objects', 'assets', 'content_hash', 'integrity'])));
        $columns = isset($files['columns.json']) ? ZipGuard::decodeJson($files['columns.json'], 'columns.json') : [];
        $colByKey = [];
        foreach ($columns as $c) {
            $colByKey[(string) ($c['key'] ?? '')] = $c;
        }
        $declared = [];
        foreach ((array) ($manifest['objects'] ?? []) as $ix) {
            $key = (string) ($ix['key'] ?? '');
            $type = (string) ($ix['type'] ?? '');
            if ($type === 'column') {
                $o = $colByKey[$key] ?? null;
            } else {
                $path = self::pathOf($key, $type);
                if ($path !== ($ix['file'] ?? '') || ! isset($files[$path])) {
                    throw new ArchiveException('STRUCTURE', '对象 '.$key.' 的文件缺失或路径不对', $path);
                }
                $o = ZipGuard::decodeJson($files[$path], $path);
            }
            if (! is_array($o) || ($o['key'] ?? null) !== $key || ($o['type'] ?? null) !== $type) {
                throw new ArchiveException('STRUCTURE', '对象 '.$key.' 内容与索引不符', $ix['file'] ?? null);
            }
            $obj = ['key' => $key, 'type' => $type, 'name' => (string) ($o['name'] ?? ''), 'parent' => $o['parent'] ?? null, 'data' => (array) ($o['data'] ?? []), 'meta' => (array) ($o['meta'] ?? [])];
            if (PortablePackage::objectHash($obj) !== ($ix['hash'] ?? '')) {
                throw new ArchiveException('OBJECT_HASH_MISMATCH', '对象 '.$key.' 哈希不一致', $ix['file'] ?? null);
            }
            $pkg->objects[$key] = $obj;
            $declared[$type === 'column' ? 'columns.json' : self::pathOf($key, $type)] = true;
        }
        foreach ($files as $path => $bytes) {
            if (str_starts_with($path, 'assets/')) {
                $sha = (string) pathinfo($path, PATHINFO_FILENAME);
                if (! hash_equals($sha, hash('sha256', $bytes))) {
                    throw new ArchiveException('ASSET_HASH_MISMATCH', '资产内容与文件名不符', $path);
                }
                $mime = 'application/octet-stream';
                foreach ((array) ($manifest['assets'] ?? []) as $a) {
                    if (($a['sha256'] ?? '') === $sha) {
                        $mime = (string) $a['mime'];
                    }
                }
                $pkg->assets[$sha] = ['mime' => $mime, 'ext' => (string) pathinfo($path, PATHINFO_EXTENSION), 'bytes' => $bytes];

                continue;
            }
            if (! in_array($path, ['manifest.json', 'inventory.json', Checksums::FILE, 'signature.json'], true) && ! isset($declared[$path])) {
                throw new ArchiveException('STRUCTURE', '包里有 manifest 没登记的文件', $path);
            }
        }
        $pkg->inventory = isset($files['inventory.json']) ? ZipGuard::decodeJson($files['inventory.json'], 'inventory.json') : [];
        if (isset($manifest['content_hash']) && $manifest['content_hash'] !== $pkg->contentHash()) {
            throw new ArchiveException('CONTENT_HASH_MISMATCH', '整包内容哈希不一致');
        }

        return ['package' => $pkg, 'manifest' => $manifest, 'checksums' => $checksums, 'signature' => $signature, 'signed' => $signed, 'files' => $files];
    }

    /** 包字节的 sha256（包仓库按内容寻址的键） */
    public static function sha256(string $zipBytes): string
    {
        return hash('sha256', $zipBytes);
    }

    public static function json(mixed $v): string
    {
        return (string) json_encode(Canonical::normalize($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION)."\n";
    }

    /** @param array<string, string> $files */
    private static function zip(array $files): string
    {
        ksort($files, SORT_STRING);
        $tmp = tempnam(sys_get_temp_dir(), 'jdpkg');
        if ($tmp === false) {
            throw new ArchiveException('IO', '无法创建临时文件');
        }
        @unlink($tmp);
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new ArchiveException('IO', '无法创建 zip');
        }
        foreach ($files as $path => $bytes) {
            ZipGuard::checkName($path);
            $zip->addFromString($path, $bytes);
            $zip->setCompressionName($path, \ZipArchive::CM_DEFLATE);
            if (method_exists($zip, 'setMtimeName')) {
                $zip->setMtimeName($path, self::MTIME);
            }
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
