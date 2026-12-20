<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2PublishDefinitionFill;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P1-2）：发布表单时补 form_publish.definition_id。
 * 在 bootstrap/providers.php 加一行注册（patches.d/99f-fd8-f1-forms.mjs）。
 *
 *  - Jdy2PublishDefinitionFill（全局中间件，只认 PUT .../columns/{栏目}/publish）：发布成功后 definition_id 为空就补最新定义。
 *  - 存量 NULL 行：php artisan jdy2:backfill-publish-definitions [--company=N] [--apply]（默认预演，幂等）。
 */
class Jdy2FormPublishFixServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(Jdy2PublishDefinitionFill::class);
        }
    }
}
