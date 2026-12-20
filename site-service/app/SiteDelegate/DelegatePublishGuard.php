<?php

namespace App\SiteDelegate;

use App\Site\Models\Site;
use App\Site\Publish\GuardResult;
use App\Site\Publish\PublishGuard;
use App\Site\Support\SiteActor;
use App\SiteDelegate\Http\Middleware\DelegateIdentity;
use App\SiteDelegate\Models\DelegateGrant;

/**
 * 发布前检查的第二道（S1-接口 §7「发布前检查」扩展点）：操作者是服务商（SiteActor type=partner）时，
 * 必须有这家企业、这个服务商的**生效**授权，且授权勾了「允许直接发布」；否则拒绝。
 * 第一道在 DelegateIdentity（没权限的发布根本到不了 S1，被转成待客户确认的申请）；这里防 S1 以后新加的发布入口漏网。
 * 客户批准代建的发布申请时以客户自己的身份发布（type=tenant），这里放行。
 */
class DelegatePublishGuard implements PublishGuard
{
    public function check(Site $site, array $config, SiteActor $actor): GuardResult
    {
        if ($actor->type !== 'partner') {
            return GuardResult::allow();
        }
        $partnerId = (int) ($actor->partnerId ?? 0);
        if ($partnerId <= 0 && app()->bound('request')) {
            $d = app('request')->attributes->get(DelegateIdentity::ATTR);
            $partnerId = is_array($d) ? (int) ($d['partner_subject_id'] ?? 0) : 0;
        }
        $grant = $partnerId > 0 ? DelegateGrant::query()->where('company_id', (int) $site->company_id)->where('partner_subject_id', $partnerId)
            ->where('status', 'active')->where('expires_at', '>', now())->orderByDesc('id')->first() : null;
        if ($grant === null) {
            return GuardResult::reject(['服务商没有这家企业的有效代建授权']);
        }
        if (! $grant->allow_direct_publish) {
            return GuardResult::reject(['企业没有允许服务商直接发布，请提交给企业确认']);
        }

        return GuardResult::allow();
    }
}
