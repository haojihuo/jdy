<?php

namespace App\Http\Controllers;

use App\Jdy2\CustomerStats\StatsApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计，C0 §3.2）：企业成员关系只读统计（user_companies）。
 * 不读 users.mobile / name / email / password、user_companies.frozen_reason。
 */
class Jdy2CustomerStatsController extends Controller
{
    private const INVENTORY_LIMIT = 2000;

    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $items = $this->collect($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '账号库暂时取不到', 503);
        }

        return StatsApi::batch('users', $items);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function collect(array $ids): array
    {
        $items = [];
        foreach ($ids as $cid) {
            $items[$cid] = [
                'memberships' => 0,          // user_companies 行数
                'members_active' => 0,       // member_status = active
                'members_frozen' => 0,       // member_status ≠ active
                'last_entered_at' => null,   // MAX(last_entered_at)
                'last_login_at' => null,     // 成员 users.last_login_at 最大值
                'owner_user_id' => null,     // is_owner = 1（多个时取 user_id 最小的）
                // 以下为 C0 之外的补充键
                'super_admins' => 0,
                'admins' => 0,
                'employees' => 0,
                'entered_30d' => 0,          // 近 30 天进入过的成员数
                'last_joined_at' => null,
                'owner_user_ids' => [],
                'super_admin_user_ids' => [],
            ];
        }
        $since = now()->subDays(30);
        $rows = DB::table('user_companies')->whereIn('company_id', $ids)
            ->selectRaw("company_id,
                COUNT(*) AS memberships,
                SUM(CASE WHEN member_status = 'active' THEN 1 ELSE 0 END) AS members_active,
                SUM(CASE WHEN permission_level = 'super_admin' THEN 1 ELSE 0 END) AS super_admins,
                SUM(CASE WHEN permission_level = 'admin' THEN 1 ELSE 0 END) AS admins,
                SUM(CASE WHEN permission_level = 'employee' THEN 1 ELSE 0 END) AS employees,
                SUM(CASE WHEN last_entered_at >= ? THEN 1 ELSE 0 END) AS entered_30d,
                MAX(last_entered_at) AS last_entered_at,
                MAX(joined_at) AS last_joined_at", [$since])
            ->groupBy('company_id')->get();
        foreach ($rows as $r) {
            $cid = (int) $r->company_id;
            foreach (['memberships', 'members_active', 'super_admins', 'admins', 'employees', 'entered_30d'] as $k) {
                $items[$cid][$k] = (int) $r->{$k};
            }
            $items[$cid]['members_frozen'] = $items[$cid]['memberships'] - $items[$cid]['members_active'];
            $items[$cid]['last_entered_at'] = StatsApi::iso($r->last_entered_at);
            $items[$cid]['last_joined_at'] = StatsApi::iso($r->last_joined_at);
        }
        $logins = DB::table('user_companies as uc')->join('users as u', 'u.id', '=', 'uc.user_id')
            ->whereIn('uc.company_id', $ids)->selectRaw('uc.company_id AS company_id, MAX(u.last_login_at) AS last_login_at')
            ->groupBy('uc.company_id')->get();
        foreach ($logins as $r) {
            $items[(int) $r->company_id]['last_login_at'] = StatsApi::iso($r->last_login_at);
        }
        $roles = DB::table('user_companies')->whereIn('company_id', $ids)
            ->where(fn ($q) => $q->where('is_owner', 1)->orWhere('permission_level', 'super_admin'))
            ->orderBy('user_id')->get(['company_id', 'user_id', 'is_owner', 'permission_level']);
        foreach ($roles as $r) {
            $cid = (int) $r->company_id;
            if ((int) $r->is_owner === 1) {
                $items[$cid]['owner_user_ids'][] = (int) $r->user_id;
                $items[$cid]['owner_user_id'] ??= (int) $r->user_id;
            }
            if ((string) $r->permission_level === 'super_admin') {
                $items[$cid]['super_admin_user_ids'][] = (int) $r->user_id;
            }
        }

        return $items;
    }

    public function inventory(int $cid): JsonResponse
    {
        $limit = max(1, (int) (config('jdy2_customer_stats.inventory_limit') ?: self::INVENTORY_LIMIT));
        try {
            $summary = $this->collect([$cid])[$cid];
            $rows = DB::table('user_companies as uc')->leftJoin('users as u', 'u.id', '=', 'uc.user_id')
                ->where('uc.company_id', $cid)
                ->orderByDesc('uc.is_owner')->orderBy('uc.id')->limit($limit + 1)
                ->get(['uc.user_id', 'uc.member_status', 'uc.is_owner', 'uc.permission_level', 'uc.joined_at', 'uc.last_entered_at', 'uc.frozen_at', 'u.status as user_status', 'u.last_login_at']);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '账号库暂时取不到', 503);
        }

        return StatsApi::ok('users', [
            'company_id' => $cid,
            'summary' => $summary,
            'members' => $rows->take($limit)->map(fn ($r) => [
                'user_id' => (int) $r->user_id,
                'member_status' => (string) $r->member_status,
                'is_owner' => (bool) $r->is_owner,
                'joined_at' => StatsApi::iso($r->joined_at),
                'last_entered_at' => StatsApi::iso($r->last_entered_at),
                // 以下为 C0 之外的补充键（都不是个人字段原值）
                'permission_level' => $r->permission_level !== null ? (string) $r->permission_level : null,
                'frozen_at' => StatsApi::iso($r->frozen_at),
                'user_status' => $r->user_status !== null ? (int) $r->user_status : null, // 1 正常 2 全平台冻结 3 待激活
                'last_login_at' => StatsApi::iso($r->last_login_at),
            ])->values()->all(),
            'truncated' => $rows->count() > $limit,
        ]);
    }
}
