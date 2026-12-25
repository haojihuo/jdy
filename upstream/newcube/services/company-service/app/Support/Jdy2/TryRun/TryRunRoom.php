<?php

namespace App\Support\Jdy2\TryRun;

use App\Support\Jdy2\Sandbox\SandboxCompanies;
use Illuminate\Support\Facades\DB;

/**
 * 「这家企业就是这一次试用的试用间」。只有这里能造出来，造不出来就什么都做不了。
 * 每次都现查登记表，不走缓存。查询出错直接往外抛，不当成「可以」。
 */
final class TryRunRoom
{
    public const DELEGATION_BASE = 8800000000;

    public const RUN_MAX = 499000;

    public const USER_BASE = 1980000000;

    public const PER_RUN = 20;

    private function __construct(public readonly int $companyId, public readonly int $runId) {}

    public static function ready(int $companyId, int $delegationId): self
    {
        $run = $delegationId - self::DELEGATION_BASE;
        if ($run < 1 || $run >= self::RUN_MAX) {
            throw new TryRunRefused('TRYRUN_NOT_A_ROOM', '委托号不在试用的号段里');
        }
        $row = DB::table(SandboxCompanies::TABLE)->where('company_id', $companyId)->first();
        if ($row === null || (int) $row->delegation_id !== $delegationId || ! SandboxCompanies::matches($companyId, $delegationId)) {
            throw new TryRunRefused('TRYRUN_NOT_A_ROOM', '这家企业不是这一次的试用间');
        }
        if ($row->status !== 'ready' || $row->destroyed_at !== null) {
            throw new TryRunRefused('TRYRUN_ROOM_NOT_READY', '试用间没建好，或者正在拆');
        }

        return new self($companyId, $run);
    }

    /** 本次试用自己的测试员工编号。序号 0 是搭建员，不算 */
    public function owns(int $userId): bool
    {
        $seq = $userId - self::USER_BASE - $this->runId * self::PER_RUN;

        return $seq >= 1 && $seq < self::PER_RUN;
    }

    /** 成员表、部门表里用的编号，和真实编号、测试员工编号都不重叠 */
    public function iamId(int $userId): int
    {
        return $userId - 10000000;
    }

    public function deptId(int $seq): int
    {
        return 1960000000 + $this->runId * self::PER_RUN + $seq;
    }
}
