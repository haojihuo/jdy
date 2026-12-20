<?php

namespace App\Site\Publish;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;

/**
 * 发布前检查扩展点（S5 内容安全实现）：在模块 Provider 里 $this->app->tag([MyGuard::class], 'site.publish_guards')。
 * 按登记顺序调用，任何一个 reject → 发布失败（422 SITE_PUBLISH_REJECTED）；任何一个 review → 版本 pending_review、不上线。
 */
interface PublishGuard
{
    /** @param  array<string, mixed>  $config  已通过校验的整份配置 */
    public function check(Site $site, array $config, SiteActor $actor): GuardResult;
}
