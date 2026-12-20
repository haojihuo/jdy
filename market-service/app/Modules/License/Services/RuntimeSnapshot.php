<?php

namespace App\Modules\License\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 运行时快照（M3 §5.2，契约 §7.2）：网关 EnforceMarketLicense 与 ai-service ToolRunner 的数据源。
 *   {version, systems:{<sid>:{state, mode, license_id, product_id, expires_at, seats}}, tools:{<tool_id>:{state, license_id, product_id}}}
 * 只列「在用」安装实例（INSTALLING / ACTIVE / PARTIAL）。state 原样给 C2 的值，网关按矩阵拦（TRIAL_FROZEN 按 READONLY，
 * EXPIRED / REFUNDED 按 SUSPENDED / REVOKED）。同一系统多个授权时取「最宽松」的一个（例如续费新授权 ACTIVE 覆盖旧的）。
 * 没有任何市场系统的企业返回空对象（网关缓存 10 分钟）。
 */
final class RuntimeSnapshot
{
    private const RANK = ['ACTIVE' => 0, 'GRACE' => 1, 'TRIAL_FROZEN' => 2, 'READONLY' => 3, 'SUSPENDED' => 4, 'EXPIRED' => 5, 'REFUNDED' => 6, 'REVOKED' => 7];

    public function forCompany(int $companyId): array
    {
        $rows = DB::table('lic_installations as i')->join('lic_licenses as l', 'l.id', '=', 'i.license_id')
            ->where('i.company_id', $companyId)->where('l.company_id', $companyId)->whereIn('i.state', ['INSTALLING', 'ACTIVE', 'PARTIAL'])
            ->select('i.system_ids', 'i.tool_ids', 'l.id', 'l.state', 'l.mode', 'l.product_id', 'l.expires_at', 'l.seats', 'l.parent_license_id', 'l.updated_at', 'l.state_changed_at')->get();
        $systems = [];
        $tools = [];
        foreach ($rows as $r) {
            $state = (string) $r->state;
            // 组合子授权跟随父授权的状态（父到期 / 吊销时整组一起拦）
            if ($r->parent_license_id) {
                $ps = DB::table('lic_licenses')->where('id', $r->parent_license_id)->value('state');
                if ($ps !== null && (self::RANK[$ps] ?? 0) > (self::RANK[$state] ?? 0)) {
                    $state = (string) $ps;
                }
            }
            $entry = ['state' => $state, 'mode' => $r->mode, 'license_id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'expires_at' => $r->expires_at, 'seats' => $r->seats !== null ? (int) $r->seats : null];
            // MG.md §4：readonly_since（ISO）给网关判断审批 30 天办理窗口；只读 / 冻结 / 停用时才有
            if (in_array($state, ['READONLY', 'TRIAL_FROZEN', 'SUSPENDED', 'EXPIRED'], true) && $r->state_changed_at) {
                $entry['readonly_since'] = Clock::parse((string) $r->state_changed_at)?->toIso8601String();
            }
            foreach (Clock::decode($r->system_ids) as $sid) {
                $k = (string) $sid;
                if (! isset($systems[$k]) || (self::RANK[$state] ?? 9) < (self::RANK[$systems[$k]['state']] ?? 9)) {
                    $systems[$k] = $entry;
                }
            }
            foreach (Clock::decode($r->tool_ids) as $tid) {
                $k = (string) $tid;
                if (! isset($tools[$k]) || (self::RANK[$state] ?? 9) < (self::RANK[$tools[$k]['state']] ?? 9)) {
                    $tools[$k] = ['state' => $state, 'license_id' => (int) $r->id, 'product_id' => (int) $r->product_id];
                }
            }
        }
        ksort($systems);
        ksort($tools);
        $body = ['systems' => (object) $systems, 'tools' => (object) $tools];

        return ['version' => substr(hash('sha256', json_encode($body)), 0, 16)] + $body;
    }

    /** ai-service ToolRunner（MG.md §4）：{tool_id, allowed, state, license_id, product_id, market_tool}；不是市场工具 → allowed=true、其余 null */
    public function toolLicense(int $companyId, string $toolId): array
    {
        $snap = $this->forCompany($companyId);
        $t = ((array) $snap['tools'])[$toolId] ?? null;
        if ($t === null) {
            return ['tool_id' => $toolId, 'allowed' => true, 'state' => null, 'license_id' => null, 'product_id' => null, 'market_tool' => false];
        }

        return ['tool_id' => $toolId, 'allowed' => in_array($t['state'], Licenses::RUNNABLE, true), 'state' => $t['state'], 'license_id' => $t['license_id'], 'product_id' => $t['product_id'], 'market_tool' => true];
    }
}
