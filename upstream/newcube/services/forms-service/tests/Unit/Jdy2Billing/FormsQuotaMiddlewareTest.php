<?php

namespace Tests\Unit\Jdy2Billing;

use App\Http\Middleware\Jdy2BillingFormsQuota;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（套餐钱包 C 包）：forms-service 新增记录的记录数拦截。
 * 记录数走缓存（真实环境数 MySQL 的 information_schema），测试里预置缓存值，不碰数据库。
 */
class FormsQuotaMiddlewareTest extends TestCase
{
    private const BASE = 'http://billing.test';

    private const DENY = ['code' => 'QUOTA_EXCEEDED', 'message' => '记录数已达上限', 'data' => [
        'meter' => 'max_records', 'name' => '记录数', 'limit' => 10, 'used' => 10, 'need' => 1, 'unit' => '条', 'can_overage' => false, 'upgrade_to' => 'BASIC',
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => self::BASE, 'jdy2_billing.token' => 't']);
    }

    private function send(): \Symfony\Component\HttpFoundation\Response
    {
        $req = Request::create('/api/v1/forms/instances', 'POST', ['definition_id' => 1]);
        $req->headers->set('X-Company-Id', '7');
        $req->headers->set('X-User-Id', '3');

        return (new Jdy2BillingFormsQuota)->handle($req, fn () => response()->json(['ok' => true], 201));
    }

    private function fake(int $limit): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => [
                'exempt' => false, 'enforce' => true, 'meters' => ['max_records' => ['type' => 'STOCK', 'limit' => $limit]], 'features' => [],
            ]]),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(self::DENY, 402),
        ]);
    }

    public function test_allows_under_limit_and_bumps_counter(): void
    {
        $this->fake(10);
        Cache::put('jdy2_billing:records:7', 5, 300);

        $this->assertSame(201, $this->send()->getStatusCode());
        $this->assertSame(6, (int) Cache::get('jdy2_billing:records:7'));
    }

    public function test_full_returns_billing_402_verbatim(): void
    {
        $this->fake(10);
        Cache::put('jdy2_billing:records:7', 10, 300);

        $res = $this->send();
        $this->assertSame(402, $res->getStatusCode());
        $this->assertSame(self::DENY, json_decode((string) $res->getContent(), true));
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/check') && $r['meter'] === 'max_records' && $r['current'] === 10);
    }

    public function test_billing_down_lets_single_record_through(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        Cache::put('jdy2_billing:records:7', 999999, 300);

        $this->assertSame(201, $this->send()->getStatusCode());
    }

    public function test_get_requests_are_not_checked(): void
    {
        Http::fake();
        $req = Request::create('/api/v1/forms/instances', 'GET');
        $req->headers->set('X-Company-Id', '7');
        $res = (new Jdy2BillingFormsQuota)->handle($req, fn () => response('ok'));

        $this->assertSame(200, $res->getStatusCode());
        Http::assertNothingSent();
    }
}
