<?php

namespace Jdy2\TenantKit\Archive;

/**
 * 包签名（M3 §8.1、04 §1.6）：Ed25519（PHP sodium），签 manifest + checksums 的规范化字节。
 *
 * 密钥只从**文件路径**读（.env 只写 JDY2_MARKET_SIGN_KEY_PATH / KEY_ID，不写值，契约 §10-6）；文件内容可以是
 * 64 字节原始私钥、它的 base64，或 32 字节种子的 base64。一期伙伴不持有私钥，审核通过时平台代签。
 * 验签时机：上传或打包入库、审核通过、每次安装和升级前（防仓库文件被改）—— installer 调 verify()。
 */
final class Signer
{
    public const ALG = 'ed25519';

    public function __construct(private readonly string $keyId, private readonly string $secretKeyPath) {}

    /** @return array{alg: string, key_id: string, signed_at: string, sig: string} */
    public function sign(array $manifest, array $checksums): array
    {
        $sk = self::loadSecretKey($this->secretKeyPath);
        $sig = sodium_crypto_sign_detached(Checksums::signingBytes($manifest, $checksums), $sk);
        sodium_memzero($sk);

        return ['alg' => self::ALG, 'key_id' => $this->keyId, 'signed_at' => gmdate('c'), 'sig' => base64_encode($sig)];
    }

    /**
     * @param  array<string, string>  $publicKeys  key_id → base64 公钥（轮换期间新旧并存）
     */
    public static function verify(array $manifest, array $checksums, ?array $signature, array $publicKeys): bool
    {
        if ($signature === null || ($signature['alg'] ?? '') !== self::ALG) {
            return false;
        }
        $pk = $publicKeys[(string) ($signature['key_id'] ?? '')] ?? null;
        $sig = base64_decode((string) ($signature['sig'] ?? ''), true);
        $pk = $pk !== null ? base64_decode($pk, true) : false;
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($sig, Checksums::signingBytes($manifest, $checksums), $pk);
    }

    public static function loadSecretKey(string $path): string
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            throw new ArchiveException('SIGN_KEY_MISSING', '签名私钥文件不存在或不可读');
        }
        $raw = trim((string) file_get_contents($path));
        $bin = strlen($raw) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ? $raw : base64_decode($raw, true);
        if ($bin !== false && strlen($bin) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $bin = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($bin));
        }
        if ($bin === false || strlen($bin) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new ArchiveException('SIGN_KEY_INVALID', '签名私钥格式不对（要 64 字节私钥或 32 字节种子，原始或 base64）');
        }

        return $bin;
    }

    /** 由私钥文件导出 base64 公钥（发布到 installer 的验签公钥表） */
    public static function publicKeyFromFile(string $secretKeyPath): string
    {
        $sk = self::loadSecretKey($secretKeyPath);
        $pk = sodium_crypto_sign_publickey_from_secretkey($sk);
        sodium_memzero($sk);

        return base64_encode($pk);
    }

    /**
     * 生成一对新密钥写到文件（私钥 0600、公钥 0644）；文件已存在一律拒绝（部署脚本「不覆盖已有」）。
     *
     * @return string base64 公钥
     */
    public static function generateKeyFiles(string $secretPath, string $publicPath): string
    {
        if (file_exists($secretPath) || file_exists($publicPath)) {
            throw new ArchiveException('SIGN_KEY_EXISTS', '密钥文件已存在，不覆盖');
        }
        $kp = sodium_crypto_sign_keypair();
        $old = umask(0077);
        file_put_contents($secretPath, base64_encode(sodium_crypto_sign_secretkey($kp)));
        umask($old);
        chmod($secretPath, 0600);
        $pk = base64_encode(sodium_crypto_sign_publickey($kp));
        file_put_contents($publicPath, $pk);
        chmod($publicPath, 0644);
        sodium_memzero($kp);

        return $pk;
    }
}
