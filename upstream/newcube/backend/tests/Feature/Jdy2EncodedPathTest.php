<?php

namespace Tests\Feature;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Api\V1\PlansEngineController;
use App\Http\Middleware\Jdy2RequestHygiene;
use App\Http\Middleware\RestrictPlatformPlanWrites;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2026-12-24：地址里的字母写成编码，绕过「套餐只有平台能改」。全部 Http::fake，不连库、不连真实服务 */
class Jdy2EncodedPathTest extends TestCase
{
    /** 和线上一样先建 HTTP 内核再启动，否则 api 组里挂不上总入口和守卫 */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    private bool $platform = false;

    private bool $super = true;

    private bool $subscriptionDown = false;

    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_guard.path_hygiene' => 'enforce', 'atomic.mode' => 'remote', 'atomic.rules_url' => 'http://rules.test', 'atomic.company_url' => 'http://company.test', 'atomic.users_url' => 'http://users.test']);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $u = $r->url();
            if (str_starts_with($u, 'http://rules.test')) {
                if ($r->method() !== 'GET') { $this->writes[] = $r->method().' '.$u; }

                return Http::response(['id' => 1]);
            }
            if (str_contains($u, '/companies/me/subscription')) {
                return $this->subscriptionDown ? Http::response('x', 500) : Http::response(['is_platform' => $this->platform, 'readonly' => false]);
            }
            if (str_contains($u, '/auth/me')) {
                return Http::response(['user' => ['id' => 9, 'username' => 'u'], 'id' => 9, 'user_id' => 9, 'company_id' => 77, 'company' => ['id' => 77]]);
            }

