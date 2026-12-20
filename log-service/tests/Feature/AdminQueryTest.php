<?php

namespace Tests\Feature;

use App\Log\Sanitizer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $now = time();
        $recs = [];
        for ($i = 0; $i < 5; $i++) {
            $recs[] = ['kind' => 'login', 'source_id' => 'l'.$i, 'at' => gmdate('Y-m-d\TH:i:s\Z', $now - 3600 * $i), 'company_id' => $i < 3 ? 5 : 6,
                'user_id' => 10 + $i, 'result' => $i === 1 ? 'fail' : 'success', 'event' => 'login', 'method' => 'password',
                'ip' => '10.0.0.'.$i, 'account_masked' => '138****000'.$i, 'account_hash' => Sanitizer::accountHash('1380000000'.$i, 'test-log-hash-key')];
        }
        $recs[] = ['kind' => 'login', 'source_id' => 'old', 'at' => gmdate('Y-m-d\TH:i:s\Z', $now - 86400 * 20), 'company_id' => 5, 'result' => 'success'];
        $recs[] = ['kind' => 'audit', 'source_id' => 'a1', 'company_id' => 5, 'actor_user_id' => 10, 'module' => 'form', 'action' => 'form.design.save', 'result' => 'success', 'side' => 'tenant', 'diff' => ['name' => '新名字']];
        $recs[] = ['kind' => 'audit', 'source_id' => 'a2', 'company_id' => 6, 'actor_user_id' => 900, 'module' => 'customer', 'action' => 'customer.suspend', 'result' => 'denied', 'side' => 'platform', 'level' => 3];
        $recs[] = ['kind' => 'event', 'source_id' => 'e1', 'company_id' => 5, 'type' => 'ai.usage', 'qty' => 3];
        $recs[] = ['kind' => 'security', 'source_id' => 's1', 'type' => 'platform_route_denied', 'severity' => 'high', 'ip' => '1.1.1.1', 'detail' => ['path' => 'platform/x']];
        $this->ingest($recs)->assertJsonPath('data.accepted', 10);
    }

    public function test_only_gateway_platform_admin_can_read(): void
    {
        $this->getJson('/api/v1/log/admin/login')->assertStatus(403);
        $this->getJson('/api/v1/log/admin/login', ['X-Log-Gateway-Token' => 'test-log-internal-token', 'X-Platform-Admin' => '1', 'X-User-Id' => '1'])->assertStatus(403);
        $this->getJson('/api/v1/log/admin/login', $this->admin(900, false))->assertStatus(403)->assertJsonPath('code', 'LOG_PLATFORM_ONLY');
        $this->getJson('/api/v1/log/admin/login', ['X-User-Id' => '0'] + $this->admin())->assertStatus(401);
        // 写入口口令进不了查询
        $this->getJson('/api/v1/log/admin/login', $this->internal())->assertStatus(403);
        $this->assertSame(0, DB::table('log_access_audit')->count());
    }

    public function test_login_default_last_7_days_desc_with_display_timezone(): void
    {
        $res = $this->getJson('/api/v1/log/admin/login', $this->admin())->assertOk();
        $this->assertSame(5, $res->json('data.total'), '20 天前那条不在默认 7 天里');
        $items = $res->json('data.items');
        $this->assertSame(10, $items[0]['user_id']);
        $this->assertStringEndsWith('+08:00', $items[0]['at']);
        $this->assertStringEndsWith('Z', $items[0]['at_utc']);
        $this->assertArrayNotHasKey('account_hash', $items[0]);
        $this->assertArrayNotHasKey('source_id', $items[0]);
    }

    public function test_filters(): void
    {
        $h = $this->admin();
        $this->assertSame(3, $this->getJson('/api/v1/log/admin/login?company_id=5', $h)->json('data.total'));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/login?result=fail', $h)->json('data.total'));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/login?ip=10.0.0.3', $h)->json('data.total'));
        $this->assertSame(5, $this->getJson('/api/v1/log/admin/login?ip=10.0.*', $h)->json('data.total'));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/login?account=13800000002', $h)->json('data.total'));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/login?account=%2B8613800000002', $h)->json('data.total'), '+86 前缀同一个账号');
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/audit?side=platform&level=3', $h)->json('data.total'));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/audit?action=form.*', $h)->json('data.total'));
        $this->assertSame(['name' => '新名字'], $this->getJson('/api/v1/log/admin/audit?user_id=10', $h)->json('data.items.0.diff'));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/events?type=ai.*&company_id=5', $h)->json('data.total'));
        $this->assertSame('platform_route_denied', $this->getJson('/api/v1/log/admin/security?severity=high', $h)->json('data.items.0.type'));
        $this->assertSame(6, $this->getJson('/api/v1/log/admin/login?from='.urlencode(gmdate('Y-m-d', time() - 86400 * 30)), $h)->json('data.total'));
        // 分页
        $p = $this->getJson('/api/v1/log/admin/login?per_page=2&page=3', $h)->json('data');
        $this->assertSame([3, 2, 5], [$p['page'], $p['per_page'], $p['total']]);
        $this->assertCount(1, $p['items']);
    }

    public function test_bad_filters_and_ranges(): void
    {
        $h = $this->admin();
        $this->getJson('/api/v1/log/admin/login?result=maybe', $h)->assertStatus(422);
        $this->getJson('/api/v1/log/admin/login?company_id=abc', $h)->assertStatus(422);
        $this->getJson('/api/v1/log/admin/login?ip=10.0.0', $h)->assertStatus(422);
        $this->getJson('/api/v1/log/admin/login?ip=%27%20or%201%3D1*', $h)->assertStatus(422);
        $this->getJson('/api/v1/log/admin/login?from=2026-01-01&to=2026-06-01', $h)->assertStatus(422)->assertJsonPath('code', 'LOG_RANGE_TOO_WIDE');
        $this->getJson('/api/v1/log/admin/login?from=2026-06-01&to=2026-01-01', $h)->assertStatus(422)->assertJsonPath('code', 'LOG_RANGE_INVALID');
        $this->getJson('/api/v1/log/admin/login?from=not-a-date', $h)->assertStatus(422);
        // 不认识的参数忽略
        $this->getJson('/api/v1/log/admin/login?foo=bar', $h)->assertOk();
    }

    public function test_every_query_is_audited_without_raw_account(): void
    {
        $this->getJson('/api/v1/log/admin/login?account=13800000002&company_id=5', ['X-Request-Id' => 'rq-77'] + $this->admin(901))->assertOk();
        $this->getJson('/api/v1/log/admin/security', $this->admin(902))->assertOk();
        $rows = DB::table('log_access_audit')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([901, 'login', 1, 'rq-77'], [(int) $rows[0]->user_id, $rows[0]->endpoint, (int) $rows[0]->rows, $rows[0]->request_id]);
        $f = json_decode($rows[0]->filters_json, true);
        $this->assertSame('138****0002', $f['account']);
        $this->assertSame(5, $f['company_id']);
        $this->assertStringNotContainsString('13800000002', (string) $rows[0]->filters_json);
        // 「谁看过日志」本身可查，查这一下也记
        $acc = $this->getJson('/api/v1/log/admin/access?user_id=901', $this->admin(903))->assertOk();
        $this->assertSame(1, $acc->json('data.total'));
        $this->assertSame(3, DB::table('log_access_audit')->count());
    }

    public function test_no_write_routes_exist(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $m) {
            $this->json($m, '/api/v1/log/admin/login', [], $this->admin())->assertStatus(405);
        }
        $this->getJson('/api/v1/internal/log/ingest', $this->internal())->assertStatus(405);
    }
}
