<?php

namespace App\Gateway;

use App\Models\HsSession;
use App\Models\HsSystem;
use App\Platform\PlatformProbe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 系统会话（方案 §4.2「对外」）：
 *   平台登录态 →（经平台网关，控制面签发）一次性入场码 →（iframe 第一跳 /hs/{slug}/_hs/enter?code=）→ 短期系统会话 cookie。
 * cookie：HttpOnly、SameSite=Strict、Path 限定 /hs/{slug}，系统之间互不通；浏览器里拿不到平台 token 以外的长期凭证。
 */
final class SessionService
{
    /** @param array<string, mixed> $cfg config('hardsys.gateway') */
    public function __construct(
        private readonly array $cfg,
        private readonly PlatformProbe $probe,
    ) {}

    public function cookieName(HsSystem $system): string
    {
        return (string) $this->cfg['cookie_prefix'].$system->slug;
    }

    public function cookiePath(HsSystem $system): string
    {
        return rtrim((string) $this->cfg['path_prefix'], '/').'/'.$system->slug;
    }

    /**
     * 签发入场码时记哪个客户端 IP（审计 Z-156）。经平台网关透传过来的请求，$request->ip() 恒为 127.0.0.1，不能用；
     * 只有网关 bridge 带了 X-Forwarded-For 才拿得到真实 IP（目前没带 → 返回 null，入场时不核对 IP，只靠同源校验）。
     */
    public static function clientIpFrom(Request $request): ?string
    {
        $xff = trim(explode(',', (string) $request->header('X-Forwarded-For', ''))[0]);

        return filter_var($xff, FILTER_VALIDATE_IP) !== false ? $xff : null;
    }

    /**
     * 签发一次性入场码（平台已鉴权的用户，经网关透传而来）。
     * 这里就把成员画像查好塞进码里，enter 时不用再问平台。
     *
     * @return array{code:string, enter_url:string, expires_in:int}
     */
    public function issueCode(HsSystem $system, int $companyId, int $userId, ?string $userName, ?string $ip): array
    {
        $m = $this->probe->member($companyId, $userId);
        $code = Str::random(40);
        Cache::put($this->codeKey($code), [
            'system_id' => $system->id,
            'company_id' => $companyId,
            'user_id' => $userId,
            'user_name' => $userName ?: $m['display_name'],
            'level' => $m['level'],
            'dept_ids' => $m['dept_ids'],
            'primary_dept_id' => $m['primary_dept_id'],
            'ip' => $ip,
        ], (int) $this->cfg['code_ttl']);

        return [
            'code' => $code,
            'enter_url' => $this->cookiePath($system).'/_hs/enter?code='.$code,
            'expires_in' => (int) $this->cfg['code_ttl'],
        ];
    }

    /**
     * 用一次性码换会话；码只能用一次，且必须是这个系统的码。
     * $clientIp：入场请求的真实 IP（nginx 的 X-Real-IP）。签发时记到了 IP 才核对——目前网关 bridge 不透传客户端 IP，
     * 码里的 ip 是 null，这一项不生效；网关透传 X-Forwarded-For 之后自动生效（审计 Z-156）。
     */
    public function redeemCode(HsSystem $system, string $code, ?string $clientIp = null): ?HsSession
    {
        if ($code === '' || strlen($code) > 64) {
            return null;
        }
        $key = $this->codeKey($code);
        $data = Cache::pull($key);
        if (! is_array($data) || (int) ($data['system_id'] ?? 0) !== (int) $system->id) {
            return null;
        }
        if ((int) $data['company_id'] !== (int) $system->company_id) {
            return null;
        }
        $issuedIp = is_string($data['ip'] ?? null) ? (string) $data['ip'] : '';
        if ($issuedIp !== '' && $clientIp !== null && $clientIp !== '' && ! hash_equals($issuedIp, $clientIp)) {
            return null;
        }

        $raw = Str::random(48);
        $session = HsSession::query()->create([
            'id' => $this->hashToken($raw),
            'system_id' => $system->id,
            'company_id' => (int) $data['company_id'],
            'user_id' => (int) $data['user_id'],
            'user_name' => $data['user_name'] ?? null,
            'level' => (string) ($data['level'] ?? 'employee'),
            'dept_ids' => (array) ($data['dept_ids'] ?? []),
            'primary_dept_id' => $data['primary_dept_id'] ?? null,
            'ip' => $data['ip'] ?? null,
            'expires_at' => now()->addSeconds((int) $this->cfg['session_ttl']),
            'last_seen_at' => now(),
        ]);
        // 明文 token 只在 cookie 里；表里存 hash
        $session->setAttribute('raw_token', $raw);

        return $session;
    }

