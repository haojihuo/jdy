<?php

namespace App\Site\Publish;

use App\Site\Content\PlatformClient;
use App\Site\Events\SiteStatusChanged;
use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Support\Billing\BillingClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 公开可见性（H4 / H9）：
 *   takeOffline / restore    平台下线 / 恢复（S5 的双审通过后调；本类不判权限）——下线即删 _live/<slug>，公开访问立即 404
 *   setMaintenance           企业停用 / 欠费 → 维护中（删 _live/<slug>，fallback 出维护页），恢复后自动重新挂上；不删数据
 *   syncLink                 按数据库状态重算 _live/<slug>（自愈）
 */
class SiteLifecycle
{
    public function __construct(
        private readonly PublishFs $fs,
        private readonly PlatformClient $platform,
        private readonly BillingClient $billing,
    ) {}

    public function takeOffline(Site $site, SiteActor $actor, string $reason): Site
    {
        $this->fs->unlink($site->slug);
        $site->update(['offline' => true, 'offline_reason' => mb_substr($reason, 0, 500), 'offline_at' => now(), 'offline_by' => $actor->userId ?: null]);
        SiteAudit::record($actor, 'offline', $site, ['reason' => mb_substr($reason, 0, 200)], 'success', 3);
        event(new SiteStatusChanged($site, 'offline'));

        return $site->refresh();
    }

    public function restore(Site $site, SiteActor $actor, string $reason = ''): Site
    {
        $site->update(['offline' => false, 'offline_reason' => null, 'offline_at' => null, 'offline_by' => null]);
        $this->syncLink($site->refresh());
        SiteAudit::record($actor, 'restore', $site, ['reason' => mb_substr($reason, 0, 200)], 'success', 3);
        event(new SiteStatusChanged($site, 'restore'));

        return $site->refresh();
    }

    public function setMaintenance(Site $site, bool $on, string $reason, SiteActor $actor): Site
    {
        if ($on && $reason === 'company_frozen' && $site->maintenance && $site->maintenance_reason !== $reason) { // jdy2-freeze: reason
            $site->update(['maintenance_reason' => $reason]);
            SiteAudit::record($actor, 'maintenance_on', $site, ['reason' => $reason], 'success', 2);

            return $site;
        }
        if ((bool) $site->maintenance === $on) {
            return $site;
        }
        $site->update(['maintenance' => $on, 'maintenance_reason' => $on ? mb_substr($reason, 0, 64) : null, 'maintenance_at' => $on ? now() : null]);
        $this->syncLink($site->refresh());
        SiteAudit::record($actor, $on ? 'maintenance_on' : 'maintenance_off', $site, ['reason' => $reason], 'success', 2);
        event(new SiteStatusChanged($site, $on ? 'maintenance_on' : 'maintenance_off'));

        return $site;
    }

    public function syncLink(Site $site): void
    {
        if ($site->isLive() && $this->fs->currentVersionDir($site->id) !== null) {
            if (! $this->fs->isLinked($site->slug)) {
                $this->fs->link($site->slug, $site->id);
            }
        } else {
            $this->fs->unlink($site->slug);
        }
    }

    /**
     * 企业该不该进维护：company-service 说企业不是 active（停用 / 注销），或 billing 说订阅 EXPIRED / FROZEN（不受限企业除外）。
     * 两边都问不到时不改（null）。
     */
    public function shouldMaintain(Site $site): ?string
    {
        $status = $this->platform->companyStatus((int) $site->company_id);
        if ($status !== null && $status !== 'active') {
            return 'company_'.$status;
        }
        if (\App\Release\CompanyFrozen::why((int) $site->company_id) !== null) { // jdy2-freeze: maintenance —— 域名由 Keeper 按 company_ 开头自动暂停、自动恢复
            return 'company_frozen';
        }
        try {
            $snap = $this->billing->entitlements((int) $site->company_id);
        } catch (Throwable $e) {
            Log::info('site.maintenance.billing_unavailable', ['site_id' => $site->id]);
            $snap = null;
        }
        if ($snap !== null && ! BillingClient::unrestricted($snap)) {
            $sub = strtoupper((string) ($snap['status'] ?? 'ACTIVE'));
            if (in_array($sub, ['EXPIRED', 'FROZEN'], true)) {
                return 'billing_'.strtolower($sub);
            }
        }

        return $status === null && $snap === null ? null : '';
    }
}
