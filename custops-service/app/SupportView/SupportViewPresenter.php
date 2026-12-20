<?php

namespace App\SupportView;

use Carbon\CarbonImmutable;

/**
 * Y3 代查看的对外形状。任何形状里都不出现 token / 进入码 / 它们的哈希。
 *   - 企业端看到的平台员工只显示「平台客服 张*」（07 §2.5「客户可见」口径），不给员工 ID、IP；
 *   - 平台端的申请单是 X4 ReviewChange 同形（product/admin-handoff/X4-双审组件.md §1.1）。
 */
final class SupportViewPresenter
{
    public const END_REASONS = [
        'exit' => '员工主动结束',
        'ended_by_staff' => '平台结束',
        'revoked_by_customer' => '客户撤销授权',
        'replaced' => '员工开启了新的代查看',
        'expired' => '到期',
    ];

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $v)->toIso8601String();
    }

    /** 「平台客服 张*」 */
    public static function maskStaff(?string $name): string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return '平台客服';
        }

        return '平台客服 '.mb_substr($name, 0, 1).'*';
    }

    /** @param array<string, mixed> $g */
    public function grant(array $g, CarbonImmutable $now): array
    {
        $expires = CarbonImmutable::parse((string) $g['expires_at']);
        $effective = $g['status'] === 'revoked' ? 'revoked' : ($expires->greaterThan($now) ? 'active' : 'expired');

        return [
            'id' => (int) $g['id'],
            'grant_no' => (string) $g['grant_no'],
            'company_id' => (int) $g['company_id'],
            'granted_by' => (int) $g['granted_by'],
            'granted_by_name' => $g['granted_by_name'],
            'scope' => (string) $g['scope'],
            'minutes' => (int) $g['minutes'],
            'ticket_no' => $g['ticket_no'],
            'note' => $g['note'],
            'status' => (string) $g['status'],
            'effective_status' => $effective,
            'created_at' => self::iso($g['created_at'] ?? null),
            'expires_at' => self::iso($g['expires_at']),
            'remaining_seconds' => $effective === 'active' ? max(0, $expires->getTimestamp() - $now->getTimestamp()) : 0,
            'revoked_at' => self::iso($g['revoked_at'] ?? null),
            'revoke_reason' => $g['revoke_reason'] ?? null,
        ];
    }

    /** @param array<string, mixed> $s */
    public function sessionForTenant(array $s, CarbonImmutable $now): array
    {
        return [
            'id' => (int) $s['id'],
            'session_no' => (string) $s['session_no'],
            'staff_display' => self::maskStaff($s['staff_name'] ?? null),
            'issued_at' => self::iso($s['issued_at']),
            'expires_at' => self::iso($s['expires_at']),
            'ended_at' => self::iso($s['ended_at'] ?? null),
            'end_reason' => $s['end_reason'] ?? null,
            'end_reason_text' => self::END_REASONS[$s['end_reason'] ?? ''] ?? null,
            'live' => $this->live($s, $now),
        ];
    }

    /** @param array<string, mixed> $r */
    public function requestForTenant(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'request_no' => (string) $r['request_no'],
            'staff_display' => self::maskStaff($r['requested_by_name'] ?? null),
            'reason' => (string) $r['reason'],
            'minutes' => (int) $r['minutes'],
            'status' => (string) $r['status'],
            'requested_at' => self::iso($r['requested_at']),
            'reviewed_at' => self::iso($r['reviewed_at'] ?? null),
        ];
    }

    /** @param array<string, mixed> $s */
    public function sessionForPlatform(array $s, CarbonImmutable $now): array
    {
        $expires = CarbonImmutable::parse((string) $s['expires_at']);
        $live = $this->live($s, $now);

        return [
            'session_id' => (int) $s['id'],
            'session_no' => (string) $s['session_no'],
            'request_id' => (int) $s['request_id'],
            'grant_id' => (int) $s['grant_id'],
            'company_id' => (int) $s['company_id'],
            'staff_user_id' => (int) $s['staff_user_id'],
            'staff_name' => $s['staff_name'] ?? null,
            'acting_user_id' => (int) $s['acting_user_id'],
            'issued_at' => self::iso($s['issued_at']),
            'expires_at' => self::iso($s['expires_at']),
            'remaining_seconds' => $live ? max(0, $expires->getTimestamp() - $now->getTimestamp()) : 0,
            'ended_at' => self::iso($s['ended_at'] ?? null),
            'end_reason' => $s['end_reason'] ?? null,
            'live' => $live,
        ];
    }

    /**
     * 申请单 → X4 ReviewChange。
     *
     * @param  array<string, mixed>  $r
     */
    public function change(array $r, ?object $grant, ?object $session, int $me, CarbonImmutable $now): array
    {
        $mine = (int) $r['requested_by'] === $me;
        $pending = $r['status'] === 'pending';
        $grantRow = $grant !== null ? $this->grant((array) $grant, $now) : null;
        $sessionRow = $session !== null ? $this->sessionForPlatform((array) $session, $now) : null;
        $canEnter = $mine && $r['status'] === 'approved' && ($grantRow['effective_status'] ?? '') === 'active'
            && ($sessionRow === null || $sessionRow['live']);

        return [
            'id' => (int) $r['id'],
            'status' => (string) $r['status'],
            'title' => '代查看企业 '.(int) $r['company_id'].'（只读，'.(int) $r['minutes'].' 分钟）',
            'summary' => '客户授权 '.($grantRow['grant_no'] ?? '#'.(int) $r['grant_id']).'，到期 '.($grantRow['expires_at'] ?? '—'),
            'effect' => '通过后申请人可在授权有效期内进入该企业控台只读查看（不能写、不能导出、不能下载附件原件），每个请求都记审计，客户可在授权页看到。',
            'subject' => ['type' => 'company', 'id' => (string) (int) $r['company_id'], 'label' => '企业 '.(int) $r['company_id']],
            'note' => (string) $r['reason'],
            'requested_by' => (int) $r['requested_by'],
            'requested_by_name' => $r['requested_by_name'],
            'requested_at' => self::iso($r['requested_at']),
            'requested_by_me' => $mine,
            'reviewed_by' => isset($r['reviewed_by']) ? (int) $r['reviewed_by'] : null,
            'reviewed_by_name' => $r['reviewed_by_name'] ?? null,
            'reviewed_at' => self::iso($r['reviewed_at'] ?? null),
            'review_note' => $r['review_note'] ?? null,
            'diff' => $pending ? [
                ['key' => 'company_id', 'label' => '企业', 'kind' => 'value', 'before' => null, 'after' => (int) $r['company_id']],
                ['key' => 'minutes', 'label' => '时长（分钟）', 'kind' => 'value', 'before' => null, 'after' => (int) $r['minutes']],
                ['key' => 'scope', 'label' => '范围', 'kind' => 'value', 'before' => null, 'after' => '只读'],
            ] : [],
            'actions' => ['approve' => $pending && ! $mine, 'reject' => $pending && ! $mine, 'withdraw' => $pending && $mine],
            'meta' => [
                'request_no' => (string) $r['request_no'],
                'company_id' => (int) $r['company_id'],
                'grant' => $grantRow,
                'session' => $sessionRow,
                'can_enter' => $canEnter,
            ],
        ];
    }

    /** @param array<string, mixed> $s */
    private function live(array $s, CarbonImmutable $now): bool
    {
        return ($s['ended_at'] ?? null) === null && CarbonImmutable::parse((string) $s['expires_at'])->greaterThan($now);
    }
}
