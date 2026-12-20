<?php

namespace Tests\Unit\Jdy2Billing;

use App\Jdy2Billing\BillingClient;
use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\BillingGate;
use App\Jdy2Billing\PendingUsage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（套餐钱包 C 包）：billing 客户端与判定的公共部分。
 * 这几个类在五个服务里是同一份，这里测全；其余服务只测各自的接入点。
 * billing 一律用 Http::fake，不连真服务。
 */
class BillingGateTest extends TestCase
{
    private const BASE = 'http://billing.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy2_billing.enabled' => true,
            'jdy2_billing.url' => self::BASE,
            'jdy2_billing.token' => 'test-token',
            'jdy2_billing.service_name' => 'company-service',
            'jdy2_billing.cache_ttl' => 60,
            'jdy2_billing.down_seconds' => 10,
        ]);
        @unlink(PendingUsage::path());
    }

    protected function tearDown(): void
    {
        @unlink(PendingUsage::path());
        parent::tearDown();
    }

    /** @param array<string, mixed> $meters */
    public static function ent(array $meters, array $extra = []): array
    {
        return ['code' => 'OK', 'message' => 'ok', 'data' => array_merge([
            'company_id' => 7, 'edition' => 'BASIC', 'status' => 'active', 'enforce' => true, 'exempt' => false,
            'overage_enabled' => false, 'meters' => $meters, 'features' => ['f_message_push' => 0, 'f_data_factory' => 1],
        ], $extra)];
    }

    public static function quotaBody(string $meter = 'max_employees'): array
    {
        return ['code' => 'QUOTA_EXCEEDED', 'message' => '成员数已达上限', 'data' => [
            'meter' => $meter, 'name' => '成员', 'limit' => 2, 'used' => 2, 'need' => 1, 'unit' => '人', 'can_overage' => false, 'upgrade_to' => 'PRO',
        ]];
    }

    public function test_unconfigured_falls_back_without_any_request(): void
    {
        config(['jdy2_billing.token' => '']);
        Http::fake();

        $this->assertNull(BillingGate::stock(7, 'max_employees', 100));
        $this->assertNull(BillingGate::consume(7, 'df_runs', 1, 'k1'));
        Http::assertNothingSent();
    }

    public function test_under_limit_allows_from_cached_snapshot_with_internal_headers(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_employees' => ['type' => 'STOCK', 'limit' => 10, 'used' => 0, 'unit' => '人']]))]);

        $this->assertTrue(BillingGate::stock(7, 'max_employees', 3));
        $this->assertTrue(BillingGate::stock(7, 'max_employees', 8));
        Http::assertSentCount(1); // 第二次走 60 秒缓存
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Billing-Internal-Token', 'test-token')
            && $r->hasHeader('X-Company-Id', '7')
            && $r->hasHeader('X-Service-Name', 'company-service'));
    }

    public function test_exempt_short_circuits_without_check(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_employees' => ['limit' => 1]], ['exempt' => true]))]);

        $this->assertTrue(BillingGate::stock(7, 'max_employees', 999));
        $this->assertSame(-1, BillingGate::effectiveLimit(7, 'max_employees'));
        Http::assertSentCount(1);
    }

    public function test_over_limit_passes_billing_402_body_through_unchanged(): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_employees' => ['limit' => 2]])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(self::quotaBody(), 402),
        ]);

        try {
            BillingGate::stock(7, 'max_employees', 2);
            $this->fail('expected BillingDenied');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame(self::quotaBody(), $e->body);
        }
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/check')
            && $r['meter'] === 'max_employees' && $r['qty'] === 1 && $r['current'] === 2);
    }

    public function test_denied_exception_renders_status_and_body_verbatim_through_laravel_handler(): void
    {
        Route::get('/_jdy2_billing_test', fn () => throw new BillingDenied(402, self::quotaBody()));

        $this->getJson('/_jdy2_billing_test')->assertStatus(402)->assertExactJson(self::quotaBody());
    }

    public function test_check_allowed_false_is_mapped_to_contract_error(): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_cube_systems' => ['limit' => 1]])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => [
                'allowed' => false, 'reason_code' => 'QUOTA_EXCEEDED', 'meter' => 'max_cube_systems', 'limit' => 1, 'used' => 1, 'need' => 1, 'upgrade_to' => 'BASIC',
            ]]),
        ]);

        try {
            BillingGate::stock(7, 'max_cube_systems', 1);
            $this->fail('expected BillingDenied');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame('QUOTA_EXCEEDED', $e->body['code']);
            $this->assertSame('BASIC', $e->body['data']['upgrade_to']);
            $this->assertArrayNotHasKey('allowed', $e->body['data']);
        }
    }

    public function test_check_allowed_true_overrides_local_snapshot(): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_records' => ['limit' => 5]])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['allowed' => true]]),
        ]);

        $this->assertTrue(BillingGate::stock(7, 'max_records', 5));
    }

    public function test_unreachable_falls_back_and_trips_breaker(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('Connection refused');
        });

        $this->assertNull(BillingGate::stock(7, 'max_employees', 1));
        $this->assertNull(BillingGate::effectiveLimit(7, 'max_employees'));
        $this->assertNull(BillingClient::entitlements(7));
        $this->assertSame(1, $calls); // 第一次连不上之后熔断，后面两次根本不发
    }

    public function test_server_error_falls_back(): void
    {
        Http::fake([self::BASE.'/*' => Http::response('oops', 502)]);

        $this->assertNull(BillingGate::stock(7, 'max_employees', 1));
    }

    public function test_wrong_token_403_is_not_treated_as_denial(): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_employees' => ['limit' => 1]])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(['code' => 'FORBIDDEN', 'message' => 'bad token'], 403),
        ]);

        $this->assertNull(BillingGate::stock(7, 'max_employees', 5));
    }

    public function test_per_meter_enforce_off_allows(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['max_employees' => ['limit' => 1, 'enforce' => false]]))]);

        $this->assertTrue(BillingGate::stock(7, 'max_employees', 5));
    }

    public function test_unknown_meter_falls_back(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent([]))]);

        $this->assertNull(BillingGate::stock(7, 'max_employees', 5));
    }

    public function test_reversed_cap_for_min_schedule_minutes(): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent(['df_min_schedule_minutes' => ['type' => 'CAP', 'limit' => 30]])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(self::quotaBody('df_min_schedule_minutes'), 402),
        ]);

        $this->assertTrue(BillingGate::cap(7, 'df_min_schedule_minutes', 60));
        $this->assertTrue(BillingGate::cap(7, 'df_min_schedule_minutes', 30));
        $this->expectException(BillingDenied::class);
        BillingGate::cap(7, 'df_min_schedule_minutes', 5);
    }

    public function test_feature_off_passes_403_through(): void
    {
        $body = ['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '未开通', 'data' => ['feature' => 'f_message_push', 'name' => '消息推送', 'upgrade_to' => 'BASIC']];
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(self::ent([])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response($body, 403),
        ]);

        $this->assertTrue(BillingGate::feature(7, 'f_data_factory'));
        try {
            BillingGate::feature(7, 'f_message_push');
            $this->fail('expected BillingDenied');
        } catch (BillingDenied $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame($body, $e->body);
        }
    }

    public function test_consume_commits_with_idempotency_key(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['charged_from' => ['plan' => 1], 'overage_cents' => 0]])]);

        $this->assertTrue(BillingGate::consume(7, 'df_runs', 1, 'df_run:abc', 3, ['ref_type' => 'df_flow', 'ref_id' => '9']));
        Http::assertSent(fn (Request $r) => $r['meter'] === 'df_runs' && $r['qty'] === 1 && $r['idempotency_key'] === 'df_run:abc'
            && $r['user_id'] === 3 && $r['ref_id'] === '9' && $r->hasHeader('X-User-Id', '3'));
    }

    public function test_consume_402_passes_through(): void
    {
        $body = self::quotaBody('df_runs');
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response($body, 402)]);

        try {
            BillingGate::consume(7, 'df_runs', 1, 'k');
            $this->fail('expected BillingDenied');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame($body, $e->body);
        }
    }

    public function test_consume_insufficient_balance_passes_through(): void
    {
        $body = ['code' => 'INSUFFICIENT_BALANCE', 'message' => '余额不足', 'data' => ['need_cents' => 6, 'balance_cents' => 0]];
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response($body, 402)]);

        $this->expectException(BillingDenied::class);
        BillingGate::consume(7, 'sms', 1, 'k');
    }

    public function test_consume_when_unreachable_allows_and_queues_then_flushes(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->assertNull(BillingGate::consume(7, 'df_runs', 1, 'df_run:1'));
        $this->assertNull(BillingGate::consume(7, 'df_runs', 1, 'df_run:2'));
        $lines = file(PendingUsage::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(2, $lines);
        $this->assertSame('df_run:1', json_decode($lines[0], true)['payload']['idempotency_key']);

        // billing 恢复
        cache()->forget('jdy2_billing:down');
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => []])]);
        $r = PendingUsage::flush();
        $this->assertSame(['sent' => 2, 'dropped' => 0, 'left' => 0], $r);
        $this->assertSame('', trim((string) file_get_contents(PendingUsage::path())));
        Http::assertSent(fn (Request $r) => $r['idempotency_key'] === 'df_run:2' && $r->hasHeader('X-Company-Id', '7'));
    }

    public function test_record_swallows_denial(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response(self::quotaBody('sms'), 402)]);

        BillingGate::record(7, 'sms', 1, 'k');
        $this->assertTrue(true);
    }

    public function test_record_commits_without_strict_and_consume_with_strict(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => []])]);

        BillingGate::record(7, 'sms', 1, 'sms:1');
        BillingGate::consume(7, 'messages', 2, 'push:1');
        Http::assertSent(fn (Request $r) => $r['idempotency_key'] === 'sms:1' && ! isset($r['strict']));
        Http::assertSent(fn (Request $r) => $r['idempotency_key'] === 'push:1' && $r['strict'] === true);
    }

    public function test_consume_denied_does_not_queue_but_record_never_throws(): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/commit' => Http::response(self::quotaBody('messages'), 402)]);
        try {
            BillingGate::consume(7, 'messages', 1, 'k1');
            $this->fail('expected BillingDenied');
        } catch (BillingDenied) {
        }
        BillingGate::record(7, 'sms', 1, 'k2');
        $this->assertFalse(is_file(PendingUsage::path()) && trim((string) file_get_contents(PendingUsage::path())) !== '');
    }

    public function test_validation_4xx_is_dropped_but_token_or_rate_limit_4xx_is_queued(): void
    {
        Http::fakeSequence(self::BASE.'/api/v1/internal/billing/commit')
            ->push(['code' => 'VALIDATION', 'message' => 'bad'], 422)
            ->push(['code' => 'FORBIDDEN', 'message' => 'bad token'], 403)
            ->push(['code' => 'TOO_MANY', 'message' => 'slow down'], 429);

        $this->assertNull(BillingGate::consume(7, 'df_runs', 1, 'v1'));
        BillingGate::record(7, 'sms', 1, 'v2');
        BillingGate::record(7, 'sms', 1, 'v3');
        $lines = file(PendingUsage::path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $keys = array_map(fn ($l) => json_decode($l, true)['payload']['idempotency_key'], $lines);
        $this->assertSame(['v2', 'v3'], $keys);

        // 补交时：仍是 429 → 留着；422 → 丢掉
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fakeSequence(self::BASE.'/api/v1/internal/billing/commit')
            ->push(['code' => 'VALIDATION', 'message' => 'bad'], 422)
            ->push(['code' => 'TOO_MANY', 'message' => 'slow down'], 429);
        $r = PendingUsage::flush();
        $this->assertSame(['sent' => 0, 'dropped' => 1, 'left' => 1], $r);
    }
}
