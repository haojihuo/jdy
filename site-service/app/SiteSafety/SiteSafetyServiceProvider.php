<?php

namespace App\SiteSafety;

use Illuminate\Support\ServiceProvider;

/** S5 内容安全：发布前检查挂到 S1 的 site.publish_guards（S1-接口 §7）。 */
final class SiteSafetyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SafetyPublishGuard::class], 'site.publish_guards');
    }
}
