<?php

namespace App\Market\Support;

use App\Support\InstallerException;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Archive\ArchiveException;
use Jdy2\TenantKit\Archive\Envelope;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Archive\Signer;

/**
 * 包仓库（M3 §8.1）：installer 本机盘 storage/app/packages/<sha256>.jdpkg（0600），按 zip 明文字节的 sha256 寻址；不放 oss。
 * 托管包（encrypt=true）正文用 AES-256-GCM 封装（kit Envelope，AAD = sha256），密钥只在 installer。
 * 每次读都重算 sha256 并核对（防仓库文件被改）；requireSigned 时按公钥表验签（安装、升级前必验）。
 */
class PackageRepository
{
    /** @param array{kind?: string, content_hash?: string, product_code?: string, version?: string, signed?: bool, key_id?: string} $meta */
    public function put(string $zip, array $meta = [], bool $encrypt = false): string
    {
        $sha = Jdpkg::sha256($zip);
        $dir = (string) config('installer_market.package_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $path = $dir.'/'.$sha.'.jdpkg';
        $keyPath = (string) config('installer_market.enc_key_path', '');
        $encrypt = $encrypt && $keyPath !== '';
        if (! is_file($path)) {
            $old = umask(0077);
            file_put_contents($path.'.tmp', $encrypt ? Envelope::seal($zip, $keyPath, $sha) : $zip, LOCK_EX);
            rename($path.'.tmp', $path);
            umask($old);
            @chmod($path, 0600);
        }
        DB::table('pkg_blobs')->insertOrIgnore([
            'sha256' => $sha, 'size' => strlen($zip), 'kind' => (string) ($meta['kind'] ?? 'system'), 'stored_path' => $path, 'encrypted' => $encrypt,
            'signed' => (bool) ($meta['signed'] ?? false), 'key_id' => $meta['key_id'] ?? null, 'content_hash' => $meta['content_hash'] ?? null,
            'product_code' => $meta['product_code'] ?? null, 'version' => $meta['version'] ?? null, 'created_at' => now(),
        ]);

        return $sha;
    }

    public function exists(string $sha): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $sha) === 1 && DB::table('pkg_blobs')->where('sha256', $sha)->exists();
    }

    public function blob(string $sha): ?object
    {
        return preg_match('/^[0-9a-f]{64}$/', $sha) === 1 ? DB::table('pkg_blobs')->where('sha256', $sha)->first() : null;
    }

    public function bytes(string $sha): string
    {
        $b = $this->blob($sha) ?? throw new InstallerException('PACKAGE_NOT_FOUND', '包仓库里没有这个包', 404, ['package_sha256' => $sha]);
        $dir = realpath((string) config('installer_market.package_dir'));
        $real = realpath((string) $b->stored_path);
        if ($dir === false || $real === false || ! str_starts_with($real, $dir.'/')) {
            throw new InstallerException('PACKAGE_NOT_FOUND', '包文件不存在', 404, ['package_sha256' => $sha]);
        }
        $raw = (string) file_get_contents($real);
        if ((bool) $b->encrypted) {
            try {
                $raw = Envelope::open($raw, (string) config('installer_market.enc_key_path'), $sha);
            } catch (\Throwable $e) {
                throw new InstallerException('PACKAGE_TAMPERED', '包解密失败（密钥不对或文件被改）', 409);
            }
        }
        if (! hash_equals($sha, Jdpkg::sha256($raw))) {
            throw new InstallerException('PACKAGE_TAMPERED', '包文件与登记的 sha256 不一致', 409);
        }

        return $raw;
    }

    /**
     * 读包：结构、校验和、对象哈希（Jdpkg::read）；requireSigned = 验签。
     *
     * @return array{package: \Jdy2\TenantKit\Portable\PortablePackage, manifest: array, signed: bool, signature: ?array}
     */
    public function read(string $sha, bool $requireSigned): array
    {
        $bytes = $this->bytes($sha);
        try {
            return Jdpkg::read($bytes, $requireSigned ? $this->publicKeys() : null);
        } catch (ArchiveException $e) {
            throw new InstallerException($e->reason === 'SIGNATURE_INVALID' ? 'PACKAGE_SIGNATURE_INVALID' : 'PACKAGE_INVALID', $e->getMessage(), 422, ['reason' => $e->reason, 'entry' => $e->entry]);
        }
    }

    /**
     * 读包并尽量验签：签名有效 → signed=true；没签名 / 验不过 → signed=false（不抛），signature_error 说明原因。预检、清单、机审用。
     */
    public function inspect(string $sha): array
    {
        try {
            return $this->read($sha, true) + ['signature_error' => null];
        } catch (InstallerException $e) {
            if ($e->errorCode !== 'PACKAGE_SIGNATURE_INVALID' && $e->errorCode !== 'UPSTREAM_UNAVAILABLE') {
                throw $e;
            }

            return ['signed' => false, 'signature_error' => $e->getMessage()] + $this->read($sha, false);
        }
    }

    /** @return array<string, string> key_id → base64 公钥 */
    public function publicKeys(): array
    {
        $keys = [];
        $kid = (string) config('installer_market.sign.key_id');
        $path = (string) config('installer_market.sign.key_path');
        if ($kid !== '' && $path !== '' && is_file($path)) {
            try {
                $keys[$kid] = Signer::publicKeyFromFile($path);
            } catch (\Throwable) {
                // 私钥坏了：只用旧公钥表
            }
        }
        foreach (explode(',', (string) config('installer_market.sign.extra_public_keys', '')) as $pair) {
            if (str_contains($pair, '=')) {
                [$k, $v] = array_map('trim', explode('=', $pair, 2));
                if ($k !== '' && $v !== '') {
                    $keys[$k] ??= $v; // 只按第一个 = 切，base64 末尾的 = 留在值里
                }
            }
        }
        if ($keys === []) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '没有配置验签公钥（MARKET_SIGN_KEY_ID / MARKET_SIGN_KEY_PATH），安装 fail-closed', 503, ['service' => 'signing']);
        }

        return $keys;
    }

    public function signer(): Signer
    {
        $kid = (string) config('installer_market.sign.key_id');
        $path = (string) config('installer_market.sign.key_path');
        if ($kid === '' || $path === '') {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '没有配置签名私钥路径', 503, ['service' => 'signing']);
        }

        return new Signer($kid, $path);
    }
}
