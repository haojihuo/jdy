<?php

namespace App\Market\Ports;

use App\Support\InstallerException;
use App\Tenant\OssClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Adapters\Ports\AssetPort;

/**
 * 包内文件（M3 §8.3）：导出时从源企业 oss 抓（W1 的 OssClient，按 X-Company-Id 校验归属，读不到第三家企业的文件）；
 * 安装时一律上传进目标企业（biz_domain=market-asset），绝不跨企业引用 url。删除（回滚 / 卸载）走 oss 上游的软删 DELETE。
 */
final class OssAssetPort implements AssetPort
{
    public function __construct(private readonly OssClient $oss, private readonly PortContext $c) {}

    public function fetch(int $fileId): ?array
    {
        try {
            return $this->oss->download($this->c->companyId, $fileId);
        } catch (InstallerException $e) {
            if (in_array($e->errorCode, ['OSS_NOT_FOUND', 'OSS_NOT_OWNER'], true)) {
                return null; // 不是本企业的文件 = 不收（PortableRefs 会把引用报成包外引用）
            }
            throw $e;
        }
    }

    public function upload(string $bytes, string $mime, string $name): array
    {
        $id = $this->oss->upload($this->c->companyId, max(1, $this->c->userId), $name, $mime, $bytes, 'market-asset');

        return ['id' => $id, 'url' => '/oss/files/'.$id];
    }

    public function delete(int $fileId): void
    {
        try {
            $r = Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders([
                'X-Company-Id' => (string) $this->c->companyId, 'X-User-Id' => (string) max(1, $this->c->userId),
                'X-Internal-Service-Token' => (string) config('installer.services.internal_service_token', ''), 'X-Service-Name' => 'installer-service',
            ])->delete(rtrim((string) config('installer.services.oss'), '/').'/api/v1/oss/files/'.$fileId);
        } catch (ConnectionException $e) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', 'oss 不可达：'.$e->getMessage(), 503, ['service' => 'oss']);
        }
        if ($r->failed() && $r->status() !== 404) {
            throw new InstallerException('OSS_DELETE_FAILED', '删除文件 #'.$fileId.' 失败：HTTP '.$r->status(), 502);
        }
    }
}
