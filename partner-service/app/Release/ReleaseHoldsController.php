<?php

namespace App\Release;

use Illuminate\Support\Facades\DB;
use Jdy2\Release\HoldsEndpoint;

/** 伙伴：还在的伙伴身份、没办完的清退、没了结的投诉。伙伴身份不管哪种状态都要先正常清退，所以只有三种「已经不是伙伴」的状态放过。 */
class ReleaseHoldsController extends HoldsEndpoint
{
    protected function counts(int $companyId): array
    {
        return ['PARTNER' => DB::table('pt_memberships')->where('company_id', $companyId)->whereNotIn('status', ['EXITED', 'REJECTED', 'WITHDRAWN'])->count()
            + DB::table('pt_exit_settlements')->where('company_id', $companyId)->whereNotIn('status', ['DONE', 'SKIPPED'])->count()];
    }
}
