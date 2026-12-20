<?php

namespace App\Tasks;

use App\Support\InstallerException;
use App\Tenant\HttpProductionWriter;
use App\Tenant\OssCopier;
use App\Tenant\PackageStore;
use App\Tenant\SandboxGrant;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Reader\TenantReader;

abstract class BaseHandler implements TaskHandler
{
    public function __construct(
        protected readonly TenantConnections $tenants,
        protected readonly PackageStore $packages,
        protected readonly SandboxGrant $grant,
        protected readonly WriterFactory $writers,
        protected readonly OssCopier $ossCopier,
    ) {}

    protected function reader(int $companyId): TenantReader
    {
        return new TenantReader($this->tenants->db($companyId), $this->tenants->docs($companyId), $this->tenants->names());
    }

    /** 读沙箱：打印模板里复制过的 oss 图片换回生产 id（W1，见 OssCopier） */
    protected function sandboxReader(int $sandboxCompanyId): TenantReader
    {
        return $this->reader($sandboxCompanyId)->withOssMap($this->ossCopier->sandboxToOrigin($sandboxCompanyId));
    }

    /**
     * XB2（RB2 P1-2）：登记这次允许撤销的对象（补偿记录里的定义 / 打印模板 / 发布配置）。
     * 正式写口不登记就一个撤销口都不调；测试替身不受影响。
     *
     * @param  list<array<string, mixed>>  $entries
     */
    protected function scopeUndo(ProductionWriter $w, array $entries): ProductionWriter
    {
        if ($w instanceof HttpProductionWriter) {
            $w->limitUndoTo($entries);
        }

        return $w;
    }

    /** @return list<int> */
    protected function ids(mixed $v): array
    {
        $out = array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : []), static fn (int $x) => $x > 0)));
        sort($out);

        return $out;
    }

    protected function requireInt(array $p, string $key): int
    {
        $v = (int) ($p[$key] ?? 0);
        if ($v <= 0) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 '.$key, 422, ['errors' => [$key => ['必填']]]);
        }

        return $v;
    }

    /** @return array{path: string, hash: string} */
    protected function requirePackage(array $p, string $key): array
    {
        $pkg = $p[$key] ?? null;
        if (! is_array($pkg) || empty($pkg['path']) || empty($pkg['hash'])) {
            throw new InstallerException('VALIDATION_FAILED', '缺少 '.$key, 422, ['errors' => [$key => ['需要 {path, hash}']]]);
        }

        return ['path' => (string) $pkg['path'], 'hash' => (string) $pkg['hash']];
    }

    protected function load(array $ref): LogicalPackage
    {
        return $this->packages->load($ref['path'], $ref['hash']);
    }

    public function recover(TaskContext $ctx): array
    {
        $ctx->log('worker 中途退出，任务标记失败（本任务可安全重试）', 'error');

        return ['FAILED', ['error' => 'WORKER_INTERRUPTED']];
    }
}
