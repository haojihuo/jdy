<?php
/**
 * jdy2（套餐钱包 C 包）：crontab 侧 configs/jdy2_billing.php 的测试。不连真 billing（$GLOBALS['jdy2_billing_transport'] 假装）。
 * 跑法：vendor/bin/phpunit server/crontab-patches/billing-tests/CrontabBillingTest.php（任一带 phpunit 的 vendor 都行，不依赖框架）。
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/billing-files/configs/jdy2_billing.php';

class CrontabBillingTest extends TestCase
{
    private string $dir;

    /** @var list<array> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jdy2-billing-ct-' . uniqid();
        $GLOBALS['jdy2_billing_config_override'] = ['url' => 'http://billing.test', 'token' => 't', 'runtime_dir' => $this->dir];
        $this->calls = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['jdy2_billing_transport'], $GLOBALS['jdy2_billing_config_override']);
        if (is_dir($this->dir)) {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
    }

    /** @param array<string, array{0:int,1:mixed}|null> $routes 路径后缀 => [status, body] / null（连不上） */
    private function fake(array $routes): void
    {
        $this->calls = [];
        $GLOBALS['jdy2_billing_transport'] = function ($method, $url, $headers, $payload) use ($routes) {
            $this->calls[] = compact('method', 'url', 'headers', 'payload');
            foreach ($routes as $suffix => $r) {
                if (substr($url, -strlen($suffix)) === $suffix) {
                    return $r === null ? null : [$r[0], json_encode($r[1])];
                }
            }
            return null;
        };
    }

    private function ent(array $meters, array $features, bool $exempt = false): array
    {
        return [200, ['code' => 'OK', 'message' => 'ok', 'data' => ['exempt' => $exempt, 'enforce' => true, 'meters' => $meters, 'features' => $features]]];
    }

    private function company(int $count): object
    {
        return new class($count) {
            public function __construct(private int $n) {}
            public function gettablebysql($sql) { return [['c' => $this->n]]; }
        };
    }

    public function test_unconfigured_allows_without_request(): void
    {
        $GLOBALS['jdy2_billing_config_override'] = ['token' => '', 'runtime_dir' => $this->dir];
        $this->fake([]);
        $this->assertNull(jdy2_billing_guard_new_task(7, $this->company(999)));
        $this->assertNull(jdy2_billing_consume(7, 'messages', 5, 'k'));
        $this->assertSame([], $this->calls);
    }

    public function test_feature_off_returns_billing_403_verbatim(): void
    {
        $deny = ['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '未开通', 'data' => ['feature' => 'f_message_push', 'upgrade_to' => 'BASIC']];
        $this->fake(['/entitlements/7' => $this->ent(['crontab_tasks' => ['limit' => 2]], ['f_message_push' => 0]), '/check' => [403, $deny]]);
        $this->assertSame(['status' => 403, 'body' => $deny], jdy2_billing_guard_new_task(7, $this->company(0)));
        $this->assertContains('X-Billing-Internal-Token: t', $this->calls[0]['headers']);
        $this->assertContains('X-Service-Name: crontab', $this->calls[0]['headers']);
    }

    public function test_task_count_full_returns_402_and_entitlements_are_cached(): void
    {
        $deny = ['code' => 'QUOTA_EXCEEDED', 'message' => '任务数已满', 'data' => ['meter' => 'crontab_tasks', 'limit' => 2]];
        $this->fake(['/entitlements/7' => $this->ent(['crontab_tasks' => ['limit' => 2]], ['f_message_push' => 1]), '/check' => [402, $deny]]);
        $this->assertNull(jdy2_billing_guard_new_task(7, $this->company(1)));
        $this->assertSame(['status' => 402, 'body' => $deny], jdy2_billing_guard_new_task(7, $this->company(2)));
        $entCalls = array_filter($this->calls, fn ($c) => str_ends_with($c['url'], '/entitlements/7'));
        $this->assertCount(1, $entCalls);
        $check = end($this->calls);
        $this->assertSame(['meter' => 'crontab_tasks', 'qty' => 1, 'current' => 2], $check['payload']);
    }

    public function test_exempt_allows(): void
    {
        $this->fake(['/entitlements/7' => $this->ent(['crontab_tasks' => ['limit' => 0]], ['f_message_push' => 0], true)]);
        $this->assertNull(jdy2_billing_guard_new_task(7, $this->company(50)));
    }

    public function test_messages_consume_402_and_ok(): void
    {
        $deny = ['code' => 'QUOTA_EXCEEDED', 'message' => '消息用完', 'data' => ['meter' => 'messages']];
        $this->fake(['/commit' => [402, $deny]]);
        $this->assertSame(['status' => 402, 'body' => $deny], jdy2_billing_consume(7, 'messages', 3, 'cron:7:1:0:202612070101'));
        $this->assertSame(['meter' => 'messages', 'qty' => 3, 'idempotency_key' => 'cron:7:1:0:202612070101', 'strict' => true], $this->calls[0]['payload']);

        $this->fake(['/commit' => [200, ['code' => 'OK', 'message' => 'ok', 'data' => []]]]);
        $this->assertNull(jdy2_billing_consume(7, 'messages', 3, 'k2'));
    }

    public function test_unreachable_allows_queues_and_flushes_later(): void
    {
        $this->fake(['/commit' => null]);
        $this->assertNull(jdy2_billing_consume(7, 'messages', 4, 'k1'));
        $this->assertNull(jdy2_billing_guard_new_task(7, $this->company(99))); // 熔断中：放行
        $this->assertStringContainsString('"idempotency_key":"k1"', (string) file_get_contents($this->dir . '/pending.jsonl'));

        @unlink($this->dir . '/down');
        $this->fake(['/commit' => [200, ['code' => 'OK', 'message' => 'ok', 'data' => []]]]);
        $this->assertNull(jdy2_billing_consume(7, 'messages', 1, 'k2'));
        $this->assertSame('', trim((string) file_get_contents($this->dir . '/pending.jsonl')));
        $this->assertCount(2, $this->calls); // k2 + 补交 k1
    }

    public function test_check_allowed_false_maps_to_contract_error(): void
    {
        $this->fake(['/entitlements/7' => $this->ent(['crontab_tasks' => ['limit' => 1]], ['f_message_push' => 1]),
            '/check' => [200, ['code' => 'OK', 'message' => 'ok', 'data' => ['allowed' => false, 'reason_code' => 'QUOTA_EXCEEDED', 'limit' => 1]]]]);
        $r = jdy2_billing_guard_new_task(7, $this->company(1));
        $this->assertSame(402, $r['status']);
        $this->assertSame('QUOTA_EXCEEDED', $r['body']['code']);
        $this->assertSame(['limit' => 1], $r['body']['data']);
    }

    public function test_charge_keys_are_stable_across_retries(): void
    {
        $a = jdy2_billing_push_key(7, '12', ['u2', 'u1'], ['title' => 't'], 'hello');
        $b = jdy2_billing_push_key(7, '12', ['u1', 'u2'], ['title' => 't'], 'hello');
        $this->assertSame($a, $b);
        $this->assertStringStartsWith('push:7:12:c:', $a);
        $this->assertNotSame($a, jdy2_billing_push_key(7, '12', ['u1', 'u2'], ['title' => 't'], 'hello again'));
        $this->assertSame(
            jdy2_billing_push_key(7, '12', ['u1'], ['request_id' => 'abc'], 'x'),
            jdy2_billing_push_key(7, '12', ['u1'], ['request_id' => 'abc'], 'y')
        );

        // 表单提醒作业：只看作业号，跑几次、什么时候跑都是同一个键
        $this->assertSame('cron:7:12:job:99', jdy2_billing_cron_key(7, '12', 99, 1000));
        $this->assertSame('cron:7:12:job:99', jdy2_billing_cron_key(7, '12', 99, 999999));
        $this->assertStringStartsWith('cron:7:12:2', jdy2_billing_cron_key(7, '12', 0));
    }

    public function test_validation_4xx_dropped_but_token_or_rate_limit_4xx_queued(): void
    {
        $this->fake(['/commit' => [422, ['code' => 'VALIDATION', 'message' => 'bad']]]);
        $this->assertNull(jdy2_billing_consume(7, 'messages', 1, 'v1'));
        $this->assertFalse(is_file($this->dir . '/pending.jsonl'));

        $this->fake(['/commit' => [429, ['code' => 'TOO_MANY', 'message' => 'slow']]]);
        $this->assertNull(jdy2_billing_consume(7, 'messages', 1, 'v2'));
        $pending = (string) file_get_contents($this->dir . '/pending.jsonl');
        $this->assertStringContainsString('"idempotency_key":"v2"', $pending);
        $this->assertStringNotContainsString('strict', $pending);

        // 补交仍是 429：留着；恢复后补上
        $this->fake(['/commit' => [429, ['code' => 'TOO_MANY', 'message' => 'slow']]]);
        $this->assertSame(0, jdy2_billing_flush_pending());
        $this->assertStringContainsString('"v2"', (string) file_get_contents($this->dir . '/pending.jsonl'));
        $this->fake(['/commit' => [200, ['code' => 'OK', 'message' => 'ok', 'data' => []]]]);
        $this->assertSame(1, jdy2_billing_flush_pending());
        $this->assertSame('', trim((string) file_get_contents($this->dir . '/pending.jsonl')));
    }
}
