<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Support\Bus;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 服务商推广（PR 包，product/18 §2.2、19 D4）：扫码注册的新企业绑定到服务商后，自动建立一条「已接受」的合作（origin = 'referral'），
 * 在服务商「我的客户」里出现。照 MarketCooperations 写，不改 Market 的逻辑：
 *   - 复用 CoopService 的企业锁与事件日志；同一「企业 × 伙伴」只有一条非终态合作（active_key）；
 *   - 已有生效合作直接复用；还在答复中的（草稿 / 待答复 / 待补充）直接置为生效；冻结 / 争议中的不动，返回冲突。
 * 企业可以按现有流程「结束合作」；推荐归属（pr_bindings）另存，只有平台双审能改。
 */
final class ReferralCooperations
{
    public function __construct(private readonly CoopService $coop) {}

    /** @return array{cooperation_id: int, created: bool} */
    public function ensure(int $companyId, int $subjectId, ?int $membershipId, string $ref, ?int $companyUserId = null): array
    {
        if ($companyId <= 0 || $subjectId <= 0) {
            throw PartnerException::validation(['subject_id' => ['企业或服务商不对']]);
        }
        $subjectCompany = (int) DB::table('pt_subjects')->where('id', $subjectId)->value('company_id');
        if ($subjectCompany === $companyId) {
            throw PartnerException::validation(['subject_id' => ['服务商就是企业自己，不建合作']]);
        }

        return DB::transaction(function () use ($companyId, $subjectId, $membershipId, $ref, $companyUserId) {
            $this->coop->lockCompany($companyId);
            $key = $companyId.':'.$subjectId;
            $c = DB::table('pd_cooperations')->where('active_key', $key)->lockForUpdate()->first();
            $role = $membershipId ? DB::table('pt_memberships')->where('id', $membershipId)->value('role_type_code') : null;
            if ($c !== null) {
                if ($c->status === 'accepted') {
                    return ['cooperation_id' => (int) $c->id, 'created' => false];
                }
                if (in_array($c->status, ['frozen', 'disputed'], true)) {
                    throw PartnerException::stateConflict((string) $c->status, ['accepted'], '与该服务商的合作处于冻结 / 争议中，平台处理后再开始服务');
                }
                DB::table('pd_cooperations')->where('id', $c->id)->update(['status' => 'accepted', 'accepted_at' => now(), 'expire_at' => null, 'sla_due_at' => null,
                    'membership_id' => $c->membership_id ?? $membershipId, 'role_code' => $c->role_code ?? $role, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
                $this->coop->log((int) $c->id, 'referral_accepted', (string) $c->status, 'accepted', 'system', null, ['ref' => $ref]);
                $this->established((int) $c->id, $subjectId, $c->role_code ?? $role, $companyId, $ref);

                return ['cooperation_id' => (int) $c->id, 'created' => false];
            }
            $id = (int) DB::table('pd_cooperations')->insertGetId(['company_id' => $companyId, 'subject_id' => $subjectId, 'membership_id' => $membershipId, 'role_code' => $role,
                'origin' => 'referral', 'initiator_side' => 'company', 'status' => 'accepted', 'active_key' => $key, 'accepted_at' => now(), 'responded_at' => now(),
                'created_by' => 0, 'company_user_id' => $companyUserId, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $this->coop->log($id, 'referral_created', null, 'accepted', 'system', null, ['ref' => $ref]);
            $this->established($id, $subjectId, $role, $companyId, $ref);

            return ['cooperation_id' => $id, 'created' => true];
        });
    }

    private function established(int $id, int $subjectId, ?string $role, int $companyId, string $ref): void
    {
        Bus::emit('coop.established', 'coop.established:'.$id, $subjectId, $role, $companyId, 'cooperation', $id, [
            'coop_id' => $id, 'start_at' => now()->toIso8601String(), 'initiator' => 'ENTERPRISE', 'origin' => 'referral', 'reason' => 'referral:'.$ref,
        ]);
        Bus::emit('coop.accepted', 'coop.accepted:'.$id, $subjectId, $role, $companyId, 'cooperation', $id, ['origin' => 'referral']);
    }
}
