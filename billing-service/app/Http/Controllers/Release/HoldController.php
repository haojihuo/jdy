<?php

namespace App\Http\Controllers\Release;

use App\Billing\EntitlementService;
use App\Billing\Release\Day;
use App\Billing\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 服务间：这家企业现在停没停、停用过哪几段时间（契约 67 §8）。口令和 release-holds 同一个。 */
class HoldController
{
    public function show(Request $r, EntitlementService $ent, int $cid): JsonResponse
    {
        $token = (string) config('release.holds.token');
        if ($token === '' || ! hash_equals($token, (string) $r->headers->get('X-Release-Holds-Token', ''))) {
            return Api::fail('FORBIDDEN', '没有权限', 403);
        }
        // 审批每 5 分钟会把所有企业问一遍，记时间最多一分钟写一次
        DB::table('rel_runtime')->where('id', 1)->where(fn ($q) => $q->whereNull('hold_seen_at')->orWhere('hold_seen_at', '<', now()->subMinute()))->update(['hold_seen_at' => now()]);
        $hold = $ent->snapshot($cid)['data_hold'] ?? null;
        $out = [];
        foreach (DB::table('rel_cases')->where('company_id', $cid)->where('scope', 'COMPANY')->whereNotNull('frozen_at')->orderBy('frozen_at')->get(['frozen_at', 'recovered_at']) as $c) {
            // 已经续费、巡检还没来得及改状态的：停用到现在为止
            $to = $c->recovered_at !== null ? Day::at($c->recovered_at)->getTimestamp() : ($hold === null ? Day::now()->getTimestamp() : null);
            $out[] = [Day::at($c->frozen_at)->getTimestamp(), $to];
        }

        return Api::ok(['company_id' => $cid, 'data_hold' => $hold, 'frozen' => $out]);
    }
}
