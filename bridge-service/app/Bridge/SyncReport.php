<?php

namespace App\Bridge;

/**
 * 一次 events 处理的结果：回填给普惠智巡的 externalIds（staffId → 津点云 user_id）、部门映射、失败项与告警。
 * 失败项里手机号一律脱敏。
 */
final class SyncReport
{
    /** @var array<string, int> staffId → jdy user_id */
    public array $externalIds = [];

    /** @var array<string, int> yh dept id → jdy dept id */
    public array $deptIds = [];

    /** @var list<array{staffId?: string, deptId?: string, phone?: string, reason: string, code?: string}> */
    public array $failed = [];

    /** @var list<string> */
    public array $warnings = [];

    /** 契约 v1.2 §4.5：本次生效的席位上限（TENANT_PLAN.seats；null = 不限）与校验时的在册人数 */
    public ?int $seats = null;

    public ?int $seatsUsed = null;

    /** @var array<string, int> */
    public array $stats = [
        'members_created' => 0, 'members_updated' => 0, 'members_removed' => 0, 'members_frozen' => 0,
        'members_skipped' => 0, 'members_unchanged' => 0,
        'depts_created' => 0, 'depts_updated' => 0, 'depts_deleted' => 0, 'depts_orphaned' => 0, 'depts_unchanged' => 0,
    ];

    public function bump(string $key, int $n = 1): void
    {
        $this->stats[$key] = ($this->stats[$key] ?? 0) + $n;
    }

    public function failMember(string $staffId, ?string $phone, string $reason, ?string $code = null): void
    {
        $row = ['staffId' => $staffId, 'phone' => Phone::mask($phone), 'reason' => $reason];
        if ($code !== null) {
            $row['code'] = $code;
        }
        $this->failed[] = $row;
    }

    public function failDept(string $deptId, string $reason, ?string $code = null): void
    {
        $row = ['deptId' => $deptId, 'reason' => $reason];
        if ($code !== null) {
            $row['code'] = $code;
        }
        $this->failed[] = $row;
    }

    public function warn(string $msg): void
    {
        $this->warnings[] = $msg;
    }

    public function merge(self $other): void
    {
        $this->externalIds += $other->externalIds;
        $this->deptIds += $other->deptIds;
        $this->failed = array_merge($this->failed, $other->failed);
        $this->warnings = array_merge($this->warnings, $other->warnings);
        foreach ($other->stats as $k => $v) {
            $this->stats[$k] = ($this->stats[$k] ?? 0) + $v;
        }
    }

    public function ok(): bool
    {
        return $this->failed === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        // externalIds 用对象形式（空时也要是 {} 而不是 []）
        $out = [
            'externalIds' => (object) $this->externalIds,
            'deptIds' => (object) $this->deptIds,
            'stats' => array_filter($this->stats, static fn (int $v): bool => $v > 0),
            'warnings' => $this->warnings,
            'failed' => $this->failed,
        ];
        if ($this->seats !== null) {
            $out['seats'] = $this->seats;
            $out['seatsUsed'] = $this->seatsUsed;
        }

        return $out;
    }
}
