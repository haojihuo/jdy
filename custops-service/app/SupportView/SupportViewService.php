<?php

namespace App\SupportView;

use App\Support\CustopsException;
use App\Support\StaffReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Y3 只读代查看的业务核心（契约 product/24 Y3 / F2 / F4 / F7；A2 §3.4 C8；07 §2.7）。
 *
 * 三段：
 *   1. 授权（企业超管）：createGrant / revokeGrant / tenantOverview。时长 15–240 分钟、范围只读、同一企业同时只有一张生效授权；
 *      撤销 = 授权作废 + 进行中的会话立即结束 + 未用的申请作废。
 *   2. 申请（平台员工）：submit（要 2FA）→ 另一位员工 approve（要 2FA，不能复核自己的）/ reject（要原因）/ 本人 withdraw。
 *   3. 会话：enter（申请人本人、要 2FA）→ 一次性进入码（60 秒、只存 sha256）→ exchange 换只读 token（只存 sha256）；
 *      reenter（刷新恢复：再发进入码，换取时轮换 token，旧 token 立即失效）；end / exit；introspect（网关逐请求校验）。
 *      同一员工同时只有一个进行中的会话（进新的会把旧的结束，end_reason=replaced）；一张申请只签一个会话。
 *      会话到期 = min(进入时刻 + 申请时长, 授权到期)；授权被撤销 / 到期，会话随之失效。
 * 平台企业（custops.platform_company_ids）不能被授权、也不能被代查看。
 */
final class SupportViewService
{
    public const TOKEN_PREFIX = 'jdy2sv_';

