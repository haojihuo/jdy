<?php

namespace App\Release;

use App\Jdy2Billing\BillingClient;
use Illuminate\Http\JsonResponse;
use Jdy2\Release\CompanyHold;
use RuntimeException;

/**
 * 企业到期停用（契约 product/67 §8）。定时运行跳过、不补跑，手动运行回 409；规则开关不动。
 * 带自己的响应 409 COMPANY_FROZEN：外层没有专门接的，框架按它回，不会变成 500。
 */
final class CompanyFrozen extends RuntimeException
{
    /** 停用了返回原因；没停、共用包没装、问不到又没有上一次结果都是 null */
    public static function why(int $companyId): ?string
    {
        if (! class_exists(CompanyHold::class)) {
            $load = dirname(__DIR__, 5).'/packages/jdy-release/load.php';
            if (! is_file($load)) {
                return null;
            }
            require_once $load;
        }
        $hold = CompanyHold::of($companyId, static fn (): ?array => BillingClient::entitlements($companyId));

        return $hold === null ? null : CompanyHold::message($hold);
    }

    public static function check(int $companyId): void
    {
        if (($why = self::why($companyId)) !== null) {
            throw new self($why);
        }
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'COMPANY_FROZEN', 'message' => $this->getMessage()], 409, [], JSON_UNESCAPED_UNICODE);
    }

    /** 业务拒绝，不进错误日志 */
    public function report(): bool
    {
        return true;
    }
}
