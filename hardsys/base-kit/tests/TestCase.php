<?php

namespace Tests;

use App\Hs\Gate;
use App\Hs\Identity;
use App\Hs\IdentityVerifier;
use App\Hs\Manifest;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 业务测试基类（ai-locked）。用法：
 *   $this->actingAsHs(3, 'employee', [30])->getJson('/api/hazards')
 *   $this->fakePlatform(['3' => ['hazard.view' => 'dept']])   // 假装控制面返回的权限
 */
abstract class TestCase extends BaseTestCase
{
    protected ?Identity $hsIdentity = null;

    /** @var array<string, array<string, string>> user_id => permissions */
    protected array $fakePerms = [];

    /** @var (\Closure(Request): mixed)|null 优先于内置假数据的平台响应（模拟 scope 关闭、平台故障等） */
    protected ?\Closure $platformOverride = null;

    /** @var list<array<string, mixed>> 假平台收到的站内信（断言「整改通知发给了谁」用） */
    protected array $sentNotifications = [];

    /** @var list<array<string, mixed>> 假平台收到的审批发起 */
    protected array $startedApprovals = [];

    /** 让平台 SDK 的下一批调用按你给的闭包回（返回 null 则走内置假数据） */
    protected function platformRespond(\Closure $fn): static
    {
        $this->platformOverride = $fn;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform();
    }

    /** base-kit 自己的测试（tests/Hs）用固定的示例 manifest，不受业务 hardsys.json 影响 */
    protected function useFixtureManifest(): void
    {
        $this->app->instance(Manifest::class, new Manifest(__DIR__.'/Hs/fixtures/hardsys.json'));
        $this->app->forgetInstance(Gate::class);
        config(['hs.slug' => 'demo']);
    }

    /** @param list<int> $deptIds */
    protected function actingAsHs(int $userId, string $level = Identity::LEVEL_EMPLOYEE, array $deptIds = [], string $name = '测试用户', ?int $primaryDeptId = null): static
    {
        $this->hsIdentity = new Identity($userId, (int) config('hs.company_id'), $name, $level, $deptIds, $primaryDeptId ?? ($deptIds[0] ?? null));

        return $this;
    }

    /** 给某成员设定权限点 → 范围（模拟控制面角色映射） @param array<string, string> $perms */
    protected function grant(int $userId, array $perms): static
    {
        $this->fakePerms[(string) $userId] = $perms;

        return $this;
    }

    /** @param array<string, array<string, string>> $perms */
    protected function fakePlatform(array $perms = []): void
    {
        $this->fakePerms = $perms + $this->fakePerms;
        Http::fake(function (Request $r) {
            $url = $r->url();
            if ($this->platformOverride !== null && ($o = ($this->platformOverride)($r)) !== null) {
                return $o;
            }
            if (str_contains($url, '/internal/v1/perms/resolve')) {
                $uid = (string) ($r->data()['user_id'] ?? '');

                return Http::response(['user' => ['user_id' => (int) $uid], 'permissions' => (object) ($this->fakePerms[$uid] ?? []), 'ttl' => 60]);
            }
            if (str_contains($url, '/internal/v1/users')) {
                return Http::response(['items' => [
                    ['user_id' => 1, 'display_name' => '超管', 'level' => 'super_admin', 'primary_dept_id' => 10, 'dept_ids' => [10]],
                    ['user_id' => 3, 'display_name' => '安全员', 'level' => 'employee', 'primary_dept_id' => 30, 'dept_ids' => [30]],
                ]]);
            }
            if (str_contains($url, '/internal/v1/org/tree')) {
                return Http::response(['items' => [['id' => 10, 'name' => '总经办', 'children' => []], ['id' => 30, 'name' => '安环部', 'children' => []]]]);
            }
            if (str_contains($url, '/internal/v1/whoami')) {
                return Http::response(['system' => ['slug' => config('hs.slug'), 'company_id' => config('hs.company_id')]]);
            }
            // 公共能力（站内信 / 审批）：真实控制面在接上之前回 501；假平台默认按「已接上」回成功，业务测试想测容错就用 platformRespond 回 501
            if (str_contains($url, '/internal/v1/notify')) {
                $this->sentNotifications[] = $r->data();

                return Http::response(['id' => 'msg-'.count($this->sentNotifications)], 201);
            }
            if (str_contains($url, '/internal/v1/approvals/start')) {
                $this->startedApprovals[] = $r->data();

                return Http::response(['id' => 'apr-'.count($this->startedApprovals)], 201);
            }
            if (str_contains($url, '/internal/v1/approvals/tasks') && str_ends_with(parse_url($url, PHP_URL_PATH) ?: '', '/act')) {
                return Http::response(['ok' => true]);
            }
            if (str_contains($url, '/internal/v1/approvals/tasks')) {
                return Http::response(['items' => [], 'total' => 0, 'page' => 1, 'page_size' => 20]);
            }

            return Http::response(['code' => 'HS_NOT_FOUND', 'message' => 'fake platform: '.$url], 404);
        });
    }

    /** 覆盖 Laravel 的 call：自动给请求签上身份头 */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if ($this->hsIdentity !== null && ! isset($server['HTTP_X_HS_SIGN'])) {
            $fullUri = $this->prepareUrlForRequest($uri);
            $path = parse_url($fullUri, PHP_URL_PATH) ?: '/';
            $query = parse_url($fullUri, PHP_URL_QUERY);
            // GET 的 $parameters 会被拼进 query；签名要覆盖最终 URI
            if (strtoupper($method) === 'GET' && $parameters !== []) {
                $query = ($query ? $query.'&' : '').http_build_query($parameters);
            }
            $requestUri = $path.($query ? '?'.$query : '');
            $headers = app(IdentityVerifier::class)->headersFor($this->hsIdentity, $method, $requestUri);
            foreach ($headers as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
            }
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
