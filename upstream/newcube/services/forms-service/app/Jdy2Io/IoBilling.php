<?php

namespace App\Jdy2Io;

use App\Jdy2Billing\BillingClient;
use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\BillingGate;

/**
 * jdy2 overlay（第四波 Z1 套餐接入）：导入导出的套餐判断，全部复用 app/Jdy2Billing 的口径——
 *   - 平台 / 身份桥 / 内部版企业（快照 exempt）、计费总开关关（enforce=false）、该项单独关拦截 = 放行；
 *   - billing 没配置 / 问不到 / 快照里还没有这一项（billing 目录没更新）= 放行（同 FormsQuota：问不到不拦）；
 *   - 拒绝时抛 BillingDenied，body 是 billing 的 §5.1 回包（FEATURE_NOT_IN_PLAN 403 / QUOTA_EXCEEDED 402），前端统一弹升级框。
 *
 * 计量项（billing CatalogSeeder）：f_form_import / f_form_export（功能开关）、form_import_rows（FLOW，行/月，
 * 按「新增 + 更新」的行数记）、form_export_max_rows（CAP，单次导出行数；另有本服务硬上限 jdy2_forms_io.max_export_rows=10000）。
 */
final class IoBilling
{
    public const F_IMPORT = 'f_form_import';

    public const F_EXPORT = 'f_form_export';

    public const IMPORT_ROWS = 'form_import_rows';

    public const EXPORT_CAP = 'form_export_max_rows';

    /** 导入各接口前：套餐不含导入 → BillingDenied(403 FEATURE_NOT_IN_PLAN) */
    public static function requireImport(int $companyId, int $userId): void
    {
        BillingGate::feature($companyId, self::F_IMPORT, $userId);
    }

    /** 导出前：套餐不含导出（目前各版本都含；平台可在套餐配置页关） */
    public static function requireExport(int $companyId, int $userId): void
    {
        BillingGate::feature($companyId, self::F_EXPORT, $userId);
    }

    /**
     * 提交一批之前：这一批的行数超过本月剩余 → 整批拒绝（402 QUOTA_EXCEEDED，data 带 remaining / need）。
     * 判断用 BillingGate::flow（本地快照判定够就放行，不够再问 billing /check，资源包也算进去）。
     */
    public static function checkImportRows(int $companyId, int $userId, int $rows): void
    {
        try {
            BillingGate::flow($companyId, self::IMPORT_ROWS, $rows, $userId);
        } catch (BillingDenied $e) {
            $body = $e->body;
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            $remaining = self::importRemaining($companyId);
            if ($remaining === null && isset($data['limit'], $data['used']) && is_numeric($data['limit']) && is_numeric($data['used'])) {
                $remaining = max(0, (int) $data['limit'] - (int) $data['used']);
            }
            if (($body['code'] ?? '') === 'QUOTA_EXCEEDED') {
                $data += ['meter' => self::IMPORT_ROWS, 'need' => $rows];
                $data['remaining'] = $remaining;
                $body['data'] = $data;
                $body['message'] = $remaining !== null
                    ? "本月剩余可导入 {$remaining} 行，这一批有 {$rows} 行，已整批拒绝。请升级套餐或购买资源包，或下月再导"
                    : '本月表单导入行数已用完，请升级套餐';
                throw new BillingDenied($e->status, $body);
            }
            throw $e;
        }
    }

    /** 提交成功后记用量：幂等键 = 任务 + 批次，重放同一批 billing 只记一次（本服务也会先以 409 拒绝重放） */
    public static function recordImportRows(int $companyId, int $userId, int $jobId, int $batchNo, int $rows): void
    {
        if ($rows <= 0) {
            return;
        }
        BillingGate::record($companyId, self::IMPORT_ROWS, $rows, 'forms-import:'.$companyId.':'.$jobId.':'.$batchNo, $userId, [
            'ref_type' => 'form_import_job', 'ref_id' => (string) $jobId,
        ]);
        // 快照缓存里的 used 已过期：下一批要按新用量判断
        BillingClient::forget($companyId);
    }

    /** 本月剩余可导入行数：-1 不限；null = 不知道（billing 没配置 / 问不到 / 没这一项，此时不拦） */
    public static function importRemaining(int $companyId): ?int
    {
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return -1;
        }
        $row = $ent['meters'][self::IMPORT_ROWS] ?? null;
        if (! is_array($row) || ! is_numeric($row['limit'] ?? null)) {
            return null;
        }
        if ((int) $row['limit'] < 0 || ($row['enforce'] ?? true) === false) {
            return -1;
        }
        if (is_numeric($row['available'] ?? null)) {
            return max(-1, (int) $row['available']);
        }

        return max(0, (int) $row['limit'] - (int) ($row['used'] ?? 0));
    }

    /** 套餐功能开关当前值（给设置接口展示用，不问 billing /check、不抛）：true 开 / false 关 / null 不知道（按开处理） */
    public static function featureOn(int $companyId, string $feature): ?bool
    {
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return true;
        }
        $features = is_array($ent['features'] ?? null) ? $ent['features'] : [];
        if (! array_key_exists($feature, $features)) {
            return null;
        }

        return (int) $features[$feature] === 1;
    }

    /** 本次导出的行数上限 = min(套餐单次上限, 本服务硬上限)；套餐不限 / 不知道时就是硬上限 */
    public static function exportLimit(int $companyId): int
    {
        $hard = (int) config('jdy2_forms_io.max_export_rows', 10000);
        $plan = BillingGate::effectiveLimit($companyId, self::EXPORT_CAP);
        if ($plan === null || $plan < 0) {
            return $hard;
        }

        return min($hard, $plan);
    }

    /** 套餐单次导出上限（展示用）：null = 不限或不知道 */
    public static function planExportLimit(int $companyId): ?int
    {
        $plan = BillingGate::effectiveLimit($companyId, self::EXPORT_CAP);

        return $plan === null || $plan < 0 ? null : $plan;
    }

    /** 导出行数超过套餐上限（硬上限之内）→ 问 billing 要权威结论（402 QUOTA_EXCEEDED，带 upgrade_to） */
    public static function checkExportRows(int $companyId, int $userId, int $total): void
    {
        BillingGate::cap($companyId, self::EXPORT_CAP, $total, $userId);
    }

    /** 某个版本码的中文名（升级引导用）；只用于提示文字 */
    public static function upgradeTarget(int $companyId, string $meter): ?string
    {
        $ent = BillingClient::entitlements($companyId);
        $row = is_array($ent['meters'][$meter] ?? null) ? $ent['meters'][$meter] : null;

        return is_string($row['upgrade_to'] ?? null) ? $row['upgrade_to'] : null;
    }

    private static function unrestricted(array $ent): bool
    {
        return ! empty($ent['exempt']) || (array_key_exists('enforce', $ent) && $ent['enforce'] === false);
    }
}
