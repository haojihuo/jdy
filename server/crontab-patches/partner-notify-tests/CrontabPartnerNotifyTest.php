<?php
/**
 * jdy2（合作伙伴 I 包）：crontab 侧 configs/jdy2_partner_notify.php 的测试。不连库、不连 MQTT（$GLOBALS 注入假的写库 / 推送）。
 * 跑法：vendor/bin/phpunit server/crontab-patches/partner-notify-tests/CrontabPartnerNotifyTest.php（任一带 phpunit 的 vendor 都行）。
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/partner-notify-files/configs/jdy2_partner_notify.php';

class CrontabPartnerNotifyTest extends TestCase
{
    private string $dir;

    /** @var list<array> */
    private array $inserted = [];

    /** @var list<array> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jdy2-partner-notify-' . uniqid();
        $GLOBALS['jdy2_partner_notify_config_override'] = ['token' => 'tok', 'runtime_dir' => $this->dir];
        $this->inserted = [];
        $this->published = [];
        $GLOBALS['jdy2_partner_notify_inserter'] = function (array $meta) {
            $this->inserted[] = $meta;
            return 100 + count($this->inserted);
        };
        $GLOBALS['jdy2_partner_notify_publisher'] = function ($adminid, array $payload) {
            $this->published[] = [$adminid, $payload];
            return true;
        };
        // 不该被调用：站内信不计 billing messages
        $GLOBALS['jdy2_billing_transport'] = function () {
            throw new RuntimeException('billing must not be called');
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['jdy2_partner_notify_config_override'], $GLOBALS['jdy2_partner_notify_inserter'],
            $GLOBALS['jdy2_partner_notify_publisher'], $GLOBALS['jdy2_billing_transport']);
        if (is_dir($this->dir)) {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
    }

    private function call(array $body, array $headers = ['X-Jdy2-Notify-Token' => 'tok'], string $method = 'POST', array $query = []): array
    {
        $server = ['REQUEST_METHOD' => $method];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        return jdy2_partner_notify_handle($server, json_encode($body), $query);
    }

    private function body(array $over = []): array
    {
        return $over + ['company_id' => 12, 'user_id' => 5, 'title' => '合作请求', 'content' => "某企业向你发起合作\n请 24 小时内答复", 'link' => '/partner-center/customers?id=3'];
    }

    public function test_token_required(): void
    {
        $this->assertSame(403, $this->call($this->body(), [])[0]);
        $this->assertSame(403, $this->call($this->body(), ['X-Jdy2-Notify-Token' => 'bad'])[0]);
        $GLOBALS['jdy2_partner_notify_config_override'] = ['token' => '', 'runtime_dir' => $this->dir];
        $this->assertSame(403, $this->call($this->body(), ['X-Jdy2-Notify-Token' => ''])[0]);
        $this->assertSame([], $this->inserted);
    }

    public function test_internal_service_token_also_accepted(): void
    {
        $GLOBALS['jdy2_partner_notify_config_override'] = ['token' => 'tok', 'internal_token' => 'ist', 'runtime_dir' => $this->dir];
        $this->assertSame(200, $this->call($this->body(), ['X-Internal-Service-Token' => 'ist'])[0]);
        $this->assertSame(403, $this->call($this->body(), ['X-Internal-Service-Token' => 'bad'])[0]);
        // 公共口令没配置时，空值不能放行
        $GLOBALS['jdy2_partner_notify_config_override'] = ['token' => 'tok', 'internal_token' => '', 'runtime_dir' => $this->dir];
        $this->assertSame(403, $this->call($this->body(), ['X-Internal-Service-Token' => ''])[0]);
        $this->assertCount(1, $this->inserted);
    }

    public function test_public_proxy_requests_are_404(): void
    {
        foreach (['X-Forwarded-Prefix' => '/crontab', 'X-Forwarded-For' => '1.2.3.4', 'X-Real-Ip' => '1.2.3.4'] as $h => $v) {
            $r = $this->call($this->body(), ['X-Jdy2-Notify-Token' => 'tok', $h => $v]);
            $this->assertSame(404, $r[0], $h);
        }
        $this->assertSame([], $this->inserted);
    }

    public function test_inserts_into_platform_inbox_scoped_to_company(): void
    {
        [$status, $out] = $this->call($this->body());
        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'id' => '0_101', 'mqtt' => true], $out);
        $m = $this->inserted[0];
        $this->assertSame('5', $m['adminid']);
        $this->assertSame(0, $m['cid']);
        $this->assertSame(12, $m['viewCid']);
        $this->assertSame('合作伙伴', $m['source']);
        $this->assertSame('/partner-center/customers?id=3', $m['actionUrl']);
        $this->assertStringContainsString("\n", $m['content']);   // 正文保留换行
        $this->assertSame('5', $this->published[0][0]);
        $this->assertSame('0_101', $this->published[0][1]['id']);
    }

    public function test_natural_person_company_zero_allowed(): void
    {
        [$status] = $this->call($this->body(['company_id' => null]));
        $this->assertSame(200, $status);
        $this->assertSame(0, $this->inserted[0]['viewCid']);
    }

    public function test_validation(): void
    {
        $this->assertSame(400, $this->call($this->body(['user_id' => 0]))[0]);
        $this->assertSame(400, $this->call($this->body(['user_id' => '5abc']))[0]);
        $this->assertSame(400, $this->call($this->body(['company_id' => -1]))[0]);
        $this->assertSame(400, $this->call($this->body(['title' => '']))[0]);
        $this->assertSame(400, $this->call($this->body(['link' => 'https://evil.example/x']))[0]);
        $this->assertSame(400, $this->call($this->body(['link' => '//evil.example/x']))[0]);
        $this->assertSame(400, $this->call($this->body(['link' => "/a\nb"]))[0]);
        $this->assertSame(405, $this->call($this->body(), ['X-Jdy2-Notify-Token' => 'tok'], 'GET')[0]);
        $this->assertSame([], $this->inserted);
        // 标题里的控制字符去掉、超长截断
        $this->call($this->body(['title' => "a\x01b" . str_repeat('字', 200)]));
        $this->assertSame(100, mb_strlen($this->inserted[0]['title']));
        $this->assertStringStartsWith('ab', $this->inserted[0]['title']);
    }

    public function test_idempotency_key_dedupes(): void
    {
        $a = $this->call($this->body(['idempotency_key' => 'outbox-1']));
        $b = $this->call($this->body(['idempotency_key' => 'outbox-1']));
        $this->assertSame(200, $b[0]);
        $this->assertTrue($b[1]['duplicate']);
        $this->assertSame($a[1]['id'], $b[1]['id']);
        $this->assertCount(1, $this->inserted);
        $this->call($this->body(['idempotency_key' => 'outbox-2']));
        $this->assertCount(2, $this->inserted);
    }

    public function test_mqtt_failure_is_not_failure_and_insert_failure_is_500(): void
    {
        $GLOBALS['jdy2_partner_notify_publisher'] = function () {
            throw new RuntimeException('mqtt down');
        };
        [$s, $o] = $this->call($this->body());
        $this->assertSame(200, $s);
        $this->assertFalse($o['mqtt']);

        $GLOBALS['jdy2_partner_notify_inserter'] = function () {
            throw new PDOException('db down');
        };
        $this->assertSame(500, $this->call($this->body())[0]);
    }

    public function test_ping(): void
    {
        $this->assertSame([200, ['ok' => true, 'ping' => true]], $this->call([], ['X-Jdy2-Notify-Token' => 'tok'], 'GET', ['ping' => '1']));
        $this->assertSame(403, $this->call([], [], 'GET', ['ping' => '1'])[0]);
    }
}
