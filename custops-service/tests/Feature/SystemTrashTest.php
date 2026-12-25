<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeSources;
use Tests\TestCase;

/** 已删除系统留底（契约 product/60 §3.2）：列表标出在走的审批，找回 / 延长两个人，改保留期一个人二次验证。 */
class SystemTrashTest extends TestCase
{
    private const BASE = '/api/v1/platform/customer-center';

    private const TOKEN = 'ovt1.ok-test-verify-token';

    private array $calls = [];

    private string $status = 'KEPT';

    private FakeSources $sources;

    private array $recover = [200, ['code' => 'OK', 'data' => ['trash_id' => 3, 'system_id' => 9, 'status' => 'RECOVERED', 'already' => false]]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sources = FakeSources::standard();
        $this->license('ACTIVE');
        $this->sources->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        config(['custops_ops.submit_throttle' => 0]);
        Http::fake(function (HttpRequest $r) {
            $host = (string) parse_url($r->url(), PHP_URL_HOST);
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($host === 'ops.test') {
                $uid = (int) ($r->data()['user_id'] ?? 0);
                if (str_ends_with($path, '/2fa/check')) {
                    return Http::response(['code' => 'OK', 'data' => ['valid' => ($r->data()['token'] ?? '') === self::TOKEN, 'staff_id' => $uid - 893]]);
                }

                return Http::response(['code' => 'OK', 'data' => ['allowed' => true, 'staff_id' => $uid - 893, 'reason' => null]]);
            }
            if ($host === 'notify.test') {
                $this->calls[] = ['notify', $r->data()];

                return Http::response(['ok' => true, 'id' => '1']);
            }
            if ($host !== 'company-ops.test') {
                return null;
            }
            $this->calls[] = [$r->method().' '.substr($path, strlen('/api/v1/internal/customer-ops')), $r->data()];
            $row = static fn (int $t, string $s): array => ['trash_id' => $t, 'system_id' => 9, 'company_id' => 12, 'name' => '仓库管理', 'status' => $s, 'expires_at' => '2027-06-24T10:00:00+08:00', 'deleted_at' => '2026-12-24T10:00:00+08:00'];

            return match (true) {
                str_ends_with($path, '/recover') => Http::response($this->recover[1], $this->recover[0]),
                str_ends_with($path, '/extend') => Http::response(['code' => 'OK', 'data' => ['trash_id' => 3, 'status' => 'KEPT', 'expires_at' => '2027-09-24 02:00:00', 'already' => false]]),
                str_ends_with($path, '/system-trash/settings') => Http::response(['code' => 'OK', 'data' => $r->method() === 'POST' ? ['months' => (int) $r['months'], 'before' => 6] : ['months' => 6]]),
                str_ends_with($path, '/system-trash') => Http::response(['code' => 'OK', 'data' => ['items' => [$row(3, 'KEPT'), $row(4, 'KEPT')], 'total' => 2, 'page' => 1, 'per_page' => 20, 'purge_enabled' => false, 'months' => 6]]),
                str_ends_with($path, '/system-trash/404') => Http::response(['code' => 'SYSTEM_TRASH_NOT_FOUND', 'message' => 'x', 'data' => null], 404),
                default => Http::response(['code' => 'OK', 'data' => $row(3, $this->status)]),
            };
        });
    }

    private function license(string $state, array $more = [], string $kind = 'new_system'): void
    {
        $this->sources->inventory['market'][12] = ['licenses' => [['id' => 1, 'state' => $state] + $more, ['id' => 2, 'state' => 'REFUNDED']],
            'installations' => [['license_id' => 1, 'target_kind' => $kind, 'system_ids' => [9]], ['license_id' => 2, 'target_kind' => 'new_system', 'system_ids' => [10]], ['license_id' => 2, 'target_kind' => 'into_system', 'system_ids' => [9]]]];
    }

    public function test_refunded_market_app_cannot_come_back(): void
    {
        foreach (['REFUNDED', 'REVOKED'] as $s) {
            $this->license($s);
            $this->submit('recover-system', ['trash_id' => 3])->assertStatus(409)->assertJsonPath('code', 'RECOVER_LICENSE_ENDED');
        }
        $this->submit('extend-system-trash', ['trash_id' => 4, 'months' => 3])->assertCreated();
        $this->license('ACTIVE', ['refund_phase' => 'CLEANING']);
        $this->submit('recover-system', ['trash_id' => 3])->assertStatus(409)->assertJsonPath('code', 'RECOVER_LICENSE_REFUNDING');
        $this->sources->down['market'] = 500;
        $this->submit('recover-system', ['trash_id' => 3])->assertStatus(503)->assertJsonPath('code', 'RECOVER_LICENSE_UNKNOWN');
        unset($this->sources->down['market']);

        // 提交时没事，等复核时退了款：执行前再查一次
        $this->license('EXPIRED');
        $id = $this->submit('recover-system', ['trash_id' => 3])->assertCreated()->json('data.id');
        $this->license('REFUNDED');
        $this->send(901, 'POST', "/ops-requests/changes/$id/approve")->assertOk()->assertJsonPath('data.meta.raw_status', 'failed');
        $this->assertSame([], array_filter($this->calls, static fn ($x) => str_ends_with($x[0], '/recover')));
    }