    public function __construct(private readonly SupportViewPresenter $present)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('custops_support.enabled', false);
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }

    private static function fmt(CarbonImmutable $t): string
    {
        return $t->format('Y-m-d H:i:s');
    }

    private static function isPlatformCompany(int $companyId): bool
    {
        return in_array($companyId, (array) config('custops.platform_company_ids', [1]), true);
    }

    // ------------------------------------------------------------------ 授权（企业端）

    /** @return array<string, mixed> */
    public function createGrant(int $companyId, int $userId, ?string $userName, int $minutes, ?string $ticketNo, ?string $note): array
    {
        if (self::isPlatformCompany($companyId)) {
            throw new CustopsException('SUPPORT_PLATFORM_COMPANY', '平台企业不能授权代查看', 403);
        }
        $min = (int) config('custops_support.grant_min_minutes', 15);
        $max = min(240, (int) config('custops_support.grant_max_minutes', 240));
        if ($minutes < $min || $minutes > $max) {
            throw new CustopsException('SUPPORT_GRANT_MINUTES_INVALID', "授权时长只能在 {$min}–{$max} 分钟之间", 422);
        }
        $now = self::now();

        return DB::transaction(function () use ($companyId, $userId, $userName, $minutes, $ticketNo, $note, $now): array {
            $active = DB::table('cs_support_grants')->where('company_id', $companyId)->where('status', 'active')
                ->where('expires_at', '>', self::fmt($now))->lockForUpdate()->first();
            if ($active !== null) {
                throw new CustopsException('SUPPORT_GRANT_ACTIVE', '已有一张生效中的授权，请先撤销再重新授权', 409);
            }
            $id = (int) DB::table('cs_support_grants')->insertGetId([
                'grant_no' => 'SG'.$now->format('ymdHis').strtoupper(Str::random(6)),
                'company_id' => $companyId,
                'granted_by' => $userId,
                'granted_by_name' => self::clip($userName, 64),
                'scope' => 'readonly',
                'minutes' => $minutes,
                'ticket_no' => self::clip($ticketNo, 64),
                'note' => self::clip($note, 200),
                'status' => 'active',
                'expires_at' => self::fmt($now->addMinutes($minutes)),
                'created_at' => self::fmt($now),
                'updated_at' => self::fmt($now),
            ]);

            return $this->present->grant((array) DB::table('cs_support_grants')->find($id), $now);
        });
    }

    /**
     * @return array{grant: array<string, mixed>, ended_sessions: list<int>}
     */
    public function revokeGrant(int $companyId, int $userId, int $grantId, ?string $reason): array
    {
        $now = self::now();

        return DB::transaction(function () use ($companyId, $userId, $grantId, $reason, $now): array {
            $g = DB::table('cs_support_grants')->where('id', $grantId)->lockForUpdate()->first();
            if ($g === null || (int) $g->company_id !== $companyId) {
                throw new CustopsException('SUPPORT_GRANT_NOT_FOUND', '没有这张授权', 404);
            }
            if ($g->status !== 'active') {
                throw new CustopsException('SUPPORT_GRANT_NOT_ACTIVE', '这张授权已撤销', 409);
            }
            DB::table('cs_support_grants')->where('id', $grantId)->update([
                'status' => 'revoked', 'revoked_at' => self::fmt($now), 'revoked_by' => $userId,
                'revoke_reason' => self::clip($reason, 200), 'updated_at' => self::fmt($now),
            ]);
            $ended = $this->endWhere(DB::table('cs_support_sessions')->where('grant_id', $grantId), 'revoked_by_customer', $now);
            DB::table('cs_support_requests')->where('grant_id', $grantId)->whereIn('status', ['pending', 'approved'])
                ->update(['status' => 'cancelled', 'updated_at' => self::fmt($now)]);

            return ['grant' => $this->present->grant((array) DB::table('cs_support_grants')->find($grantId), $now), 'ended_sessions' => $ended];
        });
    }

    /** 企业授权页：生效授权 + 最近授权（各带申请与会话；员工只显示「平台客服 张*」） */
    public function tenantOverview(int $companyId, int $limit = 20): array
    {
        $now = self::now();
        $grants = DB::table('cs_support_grants')->where('company_id', $companyId)->orderByDesc('id')->limit(max(1, min(50, $limit)))->get();
        $ids = $grants->pluck('id')->all();
        $sessions = $ids === [] ? collect() : DB::table('cs_support_sessions')->whereIn('grant_id', $ids)->orderByDesc('id')->get()->groupBy('grant_id');
        $requests = $ids === [] ? collect() : DB::table('cs_support_requests')->whereIn('grant_id', $ids)->orderByDesc('id')->get()->groupBy('grant_id');
        $items = [];
        $active = null;
        foreach ($grants as $g) {
            $row = $this->present->grant((array) $g, $now);
            $row['sessions'] = array_map(fn ($s) => $this->present->sessionForTenant((array) $s, $now), ($sessions[$g->id] ?? collect())->all());
            $row['requests'] = array_map(fn ($r) => $this->present->requestForTenant((array) $r), ($requests[$g->id] ?? collect())->all());
            if ($active === null && $row['effective_status'] === 'active') {
                $active = $row;
            }
            $items[] = $row;
        }

        return [
            'active' => $active,
            'items' => $items,
            'limits' => [
                'min_minutes' => (int) config('custops_support.grant_min_minutes', 15),
                'max_minutes' => min(240, (int) config('custops_support.grant_max_minutes', 240)),
            ],
        ];
    }

    // ------------------------------------------------------------------ 申请（平台端，X4 同形）

    /** 某企业当前生效的授权（平台员工发起前选） */
    public function grantsForCompany(int $companyId): array
    {
        $now = self::now();
        $rows = DB::table('cs_support_grants')->where('company_id', $companyId)->orderByDesc('id')->limit(10)->get();

        return array_map(fn ($g) => $this->present->grant((array) $g, $now), $rows->all());
    }

    public function submit(int $staffId, ?string $staffName, int $companyId, int $grantId, string $reason, int $minutes, ?int $opsStaffId = null): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 4 || mb_strlen($reason) > 500) {
            throw new CustopsException('REASON_REQUIRED', '请写明代查看原因（4–500 字）', 422);
        }
        $max = min(240, (int) config('custops_support.session_max_minutes', 120));
        if ($minutes < 15 || $minutes > $max) {
            throw new CustopsException('SUPPORT_MINUTES_INVALID', "代查看时长只能在 15–{$max} 分钟之间", 422);
        }
        if (self::isPlatformCompany($companyId)) {
            throw new CustopsException('SUPPORT_PLATFORM_COMPANY', '平台企业不能被代查看', 403);
        }
        StaffReview::assertRequester($staffId);
        $now = self::now();

        return DB::transaction(function () use ($staffId, $staffName, $companyId, $grantId, $reason, $minutes, $now, $opsStaffId): array {
            $g = DB::table('cs_support_grants')->where('id', $grantId)->lockForUpdate()->first();
            if ($g === null || (int) $g->company_id !== $companyId) {
                throw new CustopsException('SUPPORT_GRANT_NOT_FOUND', '该企业没有这张授权', 404);
            }
            if (! $this->grantLive($g, $now)) {
                throw new CustopsException('SUPPORT_GRANT_INACTIVE', '客户授权已撤销或已到期，请联系客户重新授权', 409);
            }
            $pending = DB::table('cs_support_requests')->where('grant_id', $grantId)->where('status', 'pending')->exists();
            if ($pending) {
                throw new CustopsException('CHANGE_PENDING', '这张授权已有一张待复核的代查看申请', 409);
            }
            $id = (int) DB::table('cs_support_requests')->insertGetId([
                'request_no' => 'SR'.$now->format('ymdHis').strtoupper(Str::random(6)),
                'company_id' => $companyId,
                'grant_id' => $grantId,
                'requested_by' => $staffId,
                'requested_by_staff_id' => $opsStaffId !== null && $opsStaffId > 0 ? $opsStaffId : null,
                'requested_by_name' => self::clip($staffName, 64),
                'reason' => $reason,
                'minutes' => $minutes,
                'status' => 'pending',
                'requested_at' => self::fmt($now),
                'requested_2fa_at' => self::fmt($now),
                'created_at' => self::fmt($now),
                'updated_at' => self::fmt($now),
            ]);

            return $this->change($id, $staffId);
        });
    }

    /** @return array{items: list<array<string, mixed>>, pending_count: int} */
    public function listChanges(int $me, string $status, int $limit, ?int $companyId = null): array
    {
        $q = DB::table('cs_support_requests')->orderByDesc('id')->limit(max(1, min(200, $limit)));
        if ($status === 'pending') {
            $q->where('status', 'pending');
        } elseif ($status === 'history') {
            $q->where('status', '!=', 'pending');
        }
        if ($companyId !== null && $companyId > 0) {
            $q->where('company_id', $companyId);
        }
        $rows = $q->get();
        $grants = DB::table('cs_support_grants')->whereIn('id', $rows->pluck('grant_id')->unique()->all())->get()->keyBy('id');
        $sessions = DB::table('cs_support_sessions')->whereIn('request_id', $rows->pluck('id')->all())->get()->keyBy('request_id');
        $now = self::now();
        $items = [];
        foreach ($rows as $r) {
            $items[] = $this->present->change((array) $r, $grants[$r->grant_id] ?? null, $sessions[$r->id] ?? null, $me, $now);
        }
        $pq = DB::table('cs_support_requests')->where('status', 'pending');
        if ($companyId !== null && $companyId > 0) {
            $pq->where('company_id', $companyId);
        }

        return ['items' => $items, 'pending_count' => $pq->count()];
    }

    public function approve(int $id, int $me, ?string $meName, ?string $note, ?int $opsStaffId = null): array
    {
        $now = self::now();

        return DB::transaction(function () use ($id, $me, $meName, $note, $now, $opsStaffId): array {
            $r = $this->lockRequest($id);
            if ($r->status !== 'pending') {
                throw new CustopsException('CHANGE_NOT_PENDING', '这张申请已处理过', 409);
            }
            if (self::sameStaff($r, $me, $opsStaffId)) {
                throw new CustopsException('TWO_PERSON_REQUIRED', '不能复核自己提交的代查看申请，请另一位平台员工复核', 403);
            }
            StaffReview::assertPair((int) $r->requested_by, $me);
            $g = DB::table('cs_support_grants')->where('id', $r->grant_id)->first();
            if ($g === null || ! $this->grantLive($g, $now)) {
                DB::table('cs_support_requests')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => self::fmt($now)]);
                throw new CustopsException('SUPPORT_GRANT_INACTIVE', '客户授权已撤销或已到期，申请已作废', 409);
            }
            DB::table('cs_support_requests')->where('id', $id)->update([
                'status' => 'approved', 'reviewed_by' => $me, 'reviewed_by_staff_id' => $opsStaffId !== null && $opsStaffId > 0 ? $opsStaffId : null,
                'reviewed_by_name' => self::clip($meName, 64),
                'reviewed_at' => self::fmt($now), 'review_2fa_at' => self::fmt($now),
                'review_note' => self::clip($note, 500), 'updated_at' => self::fmt($now),
            ]);

            return $this->change($id, $me);
        });
    }

    public function reject(int $id, int $me, ?string $meName, string $reason, ?int $opsStaffId = null): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CustopsException('REASON_REQUIRED', '拒绝必须写原因', 422);
        }
        $now = self::now();

        return DB::transaction(function () use ($id, $me, $meName, $reason, $now, $opsStaffId): array {
            $r = $this->lockRequest($id);
            if ($r->status !== 'pending') {
                throw new CustopsException('CHANGE_NOT_PENDING', '这张申请已处理过', 409);
            }
            if (self::sameStaff($r, $me, $opsStaffId)) {
                throw new CustopsException('TWO_PERSON_REQUIRED', '自己提交的申请请用「撤回」', 403);
            }
            DB::table('cs_support_requests')->where('id', $id)->update([
                'status' => 'rejected', 'reviewed_by' => $me, 'reviewed_by_staff_id' => $opsStaffId !== null && $opsStaffId > 0 ? $opsStaffId : null,
                'reviewed_by_name' => self::clip($meName, 64),
                'reviewed_at' => self::fmt($now), 'review_note' => self::clip($reason, 500), 'updated_at' => self::fmt($now),
            ]);

            return $this->change($id, $me);
        });
    }

    public function withdraw(int $id, int $me, ?string $reason): array
    {
        $now = self::now();

        return DB::transaction(function () use ($id, $me, $reason, $now): array {
            $r = $this->lockRequest($id);
            if ((int) $r->requested_by !== $me) {
                throw new CustopsException('NOT_REQUESTER', '只能撤回自己提交的申请', 403);
            }
            if ($r->status !== 'pending') {
                throw new CustopsException('CHANGE_NOT_PENDING', '这张申请已处理过', 409);
            }
            DB::table('cs_support_requests')->where('id', $id)->update([
                'status' => 'withdrawn', 'review_note' => self::clip($reason, 500), 'updated_at' => self::fmt($now),
            ]);

            return $this->change($id, $me);
        });
    }

    // ------------------------------------------------------------------ 会话

    /** 申请人进入：签会话（或对进行中的会话再发进入码），返回一次性进入码 */
    public function enter(int $requestId, int $me, ?string $meName, ?string $ip): array
    {
        $now = self::now();

        return DB::transaction(function () use ($requestId, $me, $meName, $ip, $now): array {
            $r = $this->lockRequest($requestId);
            if ((int) $r->requested_by !== $me) {
                throw new CustopsException('NOT_REQUESTER', '只有申请人本人能进入代查看', 403);
            }
            if ($r->status !== 'approved') {
                throw new CustopsException('SUPPORT_REQUEST_NOT_APPROVED', '申请还没有通过复核，或已作废', 409);
            }
            $g = DB::table('cs_support_grants')->where('id', $r->grant_id)->lockForUpdate()->first();
            if ($g === null || ! $this->grantLive($g, $now) || self::isPlatformCompany((int) $g->company_id)) {
                throw new CustopsException('SUPPORT_GRANT_INACTIVE', '客户授权已撤销或已到期', 409);
            }
            $s = DB::table('cs_support_sessions')->where('request_id', $requestId)->lockForUpdate()->first();
            if ($s !== null && ! $this->sessionLive($s, $now)) {
                throw new CustopsException('SUPPORT_SESSION_ENDED', '这张申请的代查看会话已结束，需要时请重新申请', 409);
            }
            // 同一员工同时只保留一个进行中的会话
            $this->endWhere(DB::table('cs_support_sessions')->where('staff_user_id', $me)->where('request_id', '!=', $requestId), 'replaced', $now);

            if ($s === null) {
                $expires = $now->addMinutes((int) $r->minutes);
                $grantEnd = CarbonImmutable::parse((string) $g->expires_at);
                if ($grantEnd->lessThan($expires)) {
                    $expires = $grantEnd;
                }
                $sid = (int) DB::table('cs_support_sessions')->insertGetId([
                    'session_no' => 'SV'.$now->format('ymdHis').strtoupper(Str::random(6)),
                    'request_id' => $requestId,
                    'grant_id' => (int) $g->id,
                    'company_id' => (int) $g->company_id,
                    'staff_user_id' => $me,
                    'staff_name' => self::clip($meName ?? $r->requested_by_name, 64),
                    'acting_user_id' => (int) $g->granted_by,
                    'issued_at' => self::fmt($now),
                    'expires_at' => self::fmt($expires),
                    'ip' => self::clip($ip, 64),
                    'created_at' => self::fmt($now),
                    'updated_at' => self::fmt($now),
                ]);
            } else {
                $sid = (int) $s->id;
            }

            return $this->issueCode($sid, $now);
        });
    }

    /** 刷新恢复：对本人进行中的会话再发一次进入码 */
    public function reenter(int $sessionId, int $me): array
    {
        $now = self::now();

        return DB::transaction(function () use ($sessionId, $me, $now): array {
            $s = DB::table('cs_support_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            if ($s === null || (int) $s->staff_user_id !== $me) {
                throw new CustopsException('SUPPORT_SESSION_NOT_FOUND', '没有这个代查看会话', 404);
            }
            if (! $this->sessionLive($s, $now) || ! $this->contextLive($s, $now)) {
                throw new CustopsException('SUPPORT_SESSION_ENDED', '代查看会话已结束', 409);
            }

            return $this->issueCode($sessionId, $now);
        });
    }

    /** 一次性进入码换只读 token（换一次轮换一次：旧 token 立即失效） */
    public function exchange(string $code, int $me): array
    {
        $now = self::now();
        if (! preg_match('/^[A-Za-z0-9_-]{32,64}$/', $code)) {
            throw new CustopsException('SUPPORT_CODE_INVALID', '进入码无效或已过期', 401);
        }

        return DB::transaction(function () use ($code, $me, $now): array {
            $s = DB::table('cs_support_sessions')->where('enter_code_hash', self::hash($code))->lockForUpdate()->first();
            if ($s === null || (int) $s->staff_user_id !== $me || $s->enter_code_expires_at === null
                || CarbonImmutable::parse((string) $s->enter_code_expires_at)->lessThanOrEqualTo($now)) {
                throw new CustopsException('SUPPORT_CODE_INVALID', '进入码无效或已过期', 401);
            }
            if (! $this->sessionLive($s, $now) || ! $this->contextLive($s, $now)) {
                throw new CustopsException('SUPPORT_SESSION_ENDED', '代查看会话已结束', 409);
            }
            $token = self::TOKEN_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            DB::table('cs_support_sessions')->where('id', $s->id)->update([
                'token_hash' => self::hash($token),
                'token_generation' => (int) $s->token_generation + 1,
                'enter_code_hash' => null,
                'enter_code_expires_at' => null,
                'updated_at' => self::fmt($now),
            ]);

            return ['token' => $token, 'session' => $this->sessionInfo((int) $s->id)];
        });
    }

    /** 员工结束（本人或任一平台管理员都可以强制结束） */
    public function endSession(int $sessionId, string $reason = 'ended_by_staff'): array
    {
        $now = self::now();
        $s = DB::table('cs_support_sessions')->where('id', $sessionId)->first();
        if ($s === null) {
            throw new CustopsException('SUPPORT_SESSION_NOT_FOUND', '没有这个代查看会话', 404);
        }
        $this->endWhere(DB::table('cs_support_sessions')->where('id', $sessionId), $reason, $now);

        return $this->sessionInfo($sessionId);
    }

    /** 网关：support 标签页「结束代查看」 */
    public function exitByToken(string $tokenHash): ?array
    {
        $s = DB::table('cs_support_sessions')->where('token_hash', $tokenHash)->first();
        if ($s === null) {
            return null;
        }
        $this->endWhere(DB::table('cs_support_sessions')->where('id', $s->id), 'exit', self::now());

        return $this->sessionInfo((int) $s->id);
    }

    /** @return list<array<string, mixed>> */
    public function sessions(?int $staffId, bool $liveOnly, int $limit = 50): array
    {
        $now = self::now();
        $q = DB::table('cs_support_sessions')->orderByDesc('id')->limit(max(1, min(200, $limit)));
        if ($staffId !== null) {
            $q->where('staff_user_id', $staffId);
        }
        if ($liveOnly) {
            $q->whereNull('ended_at')->where('expires_at', '>', self::fmt($now));
        }

        return array_map(fn ($s) => $this->present->sessionForPlatform((array) $s, $now), $q->get()->all());
    }

    /**
     * 网关逐请求校验（只认 token 的 sha256）。
     *
     * @return array<string, mixed>
     */
    public function introspect(string $tokenHash): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $tokenHash)) {
            return ['valid' => false, 'reason' => 'malformed'];
        }
        $now = self::now();
        $s = DB::table('cs_support_sessions')->where('token_hash', $tokenHash)->first();
        if ($s === null) {
            return ['valid' => false, 'reason' => 'unknown'];
        }
        if ($s->ended_at !== null) {
            return ['valid' => false, 'reason' => (string) ($s->end_reason ?? 'ended'), 'session_id' => (int) $s->id, 'company_id' => (int) $s->company_id];
        }
        if (CarbonImmutable::parse((string) $s->expires_at)->lessThanOrEqualTo($now)) {
            $this->endWhere(DB::table('cs_support_sessions')->where('id', $s->id), 'expired', $now);

            return ['valid' => false, 'reason' => 'expired', 'session_id' => (int) $s->id, 'company_id' => (int) $s->company_id];
        }
        if (! $this->contextLive($s, $now) || self::isPlatformCompany((int) $s->company_id)) {
            $this->endWhere(DB::table('cs_support_sessions')->where('id', $s->id), 'revoked_by_customer', $now);

            return ['valid' => false, 'reason' => 'grant_inactive', 'session_id' => (int) $s->id, 'company_id' => (int) $s->company_id];
        }

        return ['valid' => true] + $this->sessionInfo((int) $s->id);
    }

    /** 会话的展示 / 网关用信息（不含任何 token / 进入码） */
    public function sessionInfo(int $sessionId): array
    {
        $s = DB::table('cs_support_sessions')->find($sessionId);
        if ($s === null) {
            throw new CustopsException('SUPPORT_SESSION_NOT_FOUND', '没有这个代查看会话', 404);
        }
        $companyName = DB::table('cs_customer_snapshot')->where('company_id', $s->company_id)->value('name');

        return $this->present->sessionForPlatform((array) $s, self::now()) + [
            'company_name' => is_string($companyName) ? $companyName : null,
            'scope' => 'readonly',
        ];
    }

    // ------------------------------------------------------------------ 内部

    private function issueCode(int $sessionId, CarbonImmutable $now): array
    {
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::table('cs_support_sessions')->where('id', $sessionId)->update([
            'enter_code_hash' => self::hash($code),
            'enter_code_expires_at' => self::fmt($now->addSeconds((int) config('custops_support.enter_code_ttl', 60))),
            'updated_at' => self::fmt($now),
        ]);

        return ['code' => $code, 'expires_in' => (int) config('custops_support.enter_code_ttl', 60), 'session' => $this->sessionInfo($sessionId)];
    }

    /** @return list<int> 结束了哪些会话 */
    private function endWhere($query, string $reason, CarbonImmutable $now): array
    {
        $ids = (clone $query)->whereNull('ended_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
        if ($ids !== []) {
            DB::table('cs_support_sessions')->whereIn('id', $ids)->whereNull('ended_at')->update([
                // token_hash 留着（只是哈希）：结束后再拿旧 token 来，网关还能知道是哪家企业的哪个会话（审计「撤销后继续用」）
                'ended_at' => self::fmt($now), 'end_reason' => $reason,
                'enter_code_hash' => null, 'enter_code_expires_at' => null,
                'updated_at' => self::fmt($now),
            ]);
        }

        return $ids;
    }

    private function sessionLive(object $s, CarbonImmutable $now): bool
    {
        return $s->ended_at === null && CarbonImmutable::parse((string) $s->expires_at)->greaterThan($now);
    }

    /** 授权仍生效、申请仍是通过状态 */
    private function contextLive(object $s, CarbonImmutable $now): bool
    {
        $g = DB::table('cs_support_grants')->where('id', $s->grant_id)->first();
        $r = DB::table('cs_support_requests')->where('id', $s->request_id)->first();

        return $g !== null && $r !== null && $this->grantLive($g, $now) && $r->status === 'approved'
            && (int) $g->company_id === (int) $s->company_id;
    }

    private function grantLive(object $g, CarbonImmutable $now): bool
    {
        return $g->status === 'active' && CarbonImmutable::parse((string) $g->expires_at)->greaterThan($now);
    }

    /**
     * F2 职责分离：复核人与提交人是不是同一位员工。user_id 相同 → 是；两边都有 ops 员工 id → 按员工 id 比；
     * 否则有 Y1 的 jdy-ops-client 就用它的映射（一个员工换过关联账号也认得出），没有就按 user_id（= 现状）。
     */
    private static function sameStaff(object $r, int $me, ?int $opsStaffId): bool
    {
        if ((int) $r->requested_by === $me) {
            return true;
        }
        $theirs = isset($r->requested_by_staff_id) ? (int) $r->requested_by_staff_id : 0;
        if ($theirs > 0 && $opsStaffId !== null && $opsStaffId > 0) {
            return $theirs === $opsStaffId;
        }
        $cls = 'Jdy2\\OpsClient\\SameStaff';
        if (class_exists($cls)) {
            try {
                return (bool) $cls::same((int) $r->requested_by, $me);
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    private function lockRequest(int $id): object
    {
        $r = DB::table('cs_support_requests')->where('id', $id)->lockForUpdate()->first();
        if ($r === null) {
            throw new CustopsException('CHANGE_NOT_FOUND', '没有这张代查看申请', 404);
        }

        return $r;
    }

    private function change(int $id, int $me): array
    {
        $r = DB::table('cs_support_requests')->find($id);
        $g = DB::table('cs_support_grants')->find($r->grant_id);
        $s = DB::table('cs_support_sessions')->where('request_id', $id)->first();

        return $this->present->change((array) $r, $g, $s, $me, self::now());
    }

    private static function clip(?string $v, int $len): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $v) ?? '');

        return $v === '' ? null : mb_substr($v, 0, $len);
    }
}