            return Http::response(['data' => []]);
        });
        $this->mock(MenuAssemblyService::class, fn ($m) => $m->shouldReceive('isCurrentCompanySuperAdmin')->andReturnUsing(fn () => $this->super));
        $this->reset();
    }

    private function reset(): void
    {
        Cache::flush();
        (new \ReflectionProperty(GatewayIdentity::class, 'memo'))->setValue(null, []);
        $this->writes = [];
    }

    private function req(string $method, string $uri): Request
    {
        $r = Request::create('http://x'.$uri, $method, ['code' => 'c']);
        $r->attributes->set('company_id', 77);
        $r->attributes->set('user_id', 9);
        $r->setRouteResolver(fn () => app('router')->getRoutes()->match(Request::create('http://x'.$uri, $method)));

        return $r;
    }

    private const TRICKS = [['POST', '/api/v1/pl%61ns'], ['PUT', '/api/v1/plan%73/1'], ['PUT', '/api/v1/plans/%31'], ['DELETE', '/api/v1/%70lans/1'], ['POST', '/api/v1%2Fplans'], ['PUT', '/api/v1/plans%2f1'], ['POST', '/%61pi/v1/plans'], ['POST', '/api/%761/plans'], ['POST', '/api/v1/pl%61ns/']];

    /** 第一道守卫自己也要认得（总入口开关万一被关掉） */
    public function test_plan_guard_recognises_encoded_paths(): void
    {
        foreach ([['POST', '/api/v1/plans'], ['PUT', '/api/v1/plans/1'], ['DELETE', '/api/v1/plans/1'], ...self::TRICKS] as [$m, $u]) {
            $this->reset();
            $r = $this->req($m, $u);
            $this->assertNotNull($r->route(), "$u 路由应命中");
            $res = (new RestrictPlatformPlanWrites)->handle($r, fn () => response('through', 299));
            $this->assertSame(403, $res->getStatusCode(), "$m $u");
        }
    }

    /** 第二道：直接叫控制器，普通企业改不了；平台企业可以；问不到就不放 */
    public function test_controller_checks_platform_again(): void
    {
        $c = app(PlansEngineController::class);
        foreach (['store', 'update', 'destroy'] as $a) {
            $go = fn () => $a === 'store' ? $c->store($this->req('POST', '/api/v1/plans')) : $c->$a($this->req($a === 'update' ? 'PUT' : 'DELETE', '/api/v1/plans/1'), 1);
            $this->platform = false; $this->subscriptionDown = false; $this->reset();
            $this->assertSame(403, $go()->getStatusCode(), $a); $this->assertSame([], $this->writes);
            $this->subscriptionDown = true; $this->reset();
            $this->assertSame(503, $go()->getStatusCode(), $a); $this->assertSame([], $this->writes);
            $this->subscriptionDown = false; $this->platform = true; $this->reset();
            $this->assertSame(200, $go()->getStatusCode(), $a); $this->assertCount(1, $this->writes);
            $this->super = false; $this->reset();
            $this->assertSame(403, $go()->getStatusCode(), $a); $this->assertSame([], $this->writes); $this->super = true;
        }
        $this->platform = false; $this->reset();
        $this->assertSame(200, $c->show($this->req('GET', '/api/v1/plans/1'), 1)->getStatusCode()); // 读不受影响
    }

    /** 总入口：整条链路走一遍，这类地址一律 400，一个都不转发 */
    public function test_front_gate_rejects_disguised_paths(): void
    {
        foreach (self::TRICKS as [$m, $u]) {
            $this->assertSame('BAD_PATH', $this->json($m, $u)->json('code'), "$m $u");
        }
        foreach (['survey', 'pages', 'market', 'partner', 'billing', 'ai-generator', 'website', 'docgen'] as $s) {
            foreach (['%61dmin/x', 'a%64min/x', 'admin%2Fx', '%2561dmin/x', '%252561dmin', 'a%252fb', 'a%2500b', 'a%2e', 'x%2Dy', 'x%5Fy', 'v%31', '%E4%B8%AD/%61dmin'] as $p) {
                foreach (['GET', 'POST', 'DELETE'] as $m) {
                    $this->assertSame('BAD_PATH', $this->json($m, "/api/v1/$s/$p")->json('code'), "$m $s/$p");
                }
            }
        }
        $this->assertSame('BAD_PATH', $this->getJson('/api/v1/users/m%65nu')->json('code'));
        $this->assertSame([], $this->writes);
        Http::assertNothingSent();
    }

    /** 反斜杠放行以后，守卫仍按解码后的地址认，不会借它钻到内部接口或平台接口 */
    public function test_backslash_is_still_judged_after_decoding(): void
    {
        foreach (['market/admin%5Cproducts', 'market/x%5C..%5Cadmin', 'billing/admin%5Ccompanies', 'partner/internal%5Cx', 'survey/..%5Cadmin', 'data-factory/internal%5Cx', 'data-factory/x%5C..%5Cinternal', 'plans%5C1'] as $p) {
            foreach (['GET', 'PUT', 'DELETE'] as $m) {
                $this->assertGreaterThanOrEqual(400, $this->json($m, '/api/v1/'.$p)->getStatusCode(), "$m $p");
            }
        }
        $this->assertSame([], $this->writes);
        foreach (Http::recorded() as [$r]) {
            $this->assertStringNotContainsString('admin', strtolower(parse_url($r->url(), PHP_URL_PATH) ?: ''), $r->url());
            $this->assertStringNotContainsString('internal%5c', strtolower($r->url()));
        }
    }

    /** 带斜杠的值不能塞进路径（下游没有路由接得住），明确回 400；放在问号后面就没事 */
    public function test_encoded_slash_only_allowed_in_query(): void
    {
        $this->assertSame('BAD_PATH', $this->getJson('/api/v1/data-factory/connections/3/tables/a%2Fb/fields')->json('code'));
        $this->assertNotSame('BAD_PATH', $this->getJson('/api/v1/data-factory/connections/3/tables/ab/fields?key=a%2Fb&dir=%2Fx%5Cy&n=%61')->json('code'));
        $r = Request::create('http://x/api/v1/plans?q=%61%2F%5C', 'GET');
        $this->assertFalse(Jdy2RequestHygiene::disguised($r->path()));
    }

    /** 正常编码不误伤：中文、空格、括号、加号、@、百分号本身、查询串里随便写 */
    public function test_normal_encoding_passes(): void
    {
        foreach (['survey/%E4%B8%AD%E6%96%87', 'survey/a%20b.xlsx', 'survey/%E6%8A%A5%E8%A1%A8%20(1).xlsx', 'survey/%28x%29%27%21%2A', 'survey/a%2Bb%40c%3Ad%2Ce%3Df%26g%24', 'survey/100%25', 'survey/100%25.pdf', 'survey/a%7Eb', 'survey/%5B1%5D%7B2%7D%7C',
            'survey/a%2520b', 'data-factory/connections/3/tables/%E8%AE%A2%E5%8D%95%20(2026)%5C%E6%98%8E%E7%BB%86/fields', 'data-factory/data-sources/db_3_%E9%9A%90%E6%82%A3%25/preview?table=a%2Fb%5Cc%2e%61', 'market/products/com.jdy.safety', 'pages/file..name', 'survey/中文', 'survey/x?q=%61%2F%2e%2e//..', 'plans?name=pl%61ns', 'survey/x/'] as $p) {
            $this->assertNotSame('BAD_PATH', $this->getJson('/api/v1/'.$p)->json('code'), $p);
        }
        foreach (['%' => false, '%zz' => false, 'a%' => false, '%E4%B8%AD' => false, '%41' => true, '%2541' => true, '%25252541' => true, str_repeat('%25', 1).str_repeat('25', 20).'41' => true, 'a//b' => false] as $raw => $want) {
            $this->assertSame($want, Jdy2RequestHygiene::disguised((string) $raw), (string) $raw);
        }
    }
}
