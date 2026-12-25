<?php

namespace App\Release;

use App\Jdy2Billing\BillingClient;
use Illuminate\Http\JsonResponse;
use Jdy2\Release\CompanyHold;
use RuntimeException;

/**
 * 企业到期停用（契约 product/67 §8）。页面填单、导入、单据转换、回写、自动加减、二维码、AI 写入最后都走同一组写入口，在那里挡一次就够。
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
