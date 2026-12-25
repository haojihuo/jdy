<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\PartnerClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * partner-service → 网关：某家企业的伙伴身份 / 团队分工变了，作废这家企业的伙伴菜单缓存（overlay 新增文件）。
 *
 *   POST /api/v1/internal/jdy2/partner/menu-changed
 *   头  X-Partner-Internal-Token: <PARTNER_INTERNAL_TOKEN>
 *   体  {company_id}
 *
 * 只清一家企业，不提供清全站的写法。口令没配置 / 不对一律 404（当接口不存在），与 delegation/notify 一致。
 * 调用方是 partner-service 的 App\Modules\Core\Services\MenuNotifier。
 */
class Jdy2PartnerMenuNotifyController extends Controller
{
    public function notify(Request $request): JsonResponse
    {
        $expected = (string) config('atomic.partner_internal_token', '');
        $given = (string) $request->header('X-Partner-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Not Found'], 404);
        }
        $companyId = $request->input('company_id');
        if (! is_int($companyId) || $companyId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'company_id 必填'], 422);
        }
        if (! PartnerClient::forgetCompanyMenus($companyId)) {
            return response()->json(['code' => 'CACHE_UNWRITABLE'], 503);
        }

        return response()->json(['code' => 'OK']);
    }
}
