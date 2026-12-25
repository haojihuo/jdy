<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FileLinkFilter;
use App\Support\Jdy2\CompanyHold;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * 内部口：告诉 billing 这台网关的到期冻结闸门开没开（overlay 新增文件；契约 product/67 §8）。
 * GET /api/v1/internal/jdy2/company-hold，头 X-Billing-Internal-Token = 网关调 billing 用的同一个内部口令。
 * billing 冻结、清除之前先问这里：不是 on、问不到、返回看不懂，都不许冻结和清除。
 * link_hold：停用企业的附件网址是不是已经不再签（契约 §17.2 LINK_HOLD），只认签名入口自己带的标记，不看签名开关开没开。
 * 口令没配置 / 不对、或带反代头（从 nginx 进来的）一律 404，和 /internal/market/* 一致。
 */
class Jdy2CompanyHoldController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $token = (string) config('atomic.billing_internal_token', '');
        $given = (string) $request->headers->get('X-Billing-Internal-Token', '');
        $proxied = array_filter(['X-Forwarded-For', 'X-Real-IP', 'Forwarded', 'X-Forwarded-Host'], static fn (string $h): bool => $request->headers->has($h)) !== [];
        if ($token === '' || $given === '' || ! hash_equals($token, $given) || $proxied) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => [
            'gate' => CompanyHold::enabled() ? 'on' : 'off',
            'link_hold' => self::linkHold(),
        ]]);
    }

    /** 类不存在、没有标记、标记不是 true 都算没做好；标记引用的类没跟着上时读它会抛错，也算没做好，不能连累 gate */
    public static function linkHold(string $filter = Jdy2FileLinkFilter::class): bool
    {
        try {
            $mark = $filter.'::SKIPS_HELD_COMPANY';

            return class_exists($filter) && defined($mark) && constant($mark) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