    public function find(HsSystem $system, ?string $rawToken): ?HsSession
    {
        if ($rawToken === null || $rawToken === '' || strlen($rawToken) > 128) {
            return null;
        }
        $s = HsSession::query()->find($this->hashToken($rawToken));
        if ($s === null || $s->system_id !== (int) $system->id || $s->expired()) {
            return null;
        }
        if (! $this->stillAllowed($system, $s)) {
            return null;
        }
        // 每分钟最多写一次 last_seen
        if ($s->last_seen_at === null || $s->last_seen_at->lt(now()->subMinute())) {
            $s->forceFill(['last_seen_at' => now()])->save();
        }

        return $s;
    }

    /**
     * 定期向平台复核会话主人（审计 Z-092）：签发时把等级 / 部门快照进了会话，原来 8 小时内不再看平台，
     * 成员被移出企业、降级或移出可见范围后仍按旧身份访问。现在每 recheck_seconds 复核一次：
     *   - 已不是成员 / 对这套系统不再可见 → 删会话；
     *   - 等级 / 部门变了 → 更新会话快照（之后签出的身份头就是新的）；
     *   - 平台没答上来 → 保留会话，30 秒后再查。
     */
    private function stillAllowed(HsSystem $system, HsSession $s): bool
    {
        $every = (int) ($this->cfg['recheck_seconds'] ?? 0);
        if ($every <= 0) {
            return true;
        }
        $key = 'hs:sess_ok:'.$s->id;
        if (Cache::has($key)) {
            return true;
        }
        $m = $this->probe->memberFresh((int) $s->company_id, (int) $s->user_id);
        if ($m === null) {
            Cache::put($key, 1, 30);

            return true;
        }
        if (! $m['found'] || ! $system->visibleTo((int) $s->user_id, $m['level'], $m['dept_ids'])) {
            $s->delete();

            return false;
        }
        $deptIds = array_map('intval', $m['dept_ids']);
        if ($s->level !== $m['level'] || array_map('intval', (array) $s->dept_ids) !== $deptIds || $s->primary_dept_id !== $m['primary_dept_id']) {
            $s->forceFill(['level' => $m['level'], 'dept_ids' => $deptIds, 'primary_dept_id' => $m['primary_dept_id']])->save();
        }
        Cache::put($key, 1, $every);

        return true;
    }

    public function revoke(HsSystem $system, ?string $rawToken): void
    {
        if ($rawToken) {
            HsSession::query()->where('id', $this->hashToken($rawToken))->where('system_id', $system->id)->delete();
        }
    }

    public function revokeAllForSystem(HsSystem $system): int
    {
        return HsSession::query()->where('system_id', $system->id)->delete();
    }

    /** @return array{user_id:int, company_id:int, user_name:?string, level:string, dept_ids:list<int>, primary_dept_id:?int} */
    public function identityOf(HsSession $s): array
    {
        return [
            'user_id' => $s->user_id,
            'company_id' => $s->company_id,
            'user_name' => $s->user_name,
            'level' => $s->level,
            'dept_ids' => array_map('intval', (array) $s->dept_ids),
            'primary_dept_id' => $s->primary_dept_id,
        ];
    }

    public function sessionTtl(): int
    {
        return (int) $this->cfg['session_ttl'];
    }

    private function codeKey(string $code): string
    {
        return 'hs:code:'.hash('sha256', $code);
    }

    private function hashToken(string $raw): string
    {
        return hash('sha256', $raw);
    }
}
