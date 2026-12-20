<?php

namespace App\LowCode\OssEngine;

use App\Models\OssFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class OssFileService
{
    public function upload(array $payload, UploadedFile $file): OssFile
    {
        $driver = (string) config('oss.default_driver', 'local');
        $disk = $this->resolveStorageDisk($driver, $payload['biz_domain'] ?? null);

        $ext = $file->getClientOriginalExtension();
        $key = $this->buildObjectKey(
            (int) $payload['enterprise_id'],
            $payload['biz_domain'] ?? null,
            $payload['biz_id'] ?? null,
            $ext
        );
        Storage::disk($disk)->put($key, $file->getContent(), ['visibility' => 'private']);

        return OssFile::query()->create([
            'enterprise_id' => $payload['enterprise_id'],
            'biz_domain' => $payload['biz_domain'] ?? null,
            'biz_id' => $payload['biz_id'] ?? null,
            'driver' => $driver,
            'bucket' => $disk,
            'object_key' => $key,
            'origin_filename' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType() ?? 'application/octet-stream',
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

        $disk = $record->bucket ?? config('oss.local_disk', 'public');
        /** @var \Illuminate\Filesystem\FilesystemAdapter $storage */
        $storage = Storage::disk($disk);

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
                : $storage->url($record->object_key),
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
        if ($driver !== 'object' && $this->isApprovalSignature($bizDomain)) {
            return 'local';
        }

        return $driver === 'object'
            ? (string) config('oss.object_disk', 's3')
            : (string) config('oss.local_disk', 'public');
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

        $disk = $record->bucket ?? config('oss.local_disk', 'public');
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

    public function temporaryUrl(int $id, int $ttlSeconds = 600): ?string
    {
        $record = OssFile::query()->find($id);
        if ($record === null) {
            return null;
        }

        $disk = $record->bucket ?? config('oss.local_disk', 'public');
        /** @var \Illuminate\Filesystem\FilesystemAdapter $storage */
        $storage = Storage::disk($disk);

        return $storage->temporaryUrl($record->object_key, Carbon::now()->addSeconds($ttlSeconds));
    }

    public function deleteToRecycle(int $id): ?OssFile
    {
        $record = OssFile::query()->find($id);
        if ($record === null) {
            return null;
        }

        $record->fill([
            'status' => 'deleted',
            'recycle_at' => now(),
        ]);
        $record->delete();
        $record->save();

        return $record->refresh();
    }

    public function restore(int $id): ?OssFile
    {
        /** @var OssFile|null $record */
        $record = OssFile::query()->withTrashed()->find($id);
        if ($record === null) {
            return null;
        }

        $record->restore();
        $record->fill([
            'status' => 'active',
            'recycle_at' => null,
        ])->save();

        return $record->refresh();
    }

    public function purge(int $id): ?array
    {
        /** @var OssFile|null $record */
        $record = OssFile::query()->withTrashed()->find($id);
        if ($record === null) {
            return null;
        }

        $disk = $record->bucket ?? config('oss.local_disk', 'public');
        $deleted = Storage::disk($disk)->delete($record->object_key);
        $record->forceDelete();

        return ['deleted' => $deleted];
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

    /**
     * 构造对象存储物理路径，按「公司 / 业务域 / 业务标识 / 日期」逐级隔离，
     * 避免不同公司、不同系统表单的文件混放在同一目录。
     */
    private function buildObjectKey(int $enterpriseId, ?string $bizDomain, ?string $bizId, ?string $ext): string
    {
        $datePath = now()->format('Y/m/d');
        $suffix = $ext ? '.' . ltrim($ext, '.') : '';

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
