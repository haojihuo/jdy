<?php

namespace App\Modules\Referral\Binding;

use App\Modules\Coop\Ports\CompanyPort;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Referral\Codes\CodeService;
use App\Modules\Referral\Codes\SubjectGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 服务商状态变化的联动（订阅 membership.*，监听器幂等）：
 *   - 主体不再有效（退出中 / 已退出 / 拉黑 / 冻结 / 宽限期过后暂停…）→ 当前码 SUSPENDED，不再签发新票据；恢复有效后用到时自动启用；
 *   - 服务商已退出（没有在服务的身份）或被拉黑 / 清退 → 名下 ACTIVE 归属转「孤儿」（ORPHAN，保留历史），企业回到新客线索池由平台重新分派。
 * 冻结只停码、不转孤儿（冻结可解除）。
 */
class SubjectLinkage
{
    public function __construct(private readonly CodeService $codes) {}

    /** @return array{suspended:int, orphaned:int} */
    public function sync(int $subjectId, bool $exitSignal = false): array
    {
        $out = ['suspended' => 0, 'orphaned' => 0];
        if ($subjectId <= 0) {
            return $out;
        }
        if (! SubjectGate::valid($subjectId)) {
            $out['suspended'] = $this->codes->suspend($subjectId, SubjectGate::blacklisted($subjectId) ? 'blacklisted' : 'subject_invalid');
        }
        if (SubjectGate::blacklisted($subjectId) || ($exitSignal && ! SubjectGate::serving($subjectId))) {
            $out['orphaned'] = $this->orphanAll($subjectId, SubjectGate::blacklisted($subjectId) ? '服务商被清退 / 拉黑' : '服务商已退出');
        }

        return $out;
    }

    public function orphanAll(int $subjectId, string $reason): int
    {
        $n = 0;
        foreach (DB::table('pr_bindings')->where('subject_id', $subjectId)->where('status', 'ACTIVE')->pluck('id') as $id) {
            $changed = DB::table('pr_bindings')->where('id', $id)->where('status', 'ACTIVE')
                ->update(['status' => 'ORPHAN', 'changed_reason' => mb_substr($reason, 0, 500), 'updated_at' => now()]);
            if ($changed === 0) {
                continue;
            }
            $n++;
            $b = DB::table('pr_bindings')->find($id);
            DB::table('pr_binding_changes')->insert([
                'company_id' => $b->company_id, 'binding_id' => $id, 'action' => 'ORPHAN', 'from_subject_id' => $subjectId, 'to_subject_id' => null,
                'reason' => mb_substr($reason, 0, 500), 'source' => 'system', 'status' => 'EXECUTED', 'requested_by' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->backToLeadPool((int) $b->company_id);
        }

        return $n;
    }

    /** 企业回到新客线索池：已有线索（多半是绑定时关掉的）重新打开；没有就新建。线索功能关着时只建 / 开线索不分配 */
    public function backToLeadPool(int $companyId): void
    {
        try {
            $l = DB::table('pd_nc_leads')->where('company_id', $companyId)->first();
            $pref = DB::table('pd_prefs')->where('company_id', $companyId)->first();
            if ($pref && isset($pref->allow_new_lead) && ! $pref->allow_new_lead) {
                return; // 企业关了「允许新客联系」
            }
            $stage = Cfg::get('nc_mode') === 'partner' ? 'partner' : 'platform';
            if ($l !== null) {
                if (in_array($l->status, ['assigned', 'contacted', 'unassigned'], true)) {
                    return;
                }
                DB::table('pd_nc_leads')->where('id', $l->id)->update(['status' => 'unassigned', 'stage' => $stage, 'current_assignment_id' => null,
                    'close_reason' => null, 'stage_started_at' => now(), 'updated_at' => now()]);
                $leadId = (int) $l->id;
            } else {
                try {
                    $c = app(CompanyPort::class)->companies([$companyId])[$companyId] ?? null;
                } catch (Throwable) {
                    $c = null; // 只读库不可用：先用企业号占位，线索照样进池
                }
                $c ??= ['name' => $pref->display_name ?? null];
                DB::table('pd_nc_leads')->insertOrIgnore([
                    'company_id' => $companyId, 'company_name' => mb_substr((string) ($c['name'] ?? ('企业 #'.$companyId)), 0, 128),
                    'region' => $pref->region_code ?? null, 'industry_code' => $pref->industry_code ?? null,
                    'registered_at' => $c['registered_at'] ?? null, 'stage' => $stage, 'status' => 'unassigned',
                    'stage_started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $leadId = (int) DB::table('pd_nc_leads')->where('company_id', $companyId)->value('id');
            }
            if ($leadId > 0 && Cfg::get('nc_enabled')) {
                app(NewLeadService::class)->assign($leadId);
            }
        } catch (Throwable $e) {
            Log::warning('referral.back_to_pool_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }
}
