<?php

namespace App\Modules\Delegation\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 读 D 包的合作关系。委托必须建立在「生效中的合作」上（P5 §2、契约 §3.11）。
 * D 的类不存在 / 表不存在时一律按「没有合作」处理（fail-closed），不会因为依赖缺失而放行。
 */
class Cooperations
{
    private const COOP = 'App\\Modules\\Coop\\Services\\CoopService';

    /** @return array{active: bool, cooperation_id: ?int, membership_id: ?int} */
    public function relation(int $companyId, int $subjectId): array
    {
        if (class_exists(self::COOP)) {
            $r = (array) app(self::COOP)->relation($companyId, $subjectId);

            return ['active' => (bool) ($r['active'] ?? false), 'cooperation_id' => $r['cooperation_id'] ?? null, 'membership_id' => $r['membership_id'] ?? null];
        }

        return ['active' => false, 'cooperation_id' => null, 'membership_id' => null];
    }

    /** 企业建委托时可选的服务商：只列生效中的合作 @return list<array<string, mixed>> */
    public function partnersOf(int $companyId): array
    {
        if (! Schema::hasTable('pd_cooperations')) {
            return [];
        }
        $rows = DB::table('pd_cooperations as c')->join('pt_subjects as s', 's.id', '=', 'c.subject_id')
            ->where('c.company_id', $companyId)->where('c.status', 'accepted')->whereNotNull('c.active_key')
            ->orderByDesc('c.accepted_at')->limit(200)
            ->get(['c.id as cooperation_id', 'c.subject_id', 'c.membership_id', 'c.role_code', 's.display_name', 's.company_id']);
        $out = [];
        foreach ($rows as $r) {
            $caps = [];
            foreach (DB::table('pt_memberships')->where('subject_id', $r->subject_id)->pluck('id') as $mid) {
                foreach (['CAP_DELEGATE_BUILD', 'CAP_DELEGATE_DATA'] as $c) {
                    if (app(\App\Modules\Core\Services\PartnerDirectory::class)->can((int) $mid, $c)) {
                        $caps[$c] = true;
                    }
                }
            }
            $out[] = [
                'partner_subject_id' => (int) $r->subject_id, 'name' => (string) $r->display_name, 'cooperation_id' => (int) $r->cooperation_id,
                'membership_id' => $r->membership_id !== null ? (int) $r->membership_id : null, 'role_code' => $r->role_code,
                'role_type_code' => $r->role_code, 'role_type_name' => $r->role_code !== null ? DB::table('pt_role_types')->where('code', $r->role_code)->value('name') : null,
                'capabilities' => array_keys($caps),
                'can_build' => isset($caps['CAP_DELEGATE_BUILD']), 'can_data' => isset($caps['CAP_DELEGATE_DATA']),
            ];
        }

        return $out;
    }
}
