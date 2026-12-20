<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\MenuContext;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** /api/v1/internal/market/**（Core 部分）：menu-context、partner-events、partner-products/count */
final class InternalController extends Controller
{
    public function menuContext(Request $r, MenuContext $menu): JsonResponse
    {
        return Api::ok($menu->build((int) $r->query('company_id', 0), (int) $r->query('user_id', 0), (string) $r->query('platform_admin', '') === '1'));
    }

    /** partner 投事件：{event_uid, type, subject_id?, ...} 或 {events:[...]}；type 统一加 partner. 前缀后进 MarketEvents（event_uid 去重） */
    public function partnerEvents(Request $r): JsonResponse
    {
        $events = $r->has('events') ? (array) $r->input('events') : [$r->all()];
        $out = [];
        foreach ($events as $e) {
            $type = (string) ($e['type'] ?? '');
            $uid = (string) ($e['event_uid'] ?? '');
            if ($type === '' || $uid === '') {
                throw MarketException::validation(['type' => ['事件缺少 type 或 event_uid']]);
            }
            $type = str_starts_with($type, 'partner.') ? $type : 'partner.'.$type;
            $payload = (array) ($e['payload'] ?? []) + array_diff_key($e, ['payload' => 1]);
            $out[] = ['event_uid' => $uid, 'accepted' => MarketEvents::emit($type, $payload, 'pt:'.$uid, 'partner-service')];
        }

        return Api::ok(['items' => $out]);
    }

    public function partnerProductsCount(Request $r): JsonResponse
    {
        $pid = (int) $r->query('partner_id', 0);
        if ($pid <= 0) {
            throw MarketException::validation(['partner_id' => ['必填']]);
        }
        $by = DB::table('mkt_products')->where('owner_partner_id', $pid)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();

        return Api::ok(['partner_id' => $pid, 'total' => array_sum($by), 'on_sale' => $by['ON_SALE'] ?? 0,
            'listed' => array_sum(array_intersect_key($by, array_flip(['ON_SALE', 'PAUSED', 'IN_REVIEW', 'APPROVED']))), 'by_status' => (object) $by]);
    }
}
