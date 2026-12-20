<?php

namespace App\Tenant;

use App\Support\InstallerException;
use Jdy2\TenantKit\Package\LogicalPackage;

/**
 * 逻辑包文件：storage/app/private/packages/<任务号>-<名字>.json（只本机可读，P5 §3.3 的 oss 存放二期再做，
 * 因为包里是客户的业务结构，oss 的越权问题修好之前不放 oss —— product/04 §1.6）。
 * 读回时 LogicalPackage::fromArray 校验内容哈希，被改过的包不能拿去合并生产。
 */
class PackageStore
{
    public function save(int $taskId, string $name, LogicalPackage $pkg): array
    {
        $dir = (string) config('installer.package_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $path = $dir.'/'.$taskId.'-'.$name.'.json';
        file_put_contents($path, $pkg->toJson(), LOCK_EX);
        @chmod($path, 0640);

        return ['path' => $path, 'hash' => $pkg->contentHash(), 'objects' => count($pkg->objects)];
    }

    public function load(string $path, ?string $expectHash = null): LogicalPackage
    {
        $dir = realpath((string) config('installer.package_dir')) ?: (string) config('installer.package_dir');
        $real = realpath($path);
        if ($real === false || ! str_starts_with($real, $dir.'/')) {
            throw new InstallerException('PACKAGE_NOT_FOUND', '逻辑包文件不存在：'.basename($path), 404);
        }
        $pkg = LogicalPackage::fromArray((string) file_get_contents($real));
        if ($expectHash !== null && $pkg->contentHash() !== $expectHash) {
            throw new InstallerException('PACKAGE_TAMPERED', '逻辑包哈希与登记的不一致', 409);
        }

        return $pkg;
    }
}
