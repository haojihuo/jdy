<?php

namespace Tests\Feature;

use App\Site\Models\Site;
use App\Site\SiteService;
use App\Site\Support\SiteActor;

/**
 * S5 测试共用：请求头（S1-接口 §1.2 网关重拼的头）、建站、2FA 头。
 * 不依赖 Tests\TestCase 的 helper 签名（S1 在并行写），自己拼。
 */
trait SiteAdminSupport
{
    protected string $publishRoot = '';

    protected function setUpSiteAdmin(): void
    {
        // 发布目录放临时目录，绝不碰 /var/www
        $this->publishRoot = sys_get_temp_dir().'/jdy2-s5-pub-'.bin2hex(random_bytes(4));
        config([
            'site.publish_root' => $this->publishRoot,
            'site_admin.require_2fa' => true,
            'site_admin.ops_url' => 'http://ops.test',
            'site_admin.ops_internal_token' => 'ops-internal-test',
            'site_admin.assist_require_grant' => true,
            'site_admin.custops_url' => 'http://custops.test',
            'site_admin.custops_gateway_token' => 'custops-gw-test',
            'site_admin.safety_in_tests' => true,
            'site_admin.safety_link_mode' => 'review_unknown',
        ]);
    }

    protected function tearDownSiteAdmin(): void
    {
        if ($this->publishRoot !== '' && is_dir($this->publishRoot)) {
            exec('rm -rf '.escapeshellarg($this->publishRoot));
        }
    }

    /** 企业管理员等级（S1 RequireSiteAdmin 问 company-service）：user_id >= 200 当普通成员，其余当超管 */
    protected function levelStub(): array
    {
        return ['company.test/api/v1/internal/admin-perm/*' => function (\Illuminate\Http\Client\Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return \Illuminate\Support\Facades\Http::response(['permission_level' => (int) ($q['user_id'] ?? 0) >= 200 ? 'employee' : 'super_admin']);
        }];
    }

    /** @return array<string, string> */
    protected function adminHeaders(int $userId = 10, array $extra = []): array
    {
        return [
            'X-Site-Gateway-Token' => (string) config('site.gateway_token'),
            'X-Company-Id' => '1',
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => 'super_admin',
            'X-Platform-Admin' => '1',
            'X-User-Name' => rawurlencode('员工'.$userId),
            'Accept' => 'application/json',
        ] + $extra;
    }

    /** 网关已验过 2FA（L3） */
    protected function verified(int $userId = 10, ?int $staffId = null): array
    {
        return $this->adminHeaders($userId, ['X-Ops-Verified' => '1', 'X-Ops-Staff-Id' => (string) ($staffId ?? $userId + 1000)]);
    }

    /** @return array<string, string> */
    protected function tenantHeaders(int $companyId, int $userId = 100, string $role = 'super_admin'): array
    {
        return [
            'X-Site-Gateway-Token' => (string) config('site.gateway_token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role,
            'Accept' => 'application/json',
        ];
    }

    /** 用 S1 SiteService 开通（骨架配置，保证能通过严格校验） */
    protected function makeSite(int $companyId, string $slug, array $attrs = [], int $ownerUserId = 100): Site
    {
        $site = app(SiteService::class)->create(new SiteActor('tenant', $ownerUserId, $companyId), $companyId, ['slug' => $slug, 'name' => '测试企业'.$companyId]);
        if ($attrs !== []) {
            $site->update($attrs);
        }

        return $site->refresh();
    }

    protected function tenantActor(int $companyId, int $userId = 100): SiteActor
    {
        return new SiteActor('tenant', $userId, $companyId);
    }
}
