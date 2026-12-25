<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Support\HttpJson;
use App\Support\MarketException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * market → installer 市场口（契约 §5.3，MI 的 routes/market.php）。头：X-Installer-Internal-Token = INSTALLER_MARKET_TOKEN。
 *   createTask(array $body): array          {task_type, company_id, license_id?, version_id?, package_sha256?, payload, idempotency_key} → {task_id}
 *   task(string|int $taskId, int $afterSeq) 树形进度
 *   retry(string|int $taskId)
 *   precheck(array $body): array            包侧预检 {company_id, version_id, package_sha256, target, mode?} → {items:[{key, level, msg, fix_url}]}
 *   managedSystems(int $companyId): array
 *   inventory(string $sha256): array
 *   buildReport(int|string $buildId): array
 *   residuals(array $query = []): array
 *   tasks(array $query = []): array         平台任务监控（MI 若没提供列表口则 501）
 *   installations(int $companyId, ?int $licenseId)   实例列表；installation(int $id, int $companyId) 单个实例
 *   dataVolume(int $id, int $companyId, int $limit)  {total_rows, capped, forms[]}（托管无理由退「≤20 行」判断）
 *   exportDownload(int|string $taskId, int $companyId) 导出 zip（原样字节）；过期 410 EXPORT_EXPIRED
 *   residualRetry / residualDismiss(int $id)          残留清理重试 / 忽略
 */
final class InstallerClient
{
    public function createTask(array $body): array
    {
        return $this->send('POST', '/tasks', $body);
    }

    public function task(string|int $taskId, int $afterSeq = 0): array
    {
        return $this->send('GET', '/tasks/'.rawurlencode((string) $taskId).'?after_seq='.$afterSeq);
    }

    public function retry(string|int $taskId): array
    {
        return $this->send('POST', '/tasks/'.rawurlencode((string) $taskId).'/retry');
    }

    public function precheck(array $body): array
    {
        return $this->send('POST', '/precheck', $body);
    }

    public function managedSystems(int $companyId): array
    {
        return $this->send('GET', '/managed-systems?company_id='.$companyId);
    }

    public function inventory(string $sha256): array
    {
        return $this->send('GET', '/packages/'.rawurlencode($sha256).'/inventory');
    }

    public function buildReport(int|string $buildId, array $query = []): array
    {
        return $this->send('GET', '/builds/'.rawurlencode((string) $buildId).'/report'.($query ? '?'.http_build_query($query) : ''));
    }

    public function residuals(array $query = []): array
    {
        return $this->send('GET', '/residuals'.($query ? '?'.http_build_query($query) : ''));
    }

    public function tasks(array $query = []): array
    {
        return $this->send('GET', '/tasks'.($query ? '?'.http_build_query($query) : ''));
    }

    public function installations(int $companyId, ?int $licenseId = null): array
    {
        return $this->send('GET', '/installations?'.http_build_query(array_filter(['company_id' => $companyId, 'license_id' => $licenseId])));
    }

    public function installation(int|string $id, int $companyId): array
    {
        return $this->send('GET', '/installations/'.rawurlencode((string) $id).'?company_id='.$companyId);
    }

    public function dataVolume(int|string $id, int $companyId, int $limit = 21): array
    {
        return $this->send('GET', '/installations/'.rawurlencode((string) $id).'/data-volume?company_id='.$companyId.'&limit='.$limit);
    }

    public function residualRetry(int $id): array
    {
        return $this->send('POST', '/residuals/'.$id.'/retry');
    }

    public function residualDismiss(int $id): array
    {
        return $this->send('POST', '/residuals/'.$id.'/dismiss');
    }

    /** 导出文件是二进制，不走 {code,data}：返回 [字节, 文件名]；404 / 410 转成市场错误码 */
    public function exportDownload(int|string $taskId, int $companyId): array
    {
        try {
            $res = Http::timeout((int) config('market.installer.timeout', 15) * 4)->withHeaders($this->headers())
                ->get(config('market.installer.url').'/api/v1/internal/installer/market/exports/'.rawurlencode((string) $taskId), ['company_id' => $companyId]);
        } catch (ConnectionException) {
            throw MarketException::upstream('installer');
        }
        if ($res->status() === 410) {
            throw new MarketException('EXPORT_EXPIRED', '导出文件已过保留期', 410);
        }
        if ($res->status() === 404) {
            throw MarketException::notFound('导出文件不存在');
        }
        if (! $res->successful()) {
            throw MarketException::upstream('installer');
        }
        $name = 'export-'.$taskId.'.zip';
        if (preg_match('/filename="?([^";]+)"?/', (string) $res->header('Content-Disposition'), $m)) {
            $name = basename($m[1]);
        }

        return [$res->body(), $name];
    }

    private function headers(): array
    {
        return ['X-Installer-Internal-Token' => (string) config('market.installer.token'), 'X-Service-Name' => 'market-service'];
    }

    private function send(string $method, string $path, array $body = []): array
    {
        return HttpJson::send('installer', $method, config('market.installer.url').'/api/v1/internal/installer/market'.$path, $this->headers(), $body, (int) config('market.installer.timeout', 15));
    }
}
