<?php

namespace App\Services\DataFactory;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfNodeInputConfig;
use App\Services\Audit\DataFactoryAuditLogger;
use App\Support\CompanyScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * 删除（软删）文件导入类数据源：从列表隐藏，并清理磁盘文件（尽力而为）。
 */
final class FileImportSourceDeleteService
{
    public function __construct(
        private readonly DataFactoryAuditLogger $auditLogger,
        private readonly OssFileClient $ossFileClient,
    ) {}

    public function delete(int $appId, string $sourceCode, ?int $companyId = null, ?int $operatorId = null, ?string $requestIp = null): void
    {
        $sourceCode = trim($sourceCode);
        if ($sourceCode === '') {
            throw ValidationException::withMessages(['source_code' => '数据源编码不能为空']);
        }

        $q = DfDataSource::query()
            ->where('app_id', $appId)
            ->where('source_code', $sourceCode)
            ->where('source_type', 'file')
            ->where('status', 1);
        CompanyScope::applyCompany($q, $companyId);
        $source = $q->first();

        if (! $source) {
            throw (new ModelNotFoundException)->setModel(DfDataSource::class, [$sourceCode]);
        }

        if ($this->isReferencedByInputNodes($source->id, $appId)) {
            throw ValidationException::withMessages([
                'source' => '该文件已被数据流输入节点引用，请先在相关数据流中更换数据源后再删除',
            ]);
        }

        DB::transaction(function () use ($source, $appId, $operatorId, $requestIp) {
            $this->tryDeleteStoredFile($source);

            DfDataSourceField::query()
                ->where('data_source_id', $source->id)
                ->update(['status' => 0]);

            DfDataSourceObject::query()
                ->where('data_source_id', $source->id)
                ->update(['status' => 0]);

            $source->update(['status' => 0]);

            $this->auditLogger->log(
                $appId,
                'datasource.delete',
                'data_source',
                (int) $source->id,
                $source->tenant_id !== null ? (int) $source->tenant_id : null,
                $operatorId,
                $requestIp,
                [
                    'source_code' => (string) $source->source_code,
                    'source_name' => (string) $source->source_name,
                    'source_type' => (string) $source->source_type,
                ],
            );
        });
    }

    private function isReferencedByInputNodes(int $dataSourceId, int $appId): bool
    {
        return DfNodeInputConfig::query()
            ->where('app_id', $appId)
            ->where('data_source_id', $dataSourceId)
            ->exists();
    }

    private function tryDeleteStoredFile(DfDataSource $source): void
    {
        $config = (array) ($source->config_json ?? []);
        $disk = trim((string) ($config['storage_disk'] ?? ''));
        if ($disk === '') {
            $disk = (string) config('filesystems.default', 'local');
        }

        if ($disk === 'oss') {
            $ossFileId = (int) ($config['oss_file_id'] ?? ($config['storage_path'] ?? 0));
            if ($ossFileId > 0) {
                try {
                    $this->ossFileClient->purge($ossFileId);
                } catch (\Throwable $e) {
                    Log::warning('file import source delete: oss file purge failed', [
                        'data_source_id' => $source->id,
                        'source_code' => $source->source_code,
                        'oss_file_id' => $ossFileId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return;
        }

        $path = trim((string) ($config['storage_path'] ?? ''));
        if ($path === '') {
            return;
        }

        try {
            Storage::disk($disk)->delete($path);
        } catch (\Throwable $e) {
            Log::warning('file import source delete: storage file remove failed', [
                'data_source_id' => $source->id,
                'source_code' => $source->source_code,
                'disk' => $disk,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
