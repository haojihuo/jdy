<?php

namespace App\SiteMarket\Guard;

use App\Site\Models\Site;
use App\Site\Publish\GuardResult;
use App\Site\Publish\PublishGuard;
use App\Site\Support\SiteActor;

/**
 * J4 发布闸门（S1 扩展点 site.publish_guards）：配置里用到的服务商 / 平台收费主题与区块，本企业授权必须有效，否则拒绝发布。
 * 已发布的静态页不动（只拦下一次发布）。授权按站点所属企业查（不是操作者——代建服务商、平台员工发布也按客户的授权算）；
 * 发布时强制刷新一次 market（问不到用库里快照，快照也没有 → 拒，fail-closed）。
 */
class LicensePublishGuard implements PublishGuard
{
    public function __construct(private UsageCheck $usage) {}

    public function check(Site $site, array $config, SiteActor $actor): GuardResult
    {
        $problems = $this->usage->problems((int) $site->company_id, $config, true);
        if ($problems === []) {
            return GuardResult::allow();
        }

        return GuardResult::reject(array_map(static fn (array $p): string => $p['message'], $problems));
    }
}
