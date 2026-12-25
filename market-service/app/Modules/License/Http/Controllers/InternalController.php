<?php

namespace App\Modules\License\Http\Controllers;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\License\Services\Gifts;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\RuntimeSnapshot;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** /api/v1/internal/market/**（License 部分）：网关、ai-service、installer、billing 调 */
final class InternalController extends Controller
{
    public function __construct(private readonly RuntimeSnapshot $snapshot, private readonly Installations $installations, private readonly Gifts $gifts) {}

    public function runtimeSnapshot(Request $r): JsonResponse
    {
        $cid = (int) $r->query('company_id', 0);
        if ($cid <= 0) {
            throw MarketException::validation(['company_id' => ['必填']]);
        }

        return Api::ok($this->snapshot->forCompany($cid));
    }

    public function toolLicense(Request $r): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'tool_id' => 'required|string|max:64']);

        return Api::ok($this->snapshot->toolLicense((int) $b['company_id'], (string) $b['tool_id']));
    }

    /** installer 投事件：{event_uid, type, company_id, task_id?, license_id?, installation_id?, data}；event_uid 去重 */
    public function installerEvents(Request $r): JsonResponse
    {
        $events = $r->has('events') ? (array) $r->input('events') : [$r->all()];
        $out = [];
        foreach ($events as $e) {
            $type = (string) ($e['type'] ?? '');
            $uid = (string) ($e['event_uid'] ?? '');
            if ($type === '' || $uid === '') {
                throw MarketException::validation(['type' => ['事件缺少 type 或 event_uid']]);
            }
            $type = str_starts_with($type, 'installer.') ? $type : 'installer.'.$type;
            $accepted = MarketEvents::emit($type, $e, 'inst:'.$uid, 'installer-service');
            // emit 写库失败（死锁、锁等待超时、断连）也返回 false：没落库就不能答「收到」，否则 installer 不再重投，这条结果就永远丢了
            if (! $accepted && ! DB::table('mkt_events')->where('event_uid', mb_substr('inst:'.$uid, 0, 128))->exists()) {
                throw MarketException::upstream('market');
            }
            $out[] = ['event_uid' => $uid, 'accepted' => $accepted];
        }

        return Api::ok(['items' => $out]);
    }

    public function verifyInstallToken(Request $r): JsonResponse
    {
        $token = (string) ($r->query('token') ?: $r->input('token', ''));
        if ($token === '') {
            throw MarketException::validation(['token' => ['必填']]);
        }

        return Api::ok($this->installations->verifyToken($token));
    }

    /** installer 开始安装 / 升级前：这些版本里哪些已召回 */
    public function installCheck(Request $r): JsonResponse
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $r->query('version_ids', '')))));
        if ($ids === [] || count($ids) > 200) {
            throw MarketException::validation(['version_ids' => ['必填，最多 200 个']]);
        }

        return Api::ok(['recalled' => array_values(array_filter($ids, [\App\Modules\Catalog\Services\InstallGate::class, 'recalled']))]);
    }

    /** billing MH8：套餐开通时投赠品 {company_id, order_no, items:[{product_id|product_code, sku_id?}], expires_at?} */
    public function editionGifts(Request $r): JsonResponse
    {
        // billing EDITION_GIFT 投递体：{event_key, company_id, edition_code, order_no, order_type, source_ref, items:[{product_code|product_id, sku_id?, qty}], expires_at, occurred_at}
        // 幂等：每个赠品的授权 source_ref = gift:<billing 单号>:<商品 id>（同一投递重放不重复发）
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'order_no' => 'required|string|max:64', 'items' => 'present|array|max:50', 'expires_at' => 'nullable|date']);

        return Api::ok($this->gifts->grantEditionGifts((int) $b['company_id'], (string) $b['order_no'], $b['items'], $b['expires_at'] ?? null));
    }

    public function giftDeductions(Request $r): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'order_no' => 'required|string|max:64']);

        return Api::ok($this->gifts->deductions((int) $b['company_id'], (string) $b['order_no']));
    }

    public function revokeGifts(Request $r): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'order_no' => 'required|string|max:64', 'reason' => 'required|string|max:200']);

        return Api::ok($this->gifts->revokeUninstalled((int) $b['company_id'], (string) $b['order_no'], (string) $b['reason']));
    }
}
