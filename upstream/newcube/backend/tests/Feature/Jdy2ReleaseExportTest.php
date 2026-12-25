<?php

namespace Tests\Feature;

use App\Domain\Menus\MenuAssemblyService;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 整包导出的网关部分（契约 product/67 §18.9、§18.10）。下游全部 Http::fake。跑法：--filter=Jdy2ReleaseExportTest */
class Jdy2ReleaseExportTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|export-test', 'Accept' => 'application/json'];

    private const P = '/api/v1/billing/release/exports';

    private const KEY = 'key-0123456789';

    /** @var list<ClientRequest> */
    private array $calls = [];

    /** @var array<string, mixed> 每类下游的回应：list / code / verify / start / part */
    private array $re = [];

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
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.billing_url' => 'http://billing.stub', 'atomic.billing_gateway_token' => 'gw-token-test', 'atomic.billing_internal_token' => 'int-token-test',
            'atomic.billing_enforce' => true, 'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_guard.internal_service_token' => 'svc-token-test',
        ]);
        $this->fake();
    }

    private string $identity = '企业超级管理员';

    private int $meStatus = 200;

    private function fake(string $identity = '企业超级管理员', array $re = []): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->flushHeaders();
        $this->calls = [];
        $this->identity = $identity;
        $this->meStatus = 200;
        $this->re = $re + ['list' => Http::response(['code' => 'OK', 'data' => ['can' => true, 'reason' => null, 'items' => []]])];
        $this->partialMock(MenuAssemblyService::class)->shouldReceive('assembleForCompany')->andReturn([]);
        Http::fake(function (ClientRequest $r) {
            $u = $r->url();
            if (str_contains($u, '/auth/me')) {
                return $this->meStatus !== 200 ? Http::response(['message' => 'x'], $this->meStatus) : Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => $this->identity, 'company_status' => 'active']);
            }
            if (str_contains($u, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => true, 'status' => 'expired']);
            }
            if (str_contains($u, '/entitlements/')) {
                return Http::response(['code' => 'OK', 'data' => ['exempt' => false, 'enforce' => true, 'features' => []]]);
            }
            $k = match (true) {
                str_ends_with($u, '/release-export/code') => 'code',
                str_ends_with($u, '/release-export/verify') => 'verify',
                str_contains($u, '/parts/') => 'part',
                str_ends_with($u, '/release/exports') => $r->method() === 'GET' ? 'list' : 'start',
                default => 'other',
            };
            if ($k !== 'other') {
                $this->calls[$k] = $r;
            }

            return $this->re[$k] ?? Http::response(['code' => 'OK', 'data' => []]);
        });
    }

    private function hit(string $m, string $path, array $body = [], array $h = [])
    {
        return $this->json($m, self::P.$path, $body, $h + self::AUTH);
    }

    private function range(string $range, array $h = [])
    {
        return $this->get(self::P.'/12/parts/1', ($range === '' ? [] : ['Range' => $range]) + $h + self::AUTH);
    }

    public function test_only_super_admin(): void
    {
        foreach (['管理员', '企业成员', ''] as $who) {
            $this->fake($who);
            foreach ([$this->hit('POST', '/code'), $this->hit('POST', '', ['verify_code' => '123456'], ['Idempotency-Key' => self::KEY]), $this->range('bytes=0-9')] as $r) {
                $r->assertStatus(403)->assertJson(['code' => 'EXPORT_FORBIDDEN']);
            }
            $this->assertSame([], $this->calls, '一个下游都不问');
        }
        $this->fake();
        $this->json('POST', self::P.'/code')->assertStatus(401);
        $this->get(self::P.'/12/parts/1', ['Range' => 'bytes=0-9', 'Accept' => 'application/json'])->assertStatus(401);
        $this->assertSame([], $this->calls);
    }

    public function test_code_asks_billing_first_and_never_takes_mobile_from_page(): void
    {
        foreach (['EXPORT_RUNNING' => 409, 'EXPORT_LIMIT' => 429, 'EXPORT_NOT_NEEDED' => 409, 'COMPANY_RELEASED' => 410, 'EXPORT_FORBIDDEN' => 403] as $reason => $status) {
            $this->fake(re: ['list' => Http::response(['code' => 'OK', 'data' => ['can' => false, 'reason' => $reason]])]);
            $r = $this->hit('POST', '/code')->assertStatus($status)->assertJson(['code' => $reason]);
            $this->assertNotSame('', (string) $r->json('message'));
            $this->assertArrayNotHasKey('code', $this->calls, $reason.'：不能发短信');
        }
        foreach ([[['data' => ['can' => 'true']], 409], [['data' => null], 409], ['<html>', 409]] as [$body, $st]) {
            $this->fake(re: ['list' => Http::response($body)]);
            $this->hit('POST', '/code')->assertStatus($st);
            $this->assertArrayNotHasKey('code', $this->calls);
        }
        $this->fake(re: ['list' => Http::response(['code' => 'HTTP_404', 'message' => 'x'], 404)]);
        $this->hit('POST', '/code')->assertStatus(404);
        $this->assertArrayNotHasKey('code', $this->calls);

        $this->fake(re: ['code' => Http::response(['code' => 'OK', 'data' => ['mobile_masked' => '1**', 'resend_in' => 60]])]);
        $this->hit('POST', '/code', ['mobile' => '999', 'user_id' => 77, 'company_id' => 88])->assertOk()->assertJsonPath('data.resend_in', 60);
        $this->assertSame(['user_id' => 5, 'company_id' => 12], array_slice($this->calls['code']->data(), 0, 2));
        $this->assertArrayNotHasKey('mobile', $this->calls['code']->data());
        $this->assertSame(['svc-token-test'], $this->calls['code']->header('X-Internal-Service-Token'));
    }

    public function test_code_failures(): void
    {
        $this->fake(re: ['code' => Http::response(['code' => 'SMS_TOO_FREQUENT', 'data' => ['retry_after' => 42]], 429, ['Retry-After' => '42'])]);
        $this->hit('POST', '/code')->assertStatus(429)->assertHeader('Retry-After', '42')->assertJsonPath('data.retry_after', 42);
        $this->fake(re: ['code' => Http::response(['code' => 'EXPORT_VERIFY_UNAVAILABLE', 'data' => ['reason' => 'NO_MOBILE']], 503)]);
        $this->hit('POST', '/code')->assertStatus(503)->assertJsonPath('data.reason', 'NO_MOBILE');
        foreach ([Http::response('<html>', 502), Http::response(['message' => 'x'], 500), Http::failedConnection(), Http::response(['code' => 'X'], 404)] as $bad) {
            $this->fake(re: ['code' => $bad]);
            $this->hit('POST', '/code')->assertStatus(503)->assertJson(['code' => 'EXPORT_VERIFY_UNAVAILABLE']);
        }
        $this->fake();
        config(['jdy2_guard.internal_service_token' => '']);
        $this->hit('POST', '/code')->assertStatus(503);
        $this->assertArrayNotHasKey('code', $this->calls, '没配口令就不去问');
    }

    public function test_start_needs_verified_code(): void
    {
        $h = ['Idempotency-Key' => self::KEY];
        foreach ([[], ['Idempotency-Key' => 'short'], ['Idempotency-Key' => str_repeat('a', 81)], ['Idempotency-Key' => 'has space here']] as $bad) {
            $this->fake();
            $this->hit('POST', '', ['verify_code' => '123456'], $bad)->assertStatus(422)->assertJson(['code' => 'IDEMPOTENCY_KEY_REQUIRED']);
            $this->assertSame([], $this->calls);
        }
        foreach ([[], ['verify_code' => ''], ['verify_code' => 123456], ['verify_code' => ['1']], ['verify_code' => '12ab56'], ['verify_code' => "123456\n"]] as $b) {
            $this->fake();
            // 自己带「已验证」标记也没用
            $r = $this->hit('POST', '', $b, $h + ['X-Release-Export-Verified' => '1']);
            if ($b === ['verify_code' => "123456\n"] && $r->status() !== 428) {
                $this->assertSame('123456', $this->calls['verify']->data()['code'], '换行被框架去掉了');

                continue;
            }
            $r->assertStatus(428)->assertJson(['code' => 'EXPORT_VERIFY_REQUIRED']);
            $this->assertSame([], $this->calls);
        }
        $not = [
            [Http::response(['code' => 'SMS_CODE_INVALID', 'message' => '验证码不对'], 422), 428], [Http::response(['code' => 'SMS_CODE_ATTEMPTS_EXCEEDED'], 429, ['Retry-After' => '60']), 429],
            [Http::response(['code' => 'EXPORT_FORBIDDEN'], 403), 403], [Http::response(['code' => 'OK', 'data' => ['verified' => 'true']]), 503], [Http::response(['code' => 'OK']), 503],
            [Http::response(['data' => ['verified' => true]], 500), 503], [Http::response('ok'), 503], [Http::failedConnection(), 503], [Http::response('', 204), 503],
        ];
        foreach ($not as $i => [$resp, $st]) {
            $this->fake(re: ['verify' => $resp]);
            $r = $this->hit('POST', '', ['verify_code' => '123456'], $h + ['X-Release-Export-Verified' => '1']);
            $this->assertSame($st, $r->status(), "第 $i 种");
            $this->assertArrayNotHasKey('start', $this->calls, "第 $i 种：没通过就不能转给 billing");
        }
    }

    public function test_start_forwards_clean_headers(): void
    {
        $this->fake(re: ['verify' => Http::response(['code' => 'OK', 'data' => ['verified' => true]]), 'start' => Http::response(['code' => 'OK', 'data' => ['id' => 12, 'status' => 'QUEUED']], 202)]);
        $this->hit('POST', '', ['verify_code' => '123456', 'company_id' => 99], ['Idempotency-Key' => self::KEY, 'X-Company-Id' => '99', 'X-Platform-Admin' => '1', 'X-Release-Export-Verified' => '0'])->assertStatus(202)->assertJsonPath('data.id', 12);
        $this->assertSame(['123456', self::KEY], [$this->calls['verify']->data()['code'], $this->calls['verify']->data()['idempotency_key']]);
        $s = $this->calls['start'];
        foreach (['X-Release-Export-Verified' => '1', 'Idempotency-Key' => self::KEY, 'X-Company-Id' => '12', 'X-User-Id' => '5', 'X-Company-Role' => 'super_admin', 'X-Platform-Admin' => '0', 'X-Billing-Gateway-Token' => 'gw-token-test'] as $k => $v) {
            $this->assertSame([$v], $s->header($k), $k);
        }
        $this->assertSame('{}', $s->body(), '验证码不转给 billing');
        $this->assertFalse($s->hasHeader('Authorization'));
        foreach ([[Http::response(['code' => 'EXPORT_RUNNING'], 409), 409], [Http::response('<html>', 502), 503], [Http::failedConnection(), 503]] as [$resp, $st]) {
            $this->fake(re: ['verify' => Http::response(['data' => ['verified' => true]]), 'start' => $resp]);
            $this->hit('POST', '', ['verify_code' => '123456'], ['Idempotency-Key' => self::KEY])->assertStatus($st);
        }
    }

    public function test_generic_forward_never_sends_verified_mark(): void
    {
        $this->hit('POST', '/12/cancel', [], ['X-Release-Export-Verified' => '1', 'Idempotency-Key' => self::KEY])->assertOk();
        $this->fake();
        foreach (['//', '/./'] as $odd) {
            $this->json('POST', '/api/v1/billing/release'.$odd.'exports', ['verify_code' => '1'], ['X-Release-Export-Verified' => '1'] + self::AUTH);
            foreach (Http::recorded() as [$req]) {
                $this->assertFalse($req->hasHeader('X-Release-Export-Verified'), $odd);
            }
        }
    }

    public function test_range_rules(): void
    {
        foreach (['', 'bytes=0-', 'bytes=-5', 'bytes=0-8388608', 'bytes=5-4', 'bytes=0-1,3-4', 'items=0-1', 'bytes=0-1 ,', 'bytes=0-99999999999999999999'] as $bad) {
            $this->fake();
            $this->range($bad)->assertStatus(416)->assertJson(['code' => 'RANGE_NOT_SATISFIABLE']);
            $this->assertSame([], $this->calls, $bad);
        }
        foreach (['/12/PARTS/1', '//12/parts/1', '/12//parts/1', '/0/parts/1', '/12/parts/0', '/12/parts/1/x', '/abc/parts/1'] as $odd) {
            $this->fake();
            $this->get(self::P.$odd, ['Range' => 'bytes=0-9'] + self::AUTH)->assertStatus(404);
            $this->assertArrayNotHasKey('part', $this->calls, $odd.'：不能走普通转发把整卷读进内存');
        }
        $this->call('HEAD', self::P.'/12/parts/1', server: ['HTTP_AUTHORIZATION' => self::AUTH['Authorization'], 'HTTP_RANGE' => 'bytes=0-9'])->assertStatus(405);
    }

    public function test_part_streams_exact_bytes(): void
    {
        $data = random_bytes(200000);
        $h = ['Content-Range' => 'bytes 100-200099/900000', 'Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename=a.zip', 'ETag' => '"abc"', 'Cache-Control' => 'public, max-age=99', 'Set-Cookie' => 'x=1', 'X-Secret' => 's'];
        $this->fake(re: ['part' => Http::response($data, 206, $h)]);
        $r = $this->range('bytes=100-200099', ['X-Company-Id' => '99'])->assertStatus(206);
        $this->assertSame(md5($data), md5($r->streamedContent()));
        $r->assertHeader('Content-Range', 'bytes 100-200099/900000')->assertHeader('Content-Length', '200000')->assertHeader('Accept-Ranges', 'bytes')->assertHeader('ETag', '"abc"');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', $r->headers->get('Cache-Control'));
        $this->assertNull($r->headers->get('X-Secret'));
        $this->assertStringNotContainsString('x=1', (string) $r->headers->get('Set-Cookie'));
        $this->assertSame([['bytes=100-200099'], ['12']], [$this->calls['part']->header('Range'), $this->calls['part']->header('X-Company-Id')]);
        $this->assertStringEndsWith('/exports/12/parts/1', $this->calls['part']->url());
        // 最后一段比要的短：按实际长度
        $this->fake(re: ['part' => Http::response('abc', 206, ['Content-Range' => 'bytes 10-12/13'])]);
        $r = $this->range('bytes=10-999')->assertStatus(206)->assertHeader('Content-Length', '3');
        $this->assertSame('abc', $r->streamedContent());
    }

    /** 下到一半被撤权、冻结、退出登录：下一段就断，不等 15 秒的身份缓存 */
    public function test_revoked_in_the_middle_stops_next_part(): void
    {
        config(['jdy2_guard.me_cache_ttl' => 15, 'jdy2_guard.me_negative_ttl' => 10]);
        $ok = ['part' => Http::response('0123456789', 206, ['Content-Range' => 'bytes 0-9/100'])];
        foreach ([['企业成员', 200, 403, 'EXPORT_FORBIDDEN'], ['管理员', 200, 403, 'EXPORT_FORBIDDEN'], ['企业超级管理员', 401, 401, null], ['企业超级管理员', 403, 403, null]] as [$to, $me, $st, $code]) {
            $this->fake(re: $ok);
            $this->range('bytes=0-9')->assertStatus(206)->streamedContent();
            $this->identity = $to;
            $this->meStatus = $me;
            unset($this->calls['part']);
            $r = $this->range('bytes=10-19')->assertStatus($st);
            $code === null || $r->assertJson(['code' => $code]);
            $this->assertArrayNotHasKey('part', $this->calls, '第二段不能到 billing');
            $this->hit('POST', '/code')->assertStatus($st);
            $this->hit('POST', '', ['verify_code' => '123456'], ['Idempotency-Key' => self::KEY])->assertStatus($st);
            $this->assertSame([], $this->calls);
        }
        // 别的接口照旧用缓存
        $this->fake();
        $this->json('GET', '/api/v1/billing/overview', [], self::AUTH);
        $this->json('GET', '/api/v1/billing/overview', [], self::AUTH);
        $this->assertSame(1, count(Http::recorded(static fn ($r) => str_contains($r->url(), '/auth/me'))));
    }

    /** 开关从开到关：billing 回 404，网关原样回、不缓存；重新打开后同一个地址又能下 */
    public function test_switch_off_then_on(): void
    {
        $part = static fn () => Http::response('0123456789', 206, ['Content-Range' => 'bytes 0-9/10']); // 每次新的一份，读完就关了
        $this->fake(re: ['part' => $part()]);
        $this->range('bytes=0-9')->assertStatus(206)->streamedContent();
        $this->re['part'] = Http::response(['code' => 'NOT_FOUND', 'message' => '没有这个功能'], 404);
        $r = $this->range('bytes=0-9')->assertStatus(404);
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->re['part'] = $part();
        $this->assertSame('0123456789', $this->range('bytes=0-9')->assertStatus(206)->streamedContent());
    }

    public function test_part_bad_upstream(): void
    {
        $cases = [[Http::response('整卷', 200), 502], [Http::response('x', 206), 502], [Http::response('x', 206, ['Content-Range' => 'bytes 5-9/10']), 502], [Http::response('x', 206, ['Content-Range' => 'bytes 0-10/20']), 502],
            [Http::response(['code' => 'EXPORT_EXPIRED'], 410), 410], [Http::response(['code' => 'HTTP_404'], 404), 404], [Http::response(['code' => 'RANGE_NOT_SATISFIABLE'], 416, ['Content-Range' => 'bytes */5']), 416], [Http::response('<html>', 502), 503], [Http::failedConnection(), 503]];
        foreach ($cases as $i => [$resp, $st]) {
            $this->fake(re: ['part' => $resp]);
            foreach ([1, 2, 3] as $n) { // 连着三次：出错也要把下载位还回来
                $this->assertSame($st, $this->range('bytes=0-9')->status(), "第 $i 种 第 $n 次");
            }
        }
    }

    public function test_parallel_and_rate_limit(): void
    {
        $this->fake(re: ['part' => Http::response('0123456789', 206, ['Content-Range' => 'bytes 0-9/10'])]);
        $a = $this->range('bytes=0-9')->assertStatus(206); // 没读完，占着位
        $b = $this->range('bytes=0-9')->assertStatus(206);
        $this->range('bytes=0-9')->assertStatus(429)->assertHeader('Retry-After', '3')->assertJson(['code' => 'EXPORT_DOWNLOAD_BUSY']);
        $a->streamedContent();
        $this->range('bytes=0-9')->assertStatus(206)->streamedContent();
        $b->streamedContent();
        for ($i = 4; $i < 120; $i++) {
            $r = $this->range('bytes=0-9')->assertStatus(206);
            $r->streamedContent();
        }
        $r = $this->range('bytes=0-9')->assertStatus(429);
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
    }
}
