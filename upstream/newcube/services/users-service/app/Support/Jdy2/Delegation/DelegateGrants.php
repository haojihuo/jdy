<?php

namespace App\Support\Jdy2\Delegation;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Jdy2\GatewayAuthCache;
use App\Support\Jdy2\MeContextCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托授权表的读写，以及「撤销 = 删 token + 让网关丢缓存」。
 *
 * 吊销链路（契约 P5 §7「15 秒内全站失效」）：
 *   1. 授权行置 suspended / revoked —— DelegateTokenPolicy 每次鉴权都查它，从这一刻起 users-service 的 /auth/me 回 401；
 *   2. 删掉对应的委托 token —— 即使有人把授权行改回 active，旧 token 也回不来；
 *   3. 调网关 auth-cache/revoke（按用户）—— 网关 /auth/me 共享缓存（默认 15 秒）立即作废。
 *   第 3 步失败最多等网关缓存自然过期（≤15 秒），所以总时延上限仍是 15 秒。
 */
final class DelegateGrants
{
    public const TABLE = 'jdy2_delegate_grants';

    public const CODES_TABLE = 'jdy2_delegate_enter_codes';

    public const SANDBOX_TABLE = 'jdy2_sandbox_company_marks';

    public const KINDS = ['sandbox', 'production'];

    /** 当前仍然有效的授权；拿不到就是 null（调用方一律按「不放行」处理） */
    public static function activeGrant(int $userId, int $delegationId, int $companyId, ?string $kind = null): ?object
    {
        if ($userId <= 0 || $delegationId <= 0 || $companyId <= 0) {
            return null;
        }
        $now = Carbon::now();
        $q = DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('delegation_id', $delegationId)
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->whereNull('revoked_at');
        if ($kind !== null) {
            $q->where('target_kind', $kind);
        }
        $row = $q->first();
        if ($row === null) {
            return null;
        }
        if ($row->expires_at === null || Carbon::parse($row->expires_at)->lte($now)) {
            // 授权必须带到期时间：没有到期时间的行视为坏数据，不放行
            return null;
        }
        if ($row->not_before !== null && Carbon::parse($row->not_before)->gt($now)) {
            return null;
        }

        return $row;
    }

    /** 按 (user, delegation, kind) 找有效授权（换取码预登记时用，那时还不知道 token 的企业） */
    public static function activeGrantByKind(int $userId, int $delegationId, string $kind): ?object
    {
        $row = DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('delegation_id', $delegationId)
            ->where('target_kind', $kind)
            ->first();
        if ($row === null) {
            return null;
        }

        return self::activeGrant($userId, $delegationId, (int) $row->company_id, $kind);
    }

    /**
     * 整组替换 (delegation_id, target_kind) 的授权。
     *
     * @param  array{delegation_id:int, delegation_no:string, company_id:int, target_kind:string, status:string, expires_at:string,
     *               partner_subject_id:int, partner_name:string, scope_version:int, items:list<array{user_id:int, role:string}>}  $data
     * @return array{active: list<int>, revoked: list<int>, tokens_revoked: int}
     */
    public static function upsert(array $data): array
    {
        $delegationId = (int) $data['delegation_id'];
        $kind = (string) $data['target_kind'];
        $companyId = (int) $data['company_id'];
        $status = (string) $data['status'];
        $now = Carbon::now();
        $expiresAt = Carbon::parse((string) $data['expires_at']);

        $wanted = [];
        foreach ($data['items'] as $item) {
            $uid = (int) $item['user_id'];
            if ($uid > 0) {
                $wanted[$uid] = (string) ($item['role'] ?? '');
            }
        }

        $kill = []; // user_id => company_id：需要删 token 的人
        DB::transaction(function () use ($data, $delegationId, $kind, $companyId, $status, $now, $expiresAt, $wanted, &$kill): void {
            $existing = DB::table(self::TABLE)
                ->where('delegation_id', $delegationId)
                ->where('target_kind', $kind)
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn ($r) => (int) $r->user_id);

            foreach ($wanted as $uid => $role) {
                $old = $existing->get($uid);
                $row = [
                    'company_id' => $companyId,
                    'delegation_no' => (string) ($data['delegation_no'] ?? ''),
                    'role' => $role,
                    'status' => $status,
                    'partner_subject_id' => (int) ($data['partner_subject_id'] ?? 0),
                    'partner_name' => mb_substr((string) ($data['partner_name'] ?? ''), 0, 128),
                    'scope_version' => (int) ($data['scope_version'] ?? 0),
                    'not_before' => isset($data['not_before']) ? Carbon::parse((string) $data['not_before']) : null,
                    'expires_at' => $expiresAt,
                    'revoked_at' => null,
                    'revoke_reason' => null,
                    'updated_at' => $now,
                ];
                if ($old === null) {
                    DB::table(self::TABLE)->insert($row + [
                        'user_id' => $uid, 'delegation_id' => $delegationId, 'target_kind' => $kind, 'created_at' => $now,
                    ]);
                } else {
                    DB::table(self::TABLE)->where('id', $old->id)->update($row);
                    // 目标企业变了（不该发生）：旧企业上的 token 一律作废，不能带着新授权继续用
                    if ((int) $old->company_id !== $companyId) {
                        $kill[$uid][] = (int) $old->company_id;
                    }
                    // 角色降级、范围变了也让人重新进入，网关拿到的上下文就一定是新的
                    if ((string) $old->role !== $role || (int) $old->scope_version !== (int) ($data['scope_version'] ?? 0)) {
                        $kill[$uid][] = $companyId;
                    }
                }
                if ($status !== 'active') {
                    $kill[$uid][] = $companyId;
                }
            }

            foreach ($existing as $uid => $old) {
                if (isset($wanted[$uid])) {
                    continue;
                }
                if ((string) $old->status !== 'revoked') {
                    DB::table(self::TABLE)->where('id', $old->id)->update([
                        'status' => 'revoked', 'revoked_at' => $now, 'revoke_reason' => 'unassigned', 'updated_at' => $now,
                    ]);
                }
                $kill[(int) $uid][] = (int) $old->company_id;
            }
        });

