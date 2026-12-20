<?php

namespace App\SiteContent;

use App\Site\Events\SiteCreated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * S5 内容开通：监听 S1 的 SiteCreated，开通后（响应发出去以后）建「官网内容」应用 + 5 张表单。
 * 失败不影响开通；企业 / 平台可在 POST /website/content/provision 重试，或选已有表单。
 */
final class SiteContentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(SiteCreated::class, static function (SiteCreated $e): void {
            $site = $e->site;
            $actor = $e->actor;
            if (app()->runningUnitTests() && ! (bool) config('site_admin.content_provision_in_tests', false)) {
                return;
            }
            app()->terminating(static function () use ($site, $actor): void {
                app(Provisioner::class)->onSiteCreated($site, $actor);
            });
        });
    }
}
