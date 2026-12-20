<?php

namespace App\Http\Controllers;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportColumn;
use App\Models\DfFileImportJob;
use App\Services\Audit\DataFactoryAuditLogger;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\DataFactory\FileImportSourceDeleteService;
use App\Services\DataFactory\OssFileClient;
use App\Services\Flow\FieldTypeToMysql;
use App\Services\Mongo\SourcePreviewMongoRepository;
use App\Support\CompanyScope;
use App\Support\DataFactoryCompany;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class FileImportController extends Controller
{
    public function __construct(
        private readonly FileImportSourceDeleteService $fileImportSourceDelete,
        private readonly DataFactoryAuditLogger $auditLogger,
        private readonly OssFileClient $ossFileClient,
        private readonly DataFactoryCacheService $dfCache,
        private readonly SourcePreviewMongoRepository $previewMongo,
    ) {}

    /**
     * 上传文件或注册 OSS 文件引用，创建导入任务（uploaded）。
     */
    public function upload(Request $request)
    {
        $hasFile = $request->hasFile('file');
        $ossFileIdRaw = $request->input('oss_file_id');

        if ($hasFile && $ossFileIdRaw !== null && $ossFileIdRaw !== '') {
            throw ValidationException::withMessages([
                'file' => 'file 与 oss_file_id 不能同时提交',
                'oss_file_id' => 'file 与 oss_file_id 不能同时提交',
            ]);
        }

        if (! $hasFile && ($ossFileIdRaw === null || $ossFileIdRaw === '')) {
            throw ValidationException::withMessages([
                'file' => '请上传 file 或提供 oss_file_id',
                'oss_file_id' => '请上传 file 或提供 oss_file_id',
            ]);
        }

        $baseRules = [
            'app_id' => ['required', 'integer', 'min:1'],
            'source_name' => ['required', 'string', 'max:128'],
            'import_type' => ['required', 'string', 'in:excel,csv'],
            'header_mode' => ['nullable', 'integer', 'in:0,1'],
            'delimiter' => ['nullable', 'string', 'max:8'],
            'sheet_name' => ['nullable', 'string', 'max:128'],
        ];

        $appId = 0;
        $companyId = DataFactoryCompany::idOrFail($request);
        $sourceName = '';
        $importType = '';
        $headerMode = 1;
        $delimiter = null;
        $sheetName = null;
        $storageDisk = config('filesystems.default', 'local');
        $storagePath = '';
        $storageUrl = null;
        $fileName = '';
        $fileExt = '';
        $mimeType = null;
        $fileSize = 0;

        if ($hasFile) {
            $validated = $request->validate(array_merge($baseRules, [
                'file' => ['required', 'file', 'max:51200'],
            ]));

            $appId = (int) $validated['app_id'];
            $sourceName = trim($validated['source_name']);
            $importType = $validated['import_type'];
            $headerMode = (int) ($validated['header_mode'] ?? 1);
            $delimiter = $validated['delimiter'] ?? null;
            $sheetName = $validated['sheet_name'] ?? null;
            $file = $request->file('file');

            $storagePath = (string) $file->store("datafactory/imports/company_{$companyId}/app_{$appId}");
            $fileExt = strtolower((string) $file->getClientOriginalExtension());
            $fileName = (string) $file->getClientOriginalName();
            $mimeType = $file->getMimeType();
            $fileSize = (int) $file->getSize();
            $storageUrl = Storage::url($storagePath);
        } else {
            $validated = $request->validate(array_merge($baseRules, [
                'oss_file_id' => ['required', 'integer', 'min:1'],
            ]));

            $appId = (int) $validated['app_id'];
            $sourceName = trim($validated['source_name']);
            $importType = $validated['import_type'];
            $headerMode = (int) ($validated['header_mode'] ?? 1);
            $delimiter = $validated['delimiter'] ?? null;
            $sheetName = $validated['sheet_name'] ?? null;

            try {
                $ossMeta = $this->ossFileClient->detail((int) $validated['oss_file_id']);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages([
                    'oss_file_id' => $e->getMessage() ?: 'OSS 文件不存在或不可访问',
                ]);
            }

            $this->assertOssFileBelongsToCompany($ossMeta, $companyId);

            $storageDisk = 'oss';
            $storagePath = (string) ((int) $validated['oss_file_id']);
            $storageUrl = isset($ossMeta['object_key']) ? (string) $ossMeta['object_key'] : null;
            $fileName = (string) ($ossMeta['origin_filename'] ?? 'imported_file');
            $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $mimeType = isset($ossMeta['mime_type']) ? (string) $ossMeta['mime_type'] : null;
            $fileSize = (int) ($ossMeta['size'] ?? 0);
        }

        $job = DB::transaction(function () use (
            $appId,
            $companyId,
            $sourceName,
            $importType,
            $headerMode,
            $delimiter,
            $sheetName,
            $storageDisk,
            $storagePath,
            $storageUrl,
            $fileName,
            $fileExt,
            $mimeType,
            $fileSize,
        ) {
            $sourceCode = $this->generateSourceCode($appId, $companyId, 'file');

            $dataSource = DfDataSource::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'source_code' => $sourceCode,
                'source_name' => $sourceName,
                'source_type' => 'file',
                'source_category' => 'import',
                'connection_type' => 'direct',
                'config_json' => [
                    'active_import_job_id' => null,
                    'import_type' => $importType,
                    'header_mode' => $headerMode,
                    'delimiter' => $delimiter,
                    'sheet_name' => $sheetName,
                ],
                'status' => 1,
                'description' => '文件导入生成的数据源',
                'created_by' => null,
                'updated_by' => null,
            ]);

            $jobNo = $this->generateJobNo();

            return DfFileImportJob::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'data_source_id' => $dataSource->id,
                'job_no' => $jobNo,
                'import_type' => $importType,
                'file_name' => $fileName,
                'file_ext' => $fileExt !== '' ? $fileExt : null,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
                'storage_disk' => $storageDisk,
                'storage_path' => $storagePath,
                'storage_url' => $storageUrl,
                'sheet_name' => $sheetName,
                'delimiter' => $delimiter,
                'header_mode' => $headerMode,
                'encoding' => null,
                'parse_status' => 'uploaded',
                'parsed_rows' => 0,
                'sample_rows_json' => null,
                'error_code' => null,
                'error_message' => null,
                'parsed_at' => null,
                'created_by' => null,
                'updated_by' => null,
            ]);
        });

        return response()->json([
            'ok' => true,
            'message' => "\u{6587}\u{4ef6}\u{5df2}\u{4e0a}\u{4f20}\uff0c\u{5bfc}\u{5165}\u{4efb}\u{52a1}\u{5df2}\u{521b}\u{5efa}",
            'data' => [
                'job_id' => $job->id,
                'job_no' => $job->job_no,
                'data_source_id' => $job->data_source_id,
                'parse_status' => $job->parse_status,
            ],
        ]);
    }

    /**
     * 提交解析结果，更新任务状态并写入列元数据。
     * 说明：MVP 由前端完成解析后回传结果。
     */
    public function parse(Request $request, int $jobId)
    {
        $validated = $request->validate([
            'parsed_rows' => ['required', 'integer', 'min:0'],
            /** 与前端 CSV 预览一致，便于后续服务端按相同编码读文件 */
            'encoding' => ['nullable', 'string', 'max:64'],
            'sample_rows_json' => ['nullable', 'array'],
            'columns' => ['required', 'array', 'min:1'],
            'columns.*.column_name' => ['required', 'string', 'max:128'],
            'columns.*.original_name' => ['nullable', 'string', 'max:255'],
            'columns.*.inferred_type' => ['nullable', 'string', 'max:64'],
            'columns.*.is_nullable' => ['nullable', 'integer', 'in:0,1'],
            'columns.*.sample_values_json' => ['nullable', 'array'],
            'columns.*.stats_json' => ['nullable', 'array'],
            'preview_layout_json' => ['nullable', 'array'],
        ]);

        $companyId = DataFactoryCompany::idOrFail($request);
        $job = $this->findImportJobOrFail($jobId, $companyId);

        DB::transaction(function () use ($job, $validated) {
            $job->update([
                'parse_status' => 'parsing',
                'error_code' => null,
                'error_message' => null,
            ]);

            DfFileImportColumn::query()->where('import_job_id', $job->id)->delete();

            $usedColumnCodes = [];

            foreach (array_values($validated['columns']) as $index => $column) {
                $columnName = trim((string) $column['column_name']);
                $columnCode = $this->normalizeColumnCode($columnName, $index + 1);
                $columnCode = $this->ensureUniqueColumnCode($columnCode, $usedColumnCodes, $index + 1);
                $usedColumnCodes[$columnCode] = true;

                DfFileImportColumn::query()->create([
                    'tenant_id' => $job->tenant_id,
                    'company_id' => $job->company_id,
                    'app_id' => $job->app_id,
                    'import_job_id' => $job->id,
                    'data_source_id' => $job->data_source_id,
                    'column_no' => $index + 1,
                    'column_code' => $columnCode,
                    'column_name' => $columnName,
                    'original_name' => $column['original_name'] ?? $columnName,
                    'inferred_type' => FieldTypeToMysql::normalizeInferredFileType(
                        isset($column['inferred_type']) ? (string) $column['inferred_type'] : null
                    ),
                    'is_nullable' => (int) ($column['is_nullable'] ?? 1),
                    'sample_values_json' => $column['sample_values_json'] ?? null,
                    'stats_json' => $column['stats_json'] ?? null,
                    'sort_no' => $index + 1,
                    'created_by' => null,
                    'updated_by' => null,
                ]);
            }

            $successPayload = [
                'parse_status' => 'success',
                'parsed_rows' => (int) $validated['parsed_rows'],
                'sample_rows_json' => $validated['sample_rows_json'] ?? null,
                'encoding' => isset($validated['encoding']) ? substr((string) $validated['encoding'], 0, 64) : $job->encoding,
                'parsed_at' => now(),
            ];
            if ($this->fileImportJobHasPreviewLayoutColumn()) {
                $successPayload['preview_layout_json'] = $validated['preview_layout_json'] ?? null;
            } elseif (! empty($validated['preview_layout_json'])) {
                Log::warning('df_file_import_jobs.preview_layout_json column missing; run migration 2026_05_25_000001');
            }
            $job->update($successPayload);
        });

        return response()->json([
            'ok' => true,
            'message' => "\u{5bfc}\u{5165}\u{4efb}\u{52a1}\u{5df2}\u{89e3}\u{6790}",
            'data' => [
                'job_id' => $job->id,
                'parse_status' => 'success',
            ],
        ]);
    }

    /**
     * 删除已导入的文件数据源（软删，列表不再展示）。
     */
    public function destroySource(Request $request, string $sourceCode)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idOrFail($request);
        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        $operatorId = $operatorId > 0 ? $operatorId : null;

        try {
            $this->fileImportSourceDelete->delete($appId, $sourceCode, $companyId, $operatorId, $request->ip());
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '文件数据源不存在或已删除',
                'data' => null,
            ], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => collect($e->errors())->flatten()->first() ?: '无法删除',
                'errors' => $e->errors(),
                'data' => null,
            ], 422);
        }

        $this->dfCache->forgetSourceAll($appId, trim($sourceCode), $companyId);
        $this->dfCache->forgetSourceList($appId, $companyId);

        return response()->json([
            'ok' => true,
            'message' => "\u{6587}\u{4ef6}\u{6570}\u{636e}\u{6e90}\u{5df2}\u{5220}\u{9664}",
            'data' => ['source_code' => trim($sourceCode)],
        ]);
    }

    /**
     * 用户确认“导入可用”，同步/刷新 source/object/fields 三表。
     */
    public function confirm(Request $request, int $jobId)
    {
        $companyId = DataFactoryCompany::idOrFail($request);
        $job = $this->findImportJobOrFail($jobId, $companyId);

        if ($job->parse_status !== 'success') {
            return response()->json([
                'ok' => false,
                'message' => '当前任务未解析成功，不能确认导入',
            ], 422);
        }

        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        $operatorId = $operatorId > 0 ? $operatorId : null;

        $result = DB::transaction(function () use ($job) {
            $dataSource = DfDataSource::query()->findOrFail($job->data_source_id);

            $config = (array) ($dataSource->config_json ?? []);
            $config['active_import_job_id'] = $job->id;
            $config['import_type'] = $job->import_type;
            $config['header_mode'] = $job->header_mode;
            $config['delimiter'] = $job->delimiter;
            $config['sheet_name'] = $job->sheet_name;
            $config['storage_disk'] = $job->storage_disk;
            $config['storage_path'] = $job->storage_path;
            $config['storage_url'] = $job->storage_url;
            $config['file_name'] = $job->file_name;
            if ($job->storage_disk === 'oss') {
                $config['oss_file_id'] = (int) $job->storage_path;
                if (! empty($job->storage_url)) {
                    $config['object_key'] = (string) $job->storage_url;
                }
            }
            $config['parsed_rows'] = $job->parsed_rows;
            $config['parsed_at'] = optional($job->parsed_at)->toDateTimeString();
            if (! empty($job->preview_layout_json) && is_array($job->preview_layout_json)) {
                $config['preview_layout'] = $job->preview_layout_json;
            }

            $dataSource->update([
                'config_json' => $config,
                'updated_by' => null,
            ]);

            $objectCode = 'file_sheet_main';
            $object = DfDataSourceObject::query()->firstOrCreate(
                [
                    'data_source_id' => $dataSource->id,
                    'object_code' => $objectCode,
                ],
                [
                    'tenant_id' => $job->tenant_id,
                    'company_id' => $job->company_id,
                    'app_id' => $job->app_id,
                    'object_name' => $job->sheet_name ?: $job->file_name,
                    'object_type' => 'file_sheet',
                    'origin_name' => $job->sheet_name ?: $job->file_name,
                    'schema_name' => null,
                    'primary_key_json' => null,
                    'extra_json' => null,
                    'status' => 1,
                    'created_by' => null,
                    'updated_by' => null,
                ]
            );

            if ($object->wasRecentlyCreated === false) {
                $object->update([
                    'object_name' => $job->sheet_name ?: $job->file_name,
                    'origin_name' => $job->sheet_name ?: $job->file_name,
                    'status' => 1,
                ]);
            }

            DfDataSourceField::query()
                ->where('data_source_id', $dataSource->id)
                ->where('object_id', $object->id)
                ->delete();

            $columns = DfFileImportColumn::query()
                ->where('import_job_id', $job->id)
                ->orderBy('sort_no')
                ->get();

            foreach ($columns as $col) {
                DfDataSourceField::query()->create([
                    'tenant_id' => $col->tenant_id,
                    'company_id' => $col->company_id,
                    'app_id' => $col->app_id,
                    'data_source_id' => $dataSource->id,
                    'object_id' => $object->id,
                    'field_code' => $col->column_code,
                    'field_name' => $col->column_name,
                    'field_type' => FieldTypeToMysql::normalizeInferredFileType(
                        is_string($col->inferred_type) ? $col->inferred_type : null
                    ),
                    'field_length' => null,
                    'field_scale' => null,
                    'is_nullable' => (int) $col->is_nullable,
                    'is_primary_key' => 0,
                    'is_partition_key' => 0,
                    'default_value' => null,
                    'sort_no' => (int) $col->sort_no,
                    'status' => 1,
                    'created_by' => null,
                    'updated_by' => null,
                ]);
            }

            return [
                'data_source_id' => $dataSource->id,
                'source_code' => $dataSource->source_code,
                'source_name' => $dataSource->source_name,
                'object_id' => $object->id,
                'object_code' => $object->object_code,
                'field_count' => $columns->count(),
                'active_import_job_id' => $job->id,
            ];
        });

        $this->dfCache->forgetSourceAll((int) $job->app_id, (string) $result['source_code'], $companyId);
        $this->dfCache->forgetSourceList((int) $job->app_id, $companyId);

        try {
            $sampleRows = is_array($job->sample_rows_json) ? $job->sample_rows_json : [];
            $previewLayout = is_array($job->preview_layout_json ?? null) ? $job->preview_layout_json : null;
            $this->previewMongo->upsert((int) $job->app_id, (string) $result['source_code'], $companyId, [
                'sample_rows' => $sampleRows,
                'preview_layout' => $previewLayout,
            ]);
        } catch (\Throwable) {
            // MongoDB storage is supplementary
        }

        $this->auditLogger->log(
            (int) $job->app_id,
            'file_import.submit',
            'data_source',
            (int) $result['data_source_id'],
            $job->tenant_id !== null ? (int) $job->tenant_id : null,
            $operatorId,
            $request->ip(),
            [
                'import_job_id' => $jobId,
                'source_code' => $result['source_code'],
                'source_name' => $result['source_name'],
                'file_name' => (string) $job->file_name,
                'field_count' => (int) $result['field_count'],
                'parsed_rows' => $job->parsed_rows !== null ? (int) $job->parsed_rows : null,
            ],
        );

        return response()->json([
            'ok' => true,
            'message' => "\u{5bfc}\u{5165}\u{5df2}\u{786e}\u{8ba4}\uff0c\u{6570}\u{636e}\u{6e90}\u{5143}\u{6570}\u{636e}\u{5df2}\u{5237}\u{65b0}",
            'data' => $result,
        ]);
    }

    private function generateJobNo(): string
    {
        return 'FIJ'.now()->format('YmdHis').Str::upper(Str::random(6));
    }

    private function generateSourceCode(int $appId, ?int $companyId, string $prefix): string
    {
        $base = $prefix.'_'.now()->format('YmdHis').'_'.Str::lower(Str::random(4));
        $candidate = $base;
        $i = 1;

        while ($this->sourceCodeExists($appId, $companyId, $candidate)) {
            $candidate = $base.'_'.(++$i);
        }

        return $candidate;
    }

    private function sourceCodeExists(int $appId, ?int $companyId, string $sourceCode): bool
    {
        $q = DfDataSource::query()
            ->where('app_id', $appId)
            ->where('source_code', $sourceCode);
        CompanyScope::applyCompany($q, $companyId);

        return $q->exists();
    }

    private function findImportJobOrFail(int $jobId, ?int $companyId): DfFileImportJob
    {
        $q = DfFileImportJob::query()->where('id', $jobId);
        CompanyScope::applyCompany($q, $companyId);

        return $q->firstOrFail();
    }

    private function normalizeColumnCode(string $name, int $seq): string
    {
        $normalized = Str::of($name)
            ->lower()
            ->replaceMatches('/[^a-z0-9_]+/u', '_')
            ->replaceMatches('/_{2,}/', '_')
            ->trim('_')
            ->value();

        if ($normalized === '') {
            $normalized = 'column_'.$seq;
        }

        return Str::limit($normalized, 64, '');
    }

    private function fileImportJobHasPreviewLayoutColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            $has = Schema::hasTable('df_file_import_jobs')
                && Schema::hasColumn('df_file_import_jobs', 'preview_layout_json');
        }

        return $has;
    }

    /** 同一 import_job 内 column_code 唯一，重复时追加 _2、_3… */
    private function ensureUniqueColumnCode(string $code, array &$used, int $seq): string
    {
        if (! isset($used[$code])) {
            return $code;
        }
        $base = $code !== '' ? $code : 'column_'.$seq;
        $i = 2;
        while (isset($used[$base.'_'.$i])) {
            $i++;
        }

        return Str::limit($base.'_'.$i, 64, '');
    }

    /** @param array<string, mixed> $ossMeta */
    private function assertOssFileBelongsToCompany(array $ossMeta, int $companyId): void
    {
        $enterpriseId = (int) ($ossMeta['enterprise_id'] ?? 0);
        if ($enterpriseId !== $companyId) {
            throw ValidationException::withMessages([
                'oss_file_id' => 'OSS 文件不属于当前企业',
            ]);
        }

        $status = (string) ($ossMeta['status'] ?? 'active');
        if ($status !== '' && $status !== 'active') {
            throw ValidationException::withMessages([
                'oss_file_id' => 'OSS 文件状态不可用',
            ]);
        }

        $bizDomain = $ossMeta['biz_domain'] ?? null;
        if ($bizDomain !== null && $bizDomain !== '' && $bizDomain !== 'data-factory') {
            throw ValidationException::withMessages([
                'oss_file_id' => 'OSS 文件业务域不匹配',
            ]);
        }
    }
}

