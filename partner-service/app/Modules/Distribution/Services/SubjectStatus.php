<?php

namespace App\Modules\Distribution\Services;

use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\Rules;
use Illuminate\Support\Facades\DB;

/**
 * 分销人现在是否「正常」（billing 计提分销佣金前问）：主体存在、没被拉黑、至少有一个没终结的身份（没退出）。
 * 平台临时冻结（PLATFORM_FROZEN）不影响已成交订单的佣金计提（钱在月结双审时还能卡）；被除名（EXPELLED）或拉黑不再计提。
 */
final class SubjectStatus
{
    public function __construct(private readonly PartnerDirectory $directory) {}

    /** @return array{subject_id:int, partner_company_id:?int, active:bool, reason:?string} */
    public function of(int $subjectId): array
    {
        $s = DB::table('pt_subjects')->where('id', $subjectId)->first();
        $out = ['subject_id' => $subjectId, 'partner_company_id' => $s !== null && $s->company_id !== null ? (int) $s->company_id : null, 'active' => false, 'reason' => null];
        if ($s === null) {
            return ['reason' => 'subject_missing'] + $out;
        }
        if ($s->status === 'BLACKLISTED') {
            return ['reason' => 'blacklisted'] + $out;
        }
        $live = array_values(array_filter($this->directory->memberships($subjectId), static fn (array $m) => ! Rules::isTerminal((string) $m['status'])));
        if ($live === []) {
            return ['reason' => 'no_membership'] + $out;
        }
        $expelled = array_filter($live, static fn (array $m) => in_array('EXPELLED', (array) ($m['flags'] ?? []), true));
        if (count($expelled) === count($live)) {
            return ['reason' => 'expelled'] + $out;
        }

        return ['active' => true] + $out;
    }
}