    private function send(int $user, string $method, string $path, array $body = []): TestResponse
    {
        return $this->json($method, self::BASE.$path, $body + ['verify_token' => self::TOKEN], $this->gw($user));
    }

    private function submit(string $action, array $params, int $user = 900): TestResponse
    {
        return $this->send($user, 'POST', '/ops-requests/'.$action, ['company_id' => 12, 'params' => $params, 'reason' => '客户误删，书面申请']);
    }

    public function test_recover_needs_two_people_and_notifies_company(): void
    {
        $c = $this->submit('recover-system', ['trash_id' => 3])->assertCreated()->json('data');
        $this->assertSame(['trash_id' => 3, 'system_name' => '仓库管理', 'system_id' => 9], $c['meta']['params']);
        $this->assertStringContainsString('找回系统「仓库管理」', $c['summary']);
        $this->send(900, 'POST', "/ops-requests/changes/{$c['id']}/approve")->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame([], array_filter($this->calls, static fn ($x) => str_ends_with($x[0], '/recover')));

        $this->send(901, 'POST', "/ops-requests/changes/{$c['id']}/approve")->assertOk()->assertJsonPath('data.meta.raw_status', 'succeeded')->assertJsonPath('data.meta.result.system_id', 9);
        $call = array_values(array_filter($this->calls, static fn ($x) => $x[0] === 'POST /companies/12/system-trash/3/recover'));
        $this->assertCount(1, $call);
        $this->assertSame('客户误删，书面申请', $call[0][1]['reason']);
        $this->assertStringContainsString('仓库管理', json_encode(array_filter($this->calls, static fn ($x) => $x[0] === 'notify'), JSON_UNESCAPED_UNICODE));
    }

    public function test_quota_refusal_is_shown_as_failed(): void
    {
        $this->recover = [409, ['code' => 'RECOVER_QUOTA_RECORDS', 'message' => '记录数放不下', 'data' => null]];
        $id = $this->submit('recover-system', ['trash_id' => 3])->json('data.id');
        $this->send(901, 'POST', "/ops-requests/changes/$id/approve")->assertOk()->assertJsonPath('data.meta.raw_status', 'failed')->assertJsonPath('data.meta.retryable', false);
    }

    public function test_one_request_per_trash_but_others_are_free(): void
    {
        $this->submit('recover-system', ['trash_id' => 3])->assertCreated();
        $this->submit('recover-system', ['trash_id' => 3])->assertStatus(409)->assertJsonPath('code', 'OPS_PENDING_EXISTS');
        $this->submit('extend-system-trash', ['trash_id' => 3, 'months' => 3])->assertStatus(409);
        $this->submit('recover-system', ['trash_id' => 4])->assertCreated();
        $this->submit('recover-system', ['trash_id' => 404])->assertStatus(422)->assertJsonPath('code', 'SYSTEM_TRASH_NOT_FOUND');
        $this->status = 'PURGED';
        $this->submit('recover-system', ['trash_id' => 5])->assertStatus(409)->assertJsonPath('code', 'SYSTEM_TRASH_STATE');
        $this->submit('extend-system-trash', ['trash_id' => 5, 'months' => 25])->assertStatus(422);
    }

    public function test_list_marks_running_requests(): void
    {
        $id = $this->submit('recover-system', ['trash_id' => 3])->json('data.id');
        $this->submit('extend-system-trash', ['trash_id' => 4, 'months' => 3])->assertCreated();
        $d = $this->send(900, 'GET', '/system-trash?status=RECOVERING&recovering=1:1')->assertOk()->json('data');
        $this->assertSame([$id, 'recover-system', 'pending'], [$d['items'][0]['pending_request']['id'], $d['items'][0]['pending_request']['action'], $d['items'][0]['pending_request']['status']]);
        $this->assertSame('extend-system-trash', $d['items'][1]['pending_request']['action']);
        $this->assertSame([2, false, 6], [$d['total'], $d['purge_enabled'], $d['months']]);
        // 只把正在找回的带给下游；页面自己带的不认
        $this->assertSame('12:3', end($this->calls)[1]['recovering']);

        DB::table('cs_ops_requests')->update(['status' => 'rejected']);
        $this->assertNull($this->send(900, 'GET', '/system-trash')->json('data.items.0.pending_request'));
    }

    public function test_settings_need_step_up_and_reason(): void
    {
        $this->send(900, 'GET', '/system-trash/settings')->assertOk()->assertJsonPath('data.months', 6);
        $this->json('PUT', self::BASE.'/system-trash/settings', ['months' => 12, 'reason' => '客户要求更久'], $this->gw(900))->assertStatus(428);
        $this->send(900, 'PUT', '/system-trash/settings', ['months' => 12])->assertStatus(422);
        $this->send(900, 'PUT', '/system-trash/settings', ['months' => 61, 'reason' => '客户要求更久'])->assertStatus(422);
        $this->send(900, 'PUT', '/system-trash/settings', ['months' => 12, 'reason' => '客户要求更久'])->assertOk()->assertJsonPath('data.months', 12);
        $this->assertSame(['POST /system-trash/settings', 900], [end($this->calls)[0], end($this->calls)[1]['operator_user_id']]);
    }
}
