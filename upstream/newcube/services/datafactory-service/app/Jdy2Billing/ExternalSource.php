<?php

namespace App\Jdy2Billing;

use App\Models\DfExternalConnection;

/**
 * jdy2 overlay 新增文件（免费版额度）：外部数据源 = 连接外部数据库 + 上传文件建数据集，企业基础版起可用。
 * 免费版开了数据工厂是为了装得下商店应用（只用本企业的表单当数据源），这两样另外用 f_df_external 管。
 * 已经建好的连接、数据集照常看、改、用、删，只拦新建。billing 问不到时放行（和其它开关一致）。
 */
class ExternalSource
{
    public const FEATURE = 'f_df_external';

    public const MESSAGE = '连接外部数据库、上传文件建数据集，企业基础版起可用';

    /** @throws BillingDenied */
    public static function guard(int $companyId, int $userId = 0): void
    {
        try {
            BillingGate::feature($companyId, self::FEATURE, $userId);
        } catch (BillingDenied $e) {
            throw ($e->body['code'] ?? '') === 'FEATURE_NOT_IN_PLAN' ? new BillingDenied($e->status, ['message' => self::MESSAGE] + $e->body) : $e;
        }
    }

    public static function allowed(int $companyId, int $userId = 0): bool
    {
        try {
            self::guard($companyId, $userId);

            return true;
        } catch (BillingDenied) {
            return false;
        }
    }

    /** 套餐里这一项的原值（不看拦截开没开）；null = 不受限或还没有这一项。给上线检查用 */
    public static function planValue(int $companyId): ?int
    {
        $v = (BillingClient::entitlements($companyId)['features'] ?? [])[self::FEATURE] ?? null;

        return $v === null ? null : (int) $v;
    }

    public static function hasConnection(int $companyId): bool
    {
        return DfExternalConnection::query()->where('company_id', $companyId)->exists();
    }
}
