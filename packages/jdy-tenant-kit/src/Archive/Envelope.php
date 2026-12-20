<?php

namespace Jdy2\TenantKit\Archive;

/**
 * 托管包正文加密（M3 §8.1）：AES-256-GCM，密钥只在 installer（JDY2_MARKET_PKG_ENC_KEY_PATH 指向的文件，32 字节原始或 base64）。
 * 防的是「下载包文件离线拆解」，不防已安装企业的管理员。格式：魔数 JDPKGENC1 + 12 字节 IV + 16 字节 tag + 密文；
 * 附加数据（AAD）= 包 sha256，密文挪到别的包名下解不开。
 */
final class Envelope
{
    private const MAGIC = 'JDPKGENC1';

    public static function isSealed(string $bytes): bool
    {
        return str_starts_with($bytes, self::MAGIC);
    }

    public static function seal(string $plain, string $keyPath, string $aad = ''): string
    {
        $key = self::key($keyPath);
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($ct === false) {
            throw new ArchiveException('ENC_FAILED', '包加密失败');
        }

        return self::MAGIC.$iv.$tag.$ct;
    }

    public static function open(string $sealed, string $keyPath, string $aad = ''): string
    {
        if (! self::isSealed($sealed) || strlen($sealed) < strlen(self::MAGIC) + 28) {
            throw new ArchiveException('ENC_FORMAT', '不是加密包');
        }
        $o = strlen(self::MAGIC);
        $plain = openssl_decrypt(substr($sealed, $o + 28), 'aes-256-gcm', self::key($keyPath), OPENSSL_RAW_DATA, substr($sealed, $o, 12), substr($sealed, $o + 12, 16), $aad);
        if ($plain === false) {
            throw new ArchiveException('ENC_AUTH', '包解密失败（密钥不对或内容被改）');
        }

        return $plain;
    }

    private static function key(string $path): string
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            throw new ArchiveException('ENC_KEY_MISSING', '包加密密钥文件不存在或不可读');
        }
        $raw = trim((string) file_get_contents($path));
        $key = strlen($raw) === 32 ? $raw : base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new ArchiveException('ENC_KEY_INVALID', '包加密密钥要 32 字节（原始或 base64）');
        }

        return $key;
    }
}
