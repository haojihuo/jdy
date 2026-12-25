<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 上游连不上、超时，控制器没接住的，网关统一回 502 加中文；给机器调的地址、自己接住的、正常返回都不变。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2UpstreamDownTest
 */
class Jdy2UpstreamDownTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|upstream-down-test', 'Accept' => 'application/json'];

    private const RETRY = '服务暂时连不上，请稍后再试。';

    private const UNSURE = '等了很久没有收到结果，不确定办成没有。请先刷新看一下，再决定要不要重做。';

    /** 先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $urls = [];
        foreach (['metadata', 'forms', 'workflow', 'rules', 'users', 'company', 'orders', 'oss', 'orchestration', 'data_factory', 'print', 'survey', 'weboffice'] as $s) {
            $urls["atomic.{$s}_url"] = "http://{$s}.stub";
        }
        config($urls + [
            'app.debug' => false, 'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.company_timeout' => 1,
            // 网关平时关着的旧接口、数据工厂的权限检查：这里只看转发，先放开
            'jdy2_guard.legacy_routes' => 'allow', 'jdy2_guard.users_api' => 'platform',
            'jdy2_dataplane.datafactory_menu_guard' => 'off', 'jdy2_dataplane.datafactory_scope_guard' => 'off',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0,
        ]);
    }

    /** 地址里有 $path 的那个上游请求交给 $up；别的（查登录、查权限）都当正常 */
    private function upstream(string $path, callable $up): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $request) use ($path, $up) {
            $url = $request->url();
            if (str_contains($url, $path)) {
                return $up($request);
            }
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业超级管理员', 'company_status' => 'active'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => true, 'readonly' => false, 'status' => 'active', 'exempt' => true], 200);
            }
            if (preg_match('#/system-apps/(accessible|designable)#', $url) === 1) {
                return Http::response(['items' => [['id' => 1, 'name' => 'a']]], 200);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'super_admin', 'perm_keys' => []], 200);
            }

            return Http::response([], 200);
        });
    }

    private static function down(int $errno): callable
    {
        return static function (ClientRequest $r) use ($errno): never {
            $m = "cURL error {$errno}: Failed for http://10.0.0.8:9203/api/v1/x";
            throw new ConnectionException($m, 0, new \GuzzleHttp\Exception\ConnectException($m, $r->toPsrRequest(), null, ['errno' => $errno]));
        };
    }

    /** @return array<string, array{string, string, string}> 每个没自己接的控制器取一两个口：方法、网关地址、上游地址里的一段 */
    public static function calls(): array
    {
        $rows = [
            ['POST', 'admin-perm/roles', '/admin-perm/roles'],
            ['GET', 'approval-flows/current?form_definition_id=1&system_id=1&column_id=1', 'workflow.stub'],
            ['GET', 'approval-runtime/instances/mine?system_id=1', 'workflow.stub'],
            ['POST', 'auth/login', '/auth/login'], ['POST', 'auth/companies', '/auth/companies'],
            ['GET', 'companies/me/subscription', '/companies/me/subscription'], ['GET', 'companies/12', '/companies/12'],
            ['GET', 'data-factory/flows', 'data_factory.stub'], ['POST', 'data-factory/flows', 'data_factory.stub'],
            ['GET', 'forms/designer/data-sources?system_id=1&column_id=1', '/data-sources'],
            ['GET', 'industries/search?keyword=x', '/industries'],
            ['GET', 'member-menu-grants/subjects', '/member-menu-grants/subjects'],
            ['GET', 'orders', 'orders.stub'], ['POST', 'orders', 'orders.stub'],
            ['GET', 'org/departments', '/org/departments'], ['POST', 'org/departments', '/org/departments'],
            ['GET', 'platform/contracts', '/contracts'], ['GET', 'platform/customers/12/follow-up', '/follow-up'],
            ['GET', 'print-templates', 'print.stub'],
            ['GET', 'role', '/role'], ['POST', 'rules/evaluate', 'rules.stub'],
            ['GET', 'system-apps', '/system-apps'], ['PUT', 'columns/3/name', '/columns/3'],
            ['GET', 'users', '/api/v1/users'], ['GET', 'flows/definitions', 'workflow.stub'],
            ['POST', 'orchestrate/demo-order', 'orchestration.stub'], ['GET', 'metadata/entities', 'metadata.stub'],
        ];
        $out = [];
        foreach ($rows as $r) {
            $out[$r[0].' '.$r[1]] = $r;
        }

        return $out;
    }

    /** 真的走到了上游，才算测到 */
    private function hit(string $method, string $uri, string $path, callable $up): \Illuminate\Testing\TestResponse
    {
        $n = 0;
        $this->upstream($path, function (ClientRequest $r) use (&$n, $up) {
            $n++;

            return $up($r);
        });
        $res = $this->json($method, '/api/v1/'.$uri, $method === 'GET' ? [] : ['name' => 'x', 'username' => 'u', 'password' => 'p', 'company_id' => 12, 'title' => 't', 'context' => ['a' => 1], 'rules' => [['field' => 'a', 'op' => '=', 'value' => 1]]], self::AUTH);
        $this->assertGreaterThan(0, $n, '没有走到上游：'.$res->status().' '.mb_substr((string) $res->getContent(), 0, 300));

        return $res;
    }

    #[DataProvider('calls')]
    public function test_not_reachable_and_timeout_are_plain(string $method, string $uri, string $path): void
    {
        $refused = $this->hit($method, $uri, $path, self::down(7));
        $this->assertSame([502, ['message' => self::RETRY]], [$refused->status(), $refused->json()]);
        $late = $this->hit($method, $uri, $path, self::down(28));
        $this->assertSame([502, ['message' => $method === 'GET' ? self::RETRY : self::UNSURE]], [$late->status(), $late->json()]);
    }

    /** @return array<string, array{string, string}> */
    public static function machines(): array
    {
        return [
            '微信推消息' => ['POST', 'api/v1/weixin/callback'], '微信校验回调' => ['GET', 'api/v1/weixin/callback'],
            '域名校验文件' => ['GET', 'api/v1/weixin/domain-verify/file/MP_verify_abc.txt'],
            '支付通知' => ['POST', 'api/v1/pay/notify/wechat'], '支付通知二' => ['POST', 'api/v1/pay/notify/alipay'],
            '小程序通知' => ['POST', 'api/v1/mp/notify'], '定时触发' => ['GET', 'api/v1/data-factory/flows/8/scheduled-run'],
            '清登录缓存' => ['POST', 'api/v1/internal/jdy2/auth-cache/revoke'], '授权通知' => ['POST', 'api/v1/internal/jdy2/delegation/notify'],
            '菜单变更' => ['POST', 'api/v1/internal/jdy2/partner/menu-changed'], '清市场缓存' => ['POST', 'api/v1/internal/market/cache-bust'],
            '平台信息' => ['GET', 'api/v1/internal/market/platform-info'], '平台员工' => ['GET', 'api/v1/internal/market/platform-staff'],
            '菜单模板' => ['GET', 'api/v1/internal/platform-menu-templates'],
        ];
    }

    #[DataProvider('machines')]
    public function test_machine_addresses_keep_the_old_answer(string $method, string $uri): void
    {
        $request = Request::create('/'.$uri, $method, server: ['HTTP_ACCEPT' => 'application/json']);
        $this->assertNotNull(Route::getRoutes()->match($request), '地址已经不在了');
        $res = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, new ConnectionException('cURL error 28: http://10.0.0.8/x'));
        $this->assertSame([500, ['message' => 'Server Error']], [$res->getStatusCode(), json_decode((string) $res->getContent(), true)]);
    }

    public function test_every_internal_address_is_treated_as_machine(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (preg_match('#/(internal|callback|notify)(/|$)#', $route->uri()) === 1) {
                $this->assertTrue(Request::create('/'.$route->uri())->is(...\App\Support\Jdy2\UpstreamDown::MACHINE), $route->uri());
            }
        }
    }

    public function test_only_connection_failures_on_api_addresses(): void
    {
        $h = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $api = Request::create('/api/v1/orders', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->assertSame(500, $h->render($api, new \RuntimeException('x'))->getStatusCode());
        $page = Request::create('/', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->assertSame(500, $h->render($page, new ConnectionException('x'))->getStatusCode());
    }

    /** 返回类型以前写窄了：这几句提示本来就有，用户看到的却是「Server Error」 */
    public function test_survey_and_weboffice_messages_come_through(): void
    {
        foreach ([['survey/forms', 'survey', '问卷服务不可达。'], ['survey-public/abc', 'survey', '问卷服务不可达。'], ['weboffice/files/1', 'weboffice', 'WebOffice 服务不可达。']] as [$uri, $path, $say]) {
            $res = $this->hit('GET', $uri, $path.'.stub', self::down(7));
            $this->assertSame([502, $say], [$res->status(), $res->json('message')], $uri);
        }
    }

    public function test_missing_login_message_comes_through(): void
    {
        foreach (['OrgEngine' => '缺少登录信息', 'MemberMenuGrantEngine' => null] as $name => $say) {
            $res = app('App\\Http\\Controllers\\Api\\V1\\'.$name.'Controller')->proxy(Request::create('/api/v1/x'), 'x');
            $this->assertSame(401, $res->getStatusCode(), $name);
            $say === null || $this->assertSame($say, $res->getData(true)['message']);
        }
    }

    /** 正常返回、上游自己报的错：状态码和内容一字不动。GWDOWN_DUMP 给了目录就把每一条写出来，拿去和改前逐字比 */
    #[DataProvider('calls')]
    public function test_answers_from_upstream_are_untouched(string $method, string $uri, string $path): void
    {
        $seen = [];
        foreach ([[200, '{"data":[{"id":1,"name":"张三"}],"message":"好"}'], [200, '[]'], [201, '{"id":9}'], [204, ''], [403, '{"message":"没有权限"}'], [404, '{"message":"没有"}'], [422, '{"message":"x","errors":{"a":["b"]}}'], [500, '{"message":"Server Error"}'], [502, '<html>502</html>'], [503, '{"message":"停机"}']] as [$status, $body]) {
            $res = $this->hit($method, $uri, $path, static fn () => Http::response($body, $status, ['Content-Type' => 'application/json']));
            $this->assertStringNotContainsString(trim(json_encode(self::RETRY), '"'), (string) $res->getContent());
            $seen[] = [$status, $res->status(), $res->headers->get('Content-Type'), $res->getContent()];
        }
        if ($dir = getenv('GWDOWN_DUMP')) {
            file_put_contents($dir.'/'.md5($method.$uri).'.json', json_encode([$method.' '.$uri, $seen], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    }
}