        $tokens = 0;
        foreach ($kill as $uid => $companies) {
            foreach (array_unique($companies) as $cid) {
                $tokens += self::deleteTokens((int) $uid, $delegationId, (int) $cid);
            }
            GatewayAuthCache::revokeUser((int) $uid);
        }

        $revoked = array_values(array_map('intval', array_diff(array_keys($kill), array_keys($wanted))));

        return [
            'active' => $status === 'active' ? array_keys($wanted) : [],
            'revoked' => $revoked,
            'tokens_revoked' => $tokens,
        ];
    }

    /**
     * @return array{revoked: list<int>, tokens_revoked: int}
     */
    public static function revoke(int $delegationId, ?int $userId, ?string $kind, string $reason): array
    {
        $now = Carbon::now();
        $q = DB::table(self::TABLE)->where('delegation_id', $delegationId);
        if ($userId !== null && $userId > 0) {
            $q->where('user_id', $userId);
        }
        if ($kind !== null && $kind !== '') {
            $q->where('target_kind', $kind);
        }
        $rows = $q->get();

        DB::table(self::TABLE)->whereIn('id', $rows->pluck('id')->all())->update([
            'status' => 'revoked', 'revoked_at' => $now, 'revoke_reason' => mb_substr($reason, 0, 64), 'updated_at' => $now,
        ]);
        // 还没用掉的换取码一起作废
        DB::table(self::CODES_TABLE)->where('delegation_id', $delegationId)
            ->when($userId !== null && $userId > 0, static fn ($qq) => $qq->where('user_id', $userId))
            ->whereNull('used_at')
            ->update(['used_at' => $now, 'updated_at' => $now]);

        $tokens = 0;
        $users = [];
        foreach ($rows as $row) {
            $tokens += self::deleteTokens((int) $row->user_id, $delegationId, (int) $row->company_id);
            $users[(int) $row->user_id] = true;
            MeContextCache::forgetProfile((int) $row->company_id, (int) $row->user_id);
        }
        foreach (array_keys($users) as $uid) {
            GatewayAuthCache::revokeUser($uid);
        }

        Log::info('jdy2.delegation.grants_revoked', [
            'delegation_id' => $delegationId, 'user_id' => $userId, 'kind' => $kind, 'reason' => $reason, 'tokens' => $tokens,
        ]);

        return ['revoked' => array_keys($users), 'tokens_revoked' => $tokens];
    }

    /**
     * 删掉某人某张委托单的委托 token（只删委托 token：按能力串精确匹配，带引号避免 5 匹配到 51）。
     * 伙伴本人的普通 token 能力是 ["*"]，永远匹配不到这里。
     */
    public static function deleteTokens(int $userId, int $delegationId, ?int $companyId = null, ?int $exceptTokenId = null): int
    {
        $q = PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $userId)
            ->where('abilities', 'like', '%"'.DelegateTokenPolicy::ABILITY_PREFIX.$delegationId.'"%');
        if ($companyId !== null && $companyId > 0) {
            $q->where('company_id', $companyId);
        }
        if ($exceptTokenId !== null) {
            $q->where('id', '!=', $exceptTokenId);
        }

        return (int) $q->delete();
    }

    public static function isSandboxCompany(int $companyId): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        if (DB::table(self::SANDBOX_TABLE)->where('company_id', $companyId)->exists()) {
            return true;
        }

        // G 包还没来得及标记时的兜底：已经有沙箱授权指向它，那它就是沙箱
        return DB::table(self::TABLE)->where('company_id', $companyId)->where('target_kind', 'sandbox')->exists();
    }
}
