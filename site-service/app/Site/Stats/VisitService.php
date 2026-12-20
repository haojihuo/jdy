<?php

namespace App\Site\Stats;

use App\Site\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 访问统计（按日 × 页面聚合）：pv 每次 +1；uv 用「IP 哈希 + 日 + 页」在缓存里记一天，首次才 +1。不存 IP 原文。
 */
class VisitService
{
    public function hit(Site $site, string $pageKey, string $ip): void
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,31}$/', $pageKey) !== 1) {
            $pageKey = 'other';
        }
        $day = now()->toDateString();
        $ipHash = substr(hash_hmac('sha256', $ip, (string) config('app.key')), 0, 32);
        $first = Cache::add("site:uv:{$site->id}:{$day}:{$pageKey}:{$ipHash}", 1, 86400 + 3600);
        $updated = DB::table('site_visits')->where(['site_id' => $site->id, 'day' => $day, 'page_key' => $pageKey])
            ->update(['pv' => DB::raw('pv + 1'), 'uv' => DB::raw('uv + '.($first ? 1 : 0)), 'updated_at' => now()]);
        if ($updated === 0) {
            DB::table('site_visits')->insertOrIgnore(['site_id' => $site->id, 'day' => $day, 'page_key' => $pageKey, 'pv' => 1, 'uv' => $first ? 1 : 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return array{days: list<array{day: string, pv: int, uv: int}>, pv: int, uv: int, leads: int} */
    public function summary(Site $site, int $days): array
    {
        $days = max(1, min(90, $days));
        $from = now()->subDays($days - 1)->toDateString();
        $rows = DB::table('site_visits')->where('site_id', $site->id)->where('day', '>=', $from)
            ->selectRaw('day, SUM(pv) as pv, SUM(uv) as uv')->groupBy('day')->get()->keyBy(fn ($r) => substr((string) $r->day, 0, 10));
        $list = [];
        $pv = 0;
        $uv = 0;
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = now()->subDays($i)->toDateString();
            $r = $rows[$d] ?? null;
            $list[] = ['day' => $d, 'pv' => (int) ($r->pv ?? 0), 'uv' => (int) ($r->uv ?? 0)];
            $pv += (int) ($r->pv ?? 0);
            $uv += (int) ($r->uv ?? 0);
        }
        $leads = DB::table('site_leads_log')->where('site_id', $site->id)->whereIn('status', ['ok', 'pending'])
            ->where('created_at', '>=', now()->subDays($days - 1)->startOfDay())->count();

        return ['days' => $list, 'pv' => $pv, 'uv' => $uv, 'leads' => $leads];
    }
}
