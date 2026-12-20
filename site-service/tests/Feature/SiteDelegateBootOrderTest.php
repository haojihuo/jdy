<?php

namespace Tests\Feature;

use App\SiteDelegate\Http\Middleware\DelegateIdentity;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Tests\TestCase;

/**
 * FD7 线上发现：php-fpm 入口先建 HTTP Kernel、后启动 Provider，DelegateIdentity 只挂在 router 上会被 Kernel 的组覆盖 →
 * 代建身份识别整段被跳过（伪造的 X-Site-Delegate-Grant / site_delegate 角色照样放行）。这里按 public/index.php 的顺序起一个新应用验证。
 */
class SiteDelegateBootOrderTest extends TestCase
{
    public function test_delegate_identity_is_active_when_kernel_is_resolved_before_providers_boot(): void
    {
        $outer = $this->app;
        try {
            /** @var \Illuminate\Foundation\Application $app */
            $app = require base_path('bootstrap/app.php');
            $kernel = $app->make(HttpKernel::class); // 与 Application::handleRequest 相同：先建 Kernel，handle 时才启动 Provider
            $resp = $kernel->handle(Request::create('/api/v1/website/site', 'GET', [], [], [], [
                'HTTP_X_COMPANY_ROLE' => 'site_delegate', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1',
            ]));
            $this->assertSame(403, $resp->getStatusCode(), (string) $resp->getContent());
            $this->assertSame('SITE_DELEGATE_INVALID', json_decode((string) $resp->getContent(), true)['code'] ?? null);
            $this->assertSame(DelegateIdentity::class, $kernel->getMiddlewareGroups()['api'][0] ?? null);
        } finally {
            Container::setInstance($outer);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($outer);
        }
    }
}
