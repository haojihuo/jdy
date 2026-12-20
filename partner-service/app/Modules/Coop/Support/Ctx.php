<?php

namespace App\Modules\Coop\Support;

use App\Modules\Coop\Ports\PartnerPort;
use Illuminate\Http\Request;

/**
 * 当前请求的身份（网关覆盖过的头，契约 §2；gateway.token 中间件已校验口令）。
 * 伙伴身份由服务端按 X-Company-Id 查，不接受前端传 partner_id（P3 §7）。
 */
final class Ctx
{
    private ?array $subject = null;

    private bool $subjectLoaded = false;

    private ?array $staff = null;

    public function __construct(
        public readonly int $companyId,
        public readonly int $userId,
        public readonly string $role,
        public readonly bool $platformAdmin,
    ) {
    }

    public static function from(Request $r): self
    {
        $cid = (int) $r->header('X-Company-Id', '0');
        $uid = (int) $r->header('X-User-Id', '0');
        if ($cid <= 0 || $uid <= 0) {
            throw new CoopException('MISSING_AUTH_CONTEXT', '缺少登录上下文', 401);
        }

        return new self($cid, $uid, strtolower((string) $r->header('X-Company-Role', 'member')), $r->header('X-Platform-Admin') === '1');
    }

    private function port(): PartnerPort
    {
        return app(PartnerPort::class);
    }

    /** 企业侧「合作管理」：超管、管理员（P3 Q13；企业内细分授权以后接 perm_key） */
    public function companyCanManage(): bool
    {
        return in_array($this->role, ['super_admin', 'admin'], true);
    }

    public function requireCompanyManage(): void
    {
        if (! $this->companyCanManage()) {
            throw CoopException::staff('只有超管或管理员可以发起、答复或结束合作');
        }
    }

    public function requireSuperAdmin(): void
    {
        if ($this->role !== 'super_admin') {
            throw CoopException::staff('只有超管可以修改合作偏好');
        }
    }

    public function subject(): ?array
    {
        if (! $this->subjectLoaded) {
            $this->subject = $this->port()->subjectByCompany($this->companyId);
            $this->subjectLoaded = true;
        }

        return $this->subject;
    }

    public function subjectId(): int
    {
        $s = $this->subject();
        if (! $s) {
            throw CoopException::notPartner();
        }

        return (int) $s['id'];
    }

    public function staffRoles(): array
    {
        return $this->staff ??= $this->port()->staffRoles($this->companyId, $this->userId);
    }

    /** 伙伴侧合作事务：超管 / 伙伴事务管理员 / 合作管理 */
    public function requirePartnerCoop(): int
    {
        $sid = $this->subjectId();
        $roles = $this->staffRoles();
        if ($this->role !== 'super_admin' && ! array_intersect($roles, ['SUPER_ADMIN', 'PARTNER_ADMIN', 'COOP_MANAGER'])) {
            throw CoopException::staff();
        }

        return $sid;
    }

    /** 主页维护：超管 / 伙伴事务管理员 */
    public function requirePartnerAdmin(): int
    {
        $sid = $this->subjectId();
        $roles = $this->staffRoles();
        if ($this->role !== 'super_admin' && ! array_intersect($roles, ['SUPER_ADMIN', 'PARTNER_ADMIN'])) {
            throw CoopException::staff('只有超管或伙伴事务管理员可以维护主页');
        }

        return $sid;
    }

    /** 能力 → 身份；没有具备该能力且未被限制的身份就拒绝 */
    public function membershipFor(string $cap): int
    {
        $sid = $this->subjectId();
        $mid = $this->port()->pickMembership($sid, $cap);
        if (! $mid || ! $this->port()->can($mid, $cap)) {
            $flags = [];
            foreach ($this->port()->memberships($sid) as $m) {
                $flags = array_merge($flags, (array) ($m['flags'] ?? []));
            }
            throw CoopException::capability($cap, $mid, array_values(array_unique($flags)));
        }

        return $mid;
    }

    public function requirePlatform(): void
    {
        if (! $this->platformAdmin) {
            throw CoopException::platformOnly();
        }
    }
}
