<?php

namespace App\Site\Support;

use Illuminate\Http\Request;

/**
 * 操作者身份（H10：代客调整按「操作者身份」设计，不写死平台）。
 *   tenant   企业自己的管理员（X-Company-Id = 站点所属企业）
 *   platform 平台员工（/website-admin/*，X-Platform-Admin: 1）
 *   partner  被授权的服务商（Q3 代建；partner_id = 服务商主体，由 site.admin 解析器核验后写进请求属性 site_partner_id）
 *   system   定时任务 / 内部
 */
final class SiteActor
{
    public function __construct(
        public readonly string $type,
        public readonly int $userId,
        public readonly int $companyId,
        public readonly ?int $staffId = null,
        public readonly ?int $partnerId = null,
        public readonly string $ip = '',
        public readonly string $requestId = '',
    ) {}

    public static function fromRequest(Request $request): self
    {
        $staff = (int) ($request->attributes->get('site_staff_id') ?? $request->headers->get('X-Ops-Staff-Id', 0));
        $rid = (string) $request->headers->get('X-Request-Id', '');
        $type = (string) $request->attributes->get('site_actor_type', 'tenant');
        // 代建（Q3）：RequireSiteAdmin 的解析器核验过才会写 site_partner_id；只有 partner 身份才带它
        $partner = $type === 'partner' ? (int) $request->attributes->get('site_partner_id', 0) : 0;

        return new self(
            $type,
            (int) $request->attributes->get('user_id', 0),
            (int) $request->attributes->get('company_id', 0),
            $staff > 0 ? $staff : null,
            $partner > 0 ? $partner : null,
            (string) $request->ip(),
            preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1 ? $rid : '',
        );
    }

    public static function system(): self
    {
        return new self('system', 0, 0);
    }

    public static function platform(int $userId, int $companyId, ?int $staffId = null): self
    {
        return new self('platform', $userId, $companyId, $staffId);
    }

    public static function partner(int $userId, int $companyId, int $partnerId): self
    {
        return new self('partner', $userId, $companyId, null, $partnerId);
    }

    public function isTenant(): bool
    {
        return $this->type === 'tenant';
    }

    /** 平台员工 / 服务商代建：可写 custom_css，审计记 side=platform / delegate */
    public function isOperator(): bool
    {
        return $this->type === 'platform' || $this->type === 'partner';
    }

    /** sites.built_by 的写法 */
    public function builtBy(): string
    {
        return match ($this->type) {
            'platform' => 'platform',
            'partner' => 'partner:'.(int) $this->partnerId,
            default => 'self',
        };
    }

    public function side(): string
    {
        return match ($this->type) {
            'platform' => 'platform',
            'partner' => 'delegate',
            'system' => 'system',
            default => 'tenant',
        };
    }
}
