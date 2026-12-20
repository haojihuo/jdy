<?php

namespace App\Domain\Oss;

use App\Models\OssFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

class OssFileService
{
    public function __construct(private StoragePolicyResolver $resolver)
    {
    }

    public function upload(array $payload, UploadedFile $file): OssFile
    {
        $driver = $this->resolver->resolveDriver($payload['biz_domain'] ?? null);
        $disk = $this->resolveStorageDisk($driver, $payload['biz_domain'] ?? null);
        $adapter = $this->adapter($driver, $disk);

        $ext = \App\Support\Jdy2OssUploadPolicy::safeExtension($file); // jdy2-audit: Z-009 safe extension
        $objectKey = $this->buildObjectKey(
            (int) $payload['enterprise_id'],
            $payload['biz_domain'] ?? null,
            $payload['biz_id'] ?? null,
            $ext
        );
        $visibility = ($payload['visibility'] ?? 'private') === 'public' ? 'public' : 'private';
        // jdy2-upload: stream —— 大文件不整个读进内存
        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false) {
            throw new RuntimeException('读取上传文件失败');
        }
        try {
            $adapter->put($objectKey, $stream, ['visibility' => $visibility]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return OssFile::query()->create([
            'enterprise_id' => $payload['enterprise_id'],
            'biz_domain' => $payload['biz_domain'] ?? null,
            'biz_id' => $payload['biz_id'] ?? null,
            'driver' => $driver,
            'bucket' => $disk,
            'object_key' => $objectKey,
            'origin_filename' => $file->getClientOriginalName(),
            'mime_type' => \App\Support\Jdy2OssUploadPolicy::detectMime($file), // jdy2-audit: Z-147 detected mime
            'size' => $file->getSize() ?? 0,
            'checksum' => hash_file('sha256', $file->getRealPath()),
            'visibility' => $payload['visibility'] ?? 'private',
            'status' => 'active',
            'created_by' => $payload['operator_id'] ?? null,
            'updated_by' => $payload['operator_id'] ?? null,
        ])->refresh();
    }

    public function detail(int $id): ?array
    {
        $record = OssFile::query()->find($id);
        if ($record === null) {
            return null;
        }

        $adapter = $this->adapter($record->driver, $record->bucket ?? $this->resolver->resolveDisk($record->driver));

        return [
            'id' => $record->id,
            'enterprise_id' => $record->enterprise_id,
            'biz_domain' => $record->biz_domain,
            'biz_id' => $record->biz_id,
            'driver' => $record->driver,
            'origin_filename' => $record->origin_filename,
            'mime_type' => $record->mime_type,
            'size' => $record->size,
            'status' => $record->status,
            'access_url' => $this->hidesPermanentAccessUrl($record->biz_domain)
                ? null
                : $adapter->url($record->object_key),
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    public function isContractAttachment(mixed $bizDomain): bool
    {
        return $bizDomain === 'company-contract' || $bizDomain === 'company-contract-voucher';
    }

    public function isApprovalSignature(mixed $bizDomain): bool
    {
        return $bizDomain === 'approval-signature';
    }

    /** 合同附件和审批签名不返回永久静态地址。 */
    public function hidesPermanentAccessUrl(mixed $bizDomain): bool
    {
        return $this->isContractAttachment($bizDomain) || $this->isApprovalSignature($bizDomain);
    }

    /**
     * 审批签名落在不对外的 local 磁盘。对象存储仍用原磁盘，但不返回永久地址。
     * 其它业务继续用公开磁盘，便于图标和表单附件沿用静态地址。
     */
    public function resolveStorageDisk(string $driver, mixed $bizDomain): string
    {
        if ($driver !== 'object' && $this->hidesPermanentAccessUrl($bizDomain)) { // jdy2-audit: Z-038 private disk for contracts
            return 'local';
        }

        return $this->resolver->resolveDisk($driver);
    }

    /**
     * @return array{mime: string, filename: string, bytes: string}|null
     */
    public function contractBinary(int $id): ?array
    {
        $record = OssFile::query()->find($id);
        if ($record === null || ! $this->hidesPermanentAccessUrl($record->biz_domain)) {
            return null;
        }

        $disk = $record->bucket ?? $this->resolver->resolveDisk($record->driver);
        if (! Storage::disk($disk)->exists($record->object_key)) {
            throw new RuntimeException('File object missing');
        }

        $filename = is_string($record->origin_filename) && $record->origin_filename !== ''
            ? $record->origin_filename
            : 'attachment';

        return [
            'mime' => is_string($record->mime_type) && $record->mime_type !== ''
                ? $record->mime_type
                : 'application/octet-stream',
            'filename' => $filename,
            'bytes' => (string) Storage::disk($disk)->get($record->object_key),
        ];
    }

    public function temporaryUrl(int $id, int $ttlSeconds = 600): string
    {
        $record = OssFile::query()->find($id);
        if ($record === null) {
            throw (new ModelNotFoundException())->setModel(OssFile::class, [$id]);
        }

        $adapter = $this->adapter($record->driver, $record->bucket ?? $this->resolver->resolveDisk($record->driver));

        return $adapter->temporaryUrl($record->object_key, Carbon::now()->addSeconds($ttlSeconds));
    }

    public function deleteToRecycle(int $id): OssFile
    {
        $record = OssFile::query()->findOrFail($id);
        $record->fill([
            'status' => 'deleted',
            'recycle_at' => now(),
        ]);
        $record->delete();
        $record->save();

        return $record->refresh();
    }

    public function restore(int $id): OssFile
    {
        /** @var OssFile $record */
        $record = OssFile::query()->withTrashed()->findOrFail($id);
        $record->restore();
        $record->fill([
            'status' => 'active',
            'recycle_at' => null,
        ])->save();

        return $record->refresh();
    }

    public function purge(int $id): array
    {
        /** @var OssFile $record */
        $record = OssFile::query()->withTrashed()->findOrFail($id);
        $adapter = $this->adapter($record->driver, $record->bucket ?? $this->resolver->resolveDisk($record->driver));
        $deleted = $adapter->delete($record->object_key);

        $record->fill([
            'status' => 'purged',
            'purged_at' => now(),
        ])->save();
        $record->forceDelete();

        return ['deleted' => $deleted];
    }

    /**
     * @return array{id: int, enterprise_id: int, mime_type: string|null, content_base64: string}|null
     */
    public function contentBase64(int $id): ?array
    {
        $record = OssFile::query()->find($id);
        if ($record === null) {
            return null;
        }

        $disk = $record->bucket ?? $this->resolver->resolveDisk($record->driver);
        if (! Storage::disk($disk)->exists($record->object_key)) {
            throw new RuntimeException('File object missing');
        }

        $bytes = Storage::disk($disk)->get($record->object_key);

        return [
            'id' => $record->id,
            'enterprise_id' => $record->enterprise_id,
            'mime_type' => $record->mime_type,
            'content_base64' => base64_encode($bytes),
        ];
    }

    public function recycleBin(int $enterpriseId, int $limit = 50)
    {
        $limit = max(1, min(200, $limit));

        return OssFile::query()
            ->onlyTrashed()
            ->where('enterprise_id', $enterpriseId)
            ->orderByDesc('deleted_at')
            ->limit($limit)
            ->get();
    }

    private function adapter(string $driver, string $disk): StorageAdapterInterface
    {
        if ($driver === 'object') {
            return new ObjectStorageAdapter($disk);
        }

        return new LocalStorageAdapter($disk);
    }

    /**
     * 构造对象存储物理路径，按「公司 / 业务域 / 业务标识 / 日期」逐级隔离，
     * 避免不同公司、不同系统表单的文件混放在同一目录。
     */
    private function buildObjectKey(int $enterpriseId, ?string $bizDomain, ?string $bizId, ?string $ext): string
    {
        $now = now();
        $datePath = $now->format('Y/m/d');
        $suffix = $ext ? ('.' . ltrim($ext, '.')) : '';

        $segments = [(string) $enterpriseId];

        $domainSeg = $this->sanitizeKeySegment($bizDomain);
        if ($domainSeg !== '') {
            $segments[] = $domainSeg;
        }

        $bizSeg = $this->sanitizeKeySegment($bizId);
        if ($bizSeg !== '') {
            $segments[] = $bizSeg;
        }

        $segments[] = $datePath;
        $segments[] = (string) Str::uuid() . $suffix;

        return implode('/', $segments);
    }

    /**
     * 归一化路径片段：仅保留字母数字、下划线与短横线，避免路径穿越与非法字符。
     */
    private function sanitizeKeySegment(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = preg_replace('/[^A-Za-z0-9_-]/', '-', trim($value)) ?? '';
        $clean = trim($clean, '-');

        return mb_substr($clean, 0, 64);
    }
}
