<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectSiteDomainMenu;
use App\Http\Middleware\InjectWebsiteMenu;
use App\Providers\Jdy2SiteDomainMenuServiceProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Tests\TestCase;

/** 官网自有域名 D3：「官网 → 域名」菜单。跑法（网关目录下）：php artisan test --filter=Jdy2SiteDomainMenuGatewayTest */
class Jdy2SiteDomainMenuGatewayTest extends TestCase
{
    /** 同 Jdy2WebsiteMenuGatewayTest：先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    private function run1(array $menus, bool $on = true, string $path = '/api/v1/users/menu', int $status = 200): array
    {
        config(['jdy2_site_domain_menu.enabled' => $on]);
        $r = (new InjectSiteDomainMenu)->handle(Request::create($path), fn () => new JsonResponse(['menus' => $menus], $status));

        return $r->getData(true)['menus'];
    }

    private function site(): array
    {
        return [['routeKey' => 'home'], ['routeKey' => 'website', 'children' => [...InjectWebsiteMenu::CHILDREN, ['routeKey' => 'website_theme-market']]]];
    }

    public function test_added_after_publish_and_idempotent(): void
    {
        $m = $this->run1($this->site());
        $keys = array_column($m[1]['children'], 'routeKey');
        $this->assertSame('website_domain', $keys[array_search('website_publish', $keys, true) + 1]);
        $this->assertSame('website_theme-market', end($keys));
        $this->assertSame($m, $this->run1($m));
    }

    public function test_not_added_when_off_or_no_website_or_other_response(): void
    {
        $this->assertSame($this->site(), $this->run1($this->site(), false));
        $this->assertSame([['routeKey' => 'home']], $this->run1([['routeKey' => 'home']]));
        $this->assertSame($this->site(), $this->run1($this->site(), true, '/api/v1/other'));
        $this->assertSame($this->site(), $this->run1($this->site(), true, '/api/v1/users/menu', 500));
    }

    public function test_placed_once_just_outside_website_menu(): void
    {
        $router = $this->app->make(Router::class);
        Jdy2SiteDomainMenuServiceProvider::place($router);
        $api = $router->getMiddlewareGroups()['api'];
        $this->assertCount(1, array_keys($api, InjectSiteDomainMenu::class, true));
        $this->assertSame(array_search(InjectWebsiteMenu::class, $api, true) - 1, array_search(InjectSiteDomainMenu::class, $api, true));
    }
}
