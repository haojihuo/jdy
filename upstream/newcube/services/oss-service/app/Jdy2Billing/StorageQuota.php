<?php

namespace App\Jdy2Billing;

use App\Models\OssFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：oss-service 的两个计量项（契约 §3）。
 *   - single_file_mb（CAP）：单个文件大小；
 *   - storage_mb（STOCK）：企业附件总占用。
 *
 * 占用口径同 Jdy2OssUploadPolicy（审计 D 包）：本企业全部文件之和，回收站里的也算（物理上还占着）。
 * 本地按字节精确比较；只有本地判定超了才问 billing，给 billing 的数按 MB 向上取整。
 *
 * billing 没配置 / 不可用：单文件放行（契约 D11「单张上传放行」）；总容量回落 Jdy2OssUploadPolicy 原有的
 * OSS_ENTERPRISE_QUOTA_MB / OSS_QUOTA_ENFORCE（那一层在 Jdy2OssServiceGuard 里本来就一直在跑）。
 */
final class StorageQuota
{
    private const MB = 1048576;

    /** 两项都放行（或 billing 不可用）就正常返回；拒绝抛 BillingDenied。 */
    public static function check(UploadedFile $file, int $companyId, int $userId = 0): void
    {
        self::checkBytes((int) $file->getSize(), $companyId, $userId);
    }

    /** 同上，只按大小判（分片上传开始时文件还没到）。$pending = 本企业正在分片传、还没入库的字节数 */
    public static function checkBytes(int $size, int $companyId, int $userId = 0, int $pending = 0): void
    {
        if ($companyId <= 0) {
            return;
        }
        $size = max(0, $size);

        $capLimit = BillingGate::effectiveLimit($companyId, 'single_file_mb');
        if ($capLimit !== null && $capLimit >= 0 && $size > $capLimit * self::MB) {
            BillingGate::cap($companyId, 'single_file_mb', (int) ceil($size / self::MB), $userId);
        }

        $limit = BillingGate::effectiveLimit($companyId, 'storage_mb');
        if ($limit === null || $limit < 0) {
            return;
        }
        $used = self::usedBytes($companyId);
        if ($used === null || $used + $pending + $size <= $limit * self::MB) {
            return;
        }
        $used += $pending;
        BillingGate::stock($companyId, 'storage_mb', (int) ceil($used / self::MB), max(1, (int) ceil($size / self::MB)), $userId);
    }

    public static function usedBytes(int $companyId): ?int
    {
        try {
            return TrashedSystems::usedBytes($companyId); // jdy2-close: used
            return (int) OssFile::query()->withTrashed()->where('enterprise_id', $companyId)->sum('size');
        } catch (Throwable $e) {
            Log::warning('jdy2_billing.storage_sum_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
