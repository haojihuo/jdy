<?php

namespace Tests\Feature;

use App\Audit\AuditLogger;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSources;
use Tests\TestCase;

/**
 * Y2 客户运维动作：运维单 发起 → 复核 → 执行 → 结果；职责分离（staff_id / user_id）、L3 二次验证、权限点三档、
 * 下游口令与幂等键、结果未知重试、站内信通知、审计（流程 L0、执行按动作级别）。
 */
class OpsRequestTest extends TestCase
{
    private const BASE = '/api/v1/platform/customer-center/ops-requests';

    private const TOKEN = 'ovt1.ok-test-verify-token';

    /** @var list<array{host: string, path: string, body: array, headers: array}> */
    private array $calls = [];

    /** host => 固定应答（[status, body]）；没有就按默认成功 */
    private array $answer = [];

    /** ops-service：user_id => staff 行 */
    private array $staff = [];


    protected function setUp(): void
    {
        parent::setUp();
        FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->staff = [
            900 => ['staff_id' => 7, 'status' => 'active', 'perms' => ['*']],
            901 => ['staff_id' => 8, 'status' => 'active', 'perms' => ['*']],
            // 902 与 900 是同一名员工（一个员工绑了两个账号）
            902 => ['staff_id' => 7, 'status' => 'active', 'perms' => ['*']],
            903 => ['staff_id' => 9, 'status' => 'active', 'perms' => ['ops:customer:ops-request:view']],
            904 => ['staff_id' => 10, 'status' => 'disabled', 'perms' => ['*']],
        ];
        Http::fake(function (HttpRequest $r) {
            $host = (string) parse_url($r->url(), PHP_URL_HOST);
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if (! in_array($host, ['billing-ops.test', 'company-ops.test', 'partner-ops.test', 'notify.test', 'ops.test'], true)) {
                return null;
            }
            $this->calls[] = ['host' => $host, 'path' => $path, 'body' => $r->data(), 'method' => $r->method(), 'headers' => [
                'ops' => $r->header('X-Custops-Ops-Token')[0] ?? null, 'idem' => $r->header('Idempotency-Key')[0] ?? null,
                'svc' => $r->header('X-Internal-Service-Token')[0] ?? null, 'opsvc' => $r->header('X-Ops-Internal-Token')[0] ?? null]];
            if ($host === 'ops.test') {
                if (isset($this->answer['ops.test'])) {
                    return Http::response($this->answer['ops.test'][1], $this->answer['ops.test'][0]);
                }
                if (($r->header('X-Ops-Internal-Token')[0] ?? '') !== 'tok-opsvc') {
                    return Http::response(['code' => 'FORBIDDEN'], 403);
                }
                // Y1-权限点.md §6.3：GET /internal/ops/staff/check?user_id=&perm=
                if (str_ends_with($path, '/api/v1/internal/ops/staff/check')) {
                    parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                    $s = $this->staff[(int) ($q['user_id'] ?? 0)] ?? null;
                    if ($s === null) {
                        return Http::response(['code' => 'OK', 'data' => ['allowed' => false, 'staff_id' => null, 'reason' => 'not_staff']]);
                    }
                    if ($s['status'] !== 'active') {
                        return Http::response(['code' => 'OK', 'data' => ['allowed' => false, 'staff_id' => $s['staff_id'], 'reason' => 'disabled']]);
                    }
                    $ok = in_array('*', $s['perms'], true) || in_array((string) ($q['perm'] ?? ''), $s['perms'], true);

                    return Http::response(['code' => 'OK', 'data' => ['allowed' => $ok, 'staff_id' => $s['staff_id'], 'reason' => $ok ? null : 'missing_perm']]);
                }
                // Y1 §5：POST /internal/ops/2fa/check {token, user_id} → {valid, staff_id}
                if (str_ends_with($path, '/api/v1/internal/ops/2fa/check')) {
                    $uid = (int) ($r->data()['user_id'] ?? 0);
                    $valid = ($r->data()['token'] ?? '') === self::TOKEN && isset($this->staff[$uid]);

                    return Http::response(['code' => 'OK', 'data' => ['valid' => $valid, 'staff_id' => $valid ? $this->staff[$uid]['staff_id'] : null]]);
                }

                return Http::response(['code' => 'NOT_FOUND'], 404);
            }
            if ($host === 'notify.test') {
                if (($r->header('X-Internal-Service-Token')[0] ?? '') !== 'tok-notify') {
                    return Http::response(['ok' => false, 'error' => 'token_required'], 403);
                }
                if (isset($this->answer[$host])) {
                    return Http::response($this->answer[$host][1], $this->answer[$host][0]);
                }

                return Http::response(['ok' => true, 'id' => '0_1', 'mqtt' => false]);
            }
            if (($r->header('X-Custops-Ops-Token')[0] ?? '') !== 'tok-ops') {
                return Http::response(['code' => 'CUSTOPS_OPS_FORBIDDEN', 'message' => 'x', 'data' => null], 403);
            }
            if (isset($this->answer[$host.$path])) {
                $a = $this->answer[$host.$path];
                if ($a === 'timeout') {
                    return Http::failedConnection('cURL error 28');
                }

                return Http::response($a[1], $a[0]);
            }
            if ($path === '/api/v1/internal/partner/customer-ops/companies/12/delegations') {
                return Http::response(['code' => 'OK', 'data' => ['items' => [['id' => 55, 'no' => 'DLG55', 'status' => 'IN_PROGRESS', 'partner_name' => '杭州服务商']]]]);
            }
            if ($path === '/api/v1/internal/billing/customer-ops/12/state') {
                return Http::response(['code' => 'OK', 'data' => ['auto_deduct_frozen' => false, 'overage_suspended' => false, 'edition_code' => 'PRO']]);
            }

            return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['status' => 'ok', 'expires_at' => '2027-03-01T23:59:59+08:00', 'no' => 'DLG55']]);
        });
    }

    /** 发起：POST ops-requests/{action}；本包 9 个动作都是 L3，缺省带 2FA 凭证（$extra['verify_token'] = null 表示不带） */
    private function submit(int $user, string $action, array $params = [], array $extra = [], int $company = 12): \Illuminate\Testing\TestResponse
    {
        $body = array_filter($extra + ['company_id' => $company, 'params' => $params, 'reason' => '客户书面申请处理', 'verify_token' => self::TOKEN],
            static fn ($v) => $v !== null);

        return $this->postJson(self::BASE.'/'.$action, $body, $this->gw($user));
    }

    private function approve(int $user, int $rid, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->step($user, $rid, 'approve', $body + ['verify_token' => self::TOKEN]);
    }

    private function step(int $user, int $rid, string $step, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::BASE."/changes/$rid/$step", array_filter($body, static fn ($v) => $v !== null), $this->gw($user));
    }

    /** @return list<array<string, mixed>> */
    private function hits(string $hostPart): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['host'], $hostPart)));
    }

    public function test_suspend_full_flow_two_person_execute_notify_and_audit(): void
    {
        $c = $this->submit(900, 'suspend', ['reason_type' => 'overdue'])->assertStatus(201)->json('data');
        $this->assertSame('pending', $c['status']);
        $this->assertSame('L3', $c['meta']['level']);
        $this->assertSame('ops:customer:status:edit', $c['meta']['perm']);
        $this->assertTrue($c['meta']['submit_2fa']);
        $this->assertSame(7, $c['meta']['submitted_by_staff']);
        $this->assertTrue($c['requested_by_me']);
        $this->assertSame(['approve' => false, 'reject' => false, 'withdraw' => true], $c['actions']);
        $this->assertSame([['key' => 'company_status', 'label' => '企业状态', 'kind' => 'value', 'before' => 'active', 'after' => 'suspended']], $c['diff']);
        $this->assertSame([], $this->hits('company-ops'), '发起时不执行');

        // 同一人不能复核；同一名员工的另一个账号（staff_id 相同）也不行
        $this->approve(900, $c['id'])->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->approve(902, $c['id'])->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');

        $out = $this->approve(901, $c['id'], ['note' => '核实欠费'])->assertOk()->json('data');
        $this->assertSame('approved', $out['status']);
        $this->assertSame('succeeded', $out['meta']['raw_status']);
        $this->assertSame(8, $out['meta']['reviewed_by_staff']);
        $this->assertTrue($out['meta']['review_2fa']);
        $hit = $this->hits('company-ops')[0];
        $this->assertSame('/api/v1/internal/customer-ops/companies/12/suspend', $hit['path']);
        $this->assertSame('tok-ops', $hit['headers']['ops']);
        $this->assertSame('tok-internal', $hit['headers']['svc'], 'company 另带上游全局守卫口令');
        $this->assertSame('cs-ops-'.$c['id'], $hit['headers']['idem']);
        $this->assertSame('overdue', $hit['body']['reason_type']);
        $this->assertSame(901, $hit['body']['operator_user_id']);

        // 通知客户超管（users customer-stats 的 owner_user_id = 501），不含内部原因
        $n = $this->hits('notify')[0]['body'];
        $this->assertSame(['company_id' => 12, 'user_id' => 501], ['company_id' => $n['company_id'], 'user_id' => $n['user_id']]);
        $this->assertStringContainsString('欠费', $n['content']);
        $this->assertStringNotContainsString('客户书面申请处理', $n['content']);
        $this->assertSame('sent', DB::table('cs_ops_requests')->where('id', $c['id'])->value('notify_status'));

        // 已处理的单子不能再复核
        $this->approve(901, $c['id'])->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');

        // 审计：流程 L0；执行按动作级别 L3（→ W1 level 4），side=platform、company_id=12（企业端「平台操作记录」level≥2 能看到）
        $rows = DB::table('cs_audit_outbox')->where('company_id', 12)->where('action', 'like', 'customer_ops.%')->orderBy('id')->get();
        $byAction = $rows->groupBy('action');
        $this->assertSame('L0', $byAction['customer_ops.submit'][0]->level);
        $this->assertSame('fail', $byAction['customer_ops.approve'][0]->result);
        $exec = $byAction['customer_ops.suspend'][0];
        $this->assertSame(['L3', 'success'], [$exec->level, $exec->result]);
        $rec = \App\Audit\AuditLogger::toRecord((array) $exec);
        $this->assertSame(['platform', 12, 4, 'customer-center'], [$rec['side'], $rec['company_id'], $rec['level'], $rec['module']]);
        $this->assertSame(7, $rec['diff']['submitted_by_staff']);
        $this->assertSame(1, AuditLogger::level('L0'), '流程事件 = W1 level 1，企业端看不到');
        $this->assertGreaterThan(0, DB::table('jdy_log_outbox')->count(), '交给了 jdy-log-client');
    }

    /** 临时放开「不能复核自己发起的」：只认截止时间，过点自动恢复；二次验证照旧 */
    public function test_self_review_window(): void
    {
        $c = $this->submit(900, 'suspend', ['reason_type' => 'overdue'])->assertStatus(201)->json('data');
        foreach ([now()->subMinute()->toIso8601String(), now()->addDays(30)->toIso8601String(), 'on', ''] as $v) {
            config(['custops_ops.self_review_until' => $v]);
            $this->approve(900, $c['id'])->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        }
        $this->assertSame([], $this->hits('company-ops'));

        config(['custops_ops.self_review_until' => now()->addDays(7)->toIso8601String()]);
        $item = $this->getJson(self::BASE.'/changes?status=pending&company_id=12', $this->gw(900))->assertOk()->json('data.items.0');
        $this->assertTrue($item['self_review_waived']);
        $this->assertFalse($item['requested_by_me']);
        $this->assertSame(['approve' => true, 'reject' => true, 'withdraw' => false], $item['actions']);
        $this->assertStringContainsString('双人复核临时关闭至', $item['summary']);
        $this->approve(900, $c['id'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertCount(1, $this->hits('company-ops'));
    }

    public function test_2fa_required_on_submit_and_approve_and_gateway_verified_header(): void
    {
        $gift = ['kind' => 'points', 'meter' => 'ai_points', 'qty' => 5000, 'valid_days' => 90];
        $this->submit(900, 'gift', $gift, ['verify_token' => null])->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
        $this->submit(900, 'gift', $gift, ['verify_token' => 'bad token!'])->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
        $this->submit(900, 'gift', $gift, ['verify_token' => 'ovt1.someone-elses-token'])->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
        $this->assertSame(0, DB::table('cs_ops_requests')->count());
        $c = $this->submit(900, 'gift', $gift)->assertStatus(201)->json('data');
        $this->assertSame(['L3', 'ops:customer:gift:create', true], [$c['meta']['level'], $c['meta']['perm'], $c['meta']['submit_2fa']]);

        $this->approve(901, $c['id'], ['verify_token' => null])->assertStatus(428);
        $this->assertSame('pending', DB::table('cs_ops_requests')->where('id', $c['id'])->value('status'));
        $out = $this->approve(901, $c['id'])->assertOk()->json('data');
        $this->assertSame('succeeded', $out['meta']['raw_status']);
        $g = collect($this->hits('billing-ops'))->firstWhere('path', '/api/v1/internal/billing/customer-ops/12/grant');
        $this->assertSame(['ai_points', 5000, 90], [$g['body']['meter'], $g['body']['qty'], $g['body']['valid_days']]);

        // 网关已验过凭证（X-Ops-Verified: 1 + X-Ops-Staff-Id，CustopsBridgeController 重拼的头）→ 不再问 ops-service
        $twofa = fn () => count(array_filter($this->hits('ops.test'), fn ($h) => str_ends_with($h['path'], '/2fa/check')));
        $this->assertSame(3, $twofa(), '带了 verify_token 的三次（他人凭证、发起、复核）问过 ops-service');
        $this->postJson(self::BASE.'/extend', ['company_id' => 12, 'params' => ['days' => 10], 'reason' => '客户书面申请'],
            $this->gw(900) + ['X-Ops-Verified' => '1', 'X-Ops-Staff-Id' => '7'])->assertStatus(201)->assertJsonPath('data.meta.submitted_by_staff', 7);
        $this->assertSame(3, $twofa(), '网关验过的不再问');
        // 只有 X-Ops-Verified 而没有员工号头（off 模式）不算验过
        $this->postJson(self::BASE.'/freeze', ['company_id' => 12, 'params' => ['scope' => 'all'], 'reason' => '客户书面申请'],
            $this->gw(900) + ['X-Ops-Verified' => '1'])->assertStatus(428);

        // 2FA 开关关掉（总控应急）：不再要求
        config(['custops_ops.require_2fa' => false]);
        $this->submit(900, 'freeze', ['scope' => 'all'], ['verify_token' => null])->assertStatus(201)->assertJsonPath('data.meta.submit_2fa', false);
    }

    public function test_2fa_fail_closed_when_ops_service_missing(): void
    {
        config(['custops_ops.ops_service.url' => '']);
        $this->submit(900, 'change-edition', ['edition_code' => 'PRO', 'expires_at' => '2030-01-01'])->assertStatus(503)->assertJsonPath('code', 'OPS_2FA_UNAVAILABLE');
        // 2FA 应急关掉后，ops-service 没接入时按 user_id 认人：同一账号不能复核
        config(['custops_ops.require_2fa' => false]);
        $c = $this->submit(900, 'resume')->assertStatus(201)->json('data');
        $this->assertNull($c['meta']['submitted_by_staff']);
        $this->approve(900, $c['id'])->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
    }

    public function test_rbac_shadow_logs_only_and_on_blocks(): void
    {
        // 903 只有 view：shadow 放行
        $this->submit(903, 'resume')->assertStatus(201);
        config(['custops_ops.rbac' => 'on']);
        $this->submit(903, 'suspend')->assertStatus(403)->assertJsonPath('code', 'OPS_FORBIDDEN')->assertJsonPath('data.perm', 'ops:customer:status:edit');
        $rid = (int) DB::table('cs_ops_requests')->value('id');
        $this->approve(903, $rid)->assertStatus(403)->assertJsonPath('code', 'OPS_FORBIDDEN')->assertJsonPath('data.perm', 'ops:customer:ops-request:approve');
        // 不是员工 / 已停用：on 模式一律 403
        $this->getJson(self::BASE.'/actions', $this->gw(950))->assertStatus(403)->assertJsonPath('code', 'OPS_NOT_STAFF');
        $this->getJson(self::BASE.'/actions', $this->gw(904))->assertStatus(403)->assertJsonPath('code', 'OPS_STAFF_DISABLED');
        $this->getJson(self::BASE.'/actions', $this->gw(903))->assertOk()->assertJsonPath('data.me.staff_id', 9);
        $this->approve(901, $rid)->assertOk();
        // on 模式问不到 ops-service：503 fail-closed
        $this->answer['ops.test'] = [500, ['code' => 'ERR']];
        $this->getJson(self::BASE.'/actions', $this->gw(901))->assertStatus(503)->assertJsonPath('code', 'OPS_UNAVAILABLE');
        // off：不判
        config(['custops_ops.rbac' => 'off']);
        $this->getJson(self::BASE.'/actions', $this->gw(950))->assertOk();
    }

    public function test_unknown_outcome_can_be_retried_with_same_idempotency_key(): void
    {
        $this->answer['billing-ops.test/api/v1/internal/billing/customer-ops/12/extend'] = 'timeout';
        $c = $this->submit(900, 'extend', ['days' => 10])->assertStatus(201)->json('data');
        $out = $this->approve(901, $c['id'])->assertOk()->json('data');
        $this->assertSame('failed', $out['meta']['raw_status']);
        $this->assertTrue($out['meta']['outcome_unknown']);
        $this->assertTrue($out['meta']['retryable']);
        $this->assertSame([], $this->hits('notify'), '失败不通知');

        unset($this->answer['billing-ops.test/api/v1/internal/billing/customer-ops/12/extend']);
        $this->step(900, $c['id'], 'retry', ['verify_token' => self::TOKEN])->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->step(901, $c['id'], 'retry')->assertStatus(428);
        $out = $this->step(901, $c['id'], 'retry', ['verify_token' => self::TOKEN])->assertOk()->json('data');
        $this->assertSame('succeeded', $out['meta']['raw_status']);
        $this->assertSame(2, $out['meta']['attempts']);
        $keys = array_column(array_column(array_filter($this->hits('billing-ops'), fn ($h) => str_ends_with($h['path'], '/extend')), 'headers'), 'idem');
        $this->assertSame(['cs-ops-'.$c['id'], 'cs-ops-'.$c['id']], $keys);
        $this->assertSame(10, collect($this->hits('billing-ops'))->firstWhere('path', '/api/v1/internal/billing/customer-ops/12/extend')['body']['days']);

        // 明确失败（422）不能重试
        $this->answer['billing-ops.test/api/v1/internal/billing/customer-ops/12/freeze'] = [422, ['code' => 'OPS_EXEMPT_COMPANY', 'message' => '免计费企业', 'data' => null]];
        $c2 = $this->submit(900, 'unfreeze', ['scope' => 'auto_deduct'])->assertStatus(201)->json('data');
        $this->assertSame([['key' => 'billing_freeze', 'label' => '计费冻结（auto_deduct）', 'kind' => 'value', 'before' => false, 'after' => false]], $c2['diff']);
        $o2 = $this->approve(901, $c2['id'])->assertOk()->json('data');
        $this->assertSame(['failed', 'OPS_EXEMPT_COMPANY', false], [$o2['meta']['raw_status'], $o2['meta']['error_code'], $o2['meta']['outcome_unknown']]);
        $this->step(901, $c2['id'], 'retry', ['verify_token' => self::TOKEN])->assertStatus(409)->assertJsonPath('code', 'OPS_NOT_RETRYABLE');
        $this->assertSame('fail', DB::table('cs_audit_outbox')->where('action', 'customer_ops.unfreeze')->value('result'));
    }

    public function test_reject_withdraw_duplicate_and_guards(): void
    {
        $c = $this->submit(900, 'resume')->assertStatus(201)->json('data');
        $this->submit(900, 'resume')->assertStatus(409)->assertJsonPath('code', 'OPS_PENDING_EXISTS');
        $this->step(901, $c['id'], 'reject', ['reason' => ' '])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->step(900, $c['id'], 'reject', ['reason' => '没有书面申请'])->assertStatus(403);
        $this->step(901, $c['id'], 'withdraw')->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        $this->step(901, $c['id'], 'reject', ['reason' => '没有书面申请'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $c2 = $this->submit(900, 'resume')->assertStatus(201)->json('data');
        $this->step(902, $c2['id'], 'withdraw')->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->step(901, 99999, 'approve', ['verify_token' => self::TOKEN])->assertStatus(404)->assertJsonPath('code', 'CHANGE_NOT_FOUND');

        // 平台企业、不存在的企业、参数非法、未知动作（路由不认 = 404）
        $this->submit(900, 'suspend', [], [], 1)->assertStatus(422)->assertJsonPath('code', 'OPS_PLATFORM_COMPANY');
        $this->submit(900, 'suspend', [], [], 999)->assertStatus(404);
        $this->submit(900, 'nope')->assertStatus(404);
        $this->submit(900, 'suspend', [], ['reason' => 'x'])->assertStatus(422);
        $this->postJson(self::BASE.'/suspend', ['reason' => '测试测试', 'verify_token' => self::TOKEN], $this->gw(900))->assertStatus(422);
        $this->submit(900, 'extend', ['days' => 0])->assertStatus(422);
        $this->submit(900, 'extend', ['days' => 367])->assertStatus(422);
        $this->submit(900, 'gift', ['kind' => 'pack'])->assertStatus(422);
        $this->submit(900, 'change-edition', ['edition_code' => 'internal', 'expires_at' => '2030-01-01'])->assertStatus(422)->assertJsonPath('code', 'OPS_EDITION_BLOCKED');
        $this->submit(900, 'change-edition', ['edition_code' => 'PRO', 'expires_at' => '2020-01-01'])->assertStatus(422);
        $this->submit(900, 'change-edition', ['edition_code' => 'PRO'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->submit(900, 'change-edition', ['edition_code' => 'free'])->assertStatus(201)->assertJsonPath('data.meta.params.edition_code', 'FREE');
        $this->submit(900, 'revoke-partner', ['delegation_id' => 99])->assertStatus(422)->assertJsonPath('code', 'OPS_DELEGATION_NOT_FOUND');

        // 过期
        $c3 = $this->submit(900, 'suspend')->assertStatus(201)->json('data');
        DB::table('cs_ops_requests')->where('id', $c3['id'])->update(['expires_at' => now()->subMinute()->format('Y-m-d H:i:s')]);
        $this->approve(901, $c3['id'])->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $this->getJson(self::BASE.'/changes?status=history&company_id=12', $this->gw(901))->assertOk();
        $this->assertSame('expired', DB::table('cs_ops_requests')->where('id', $c3['id'])->value('status'));

        // 网关口令 / 非平台管理员
        $this->postJson(self::BASE.'/suspend', ['company_id' => 12, 'reason' => '测试测试'], $this->gw(900, true, 'bad'))->assertStatus(403);
        $this->postJson(self::BASE.'/suspend', ['company_id' => 12, 'reason' => '测试测试'], $this->gw(900, false))->assertStatus(403);
        // 总开关关掉：写 404，读照常
        config(['custops_ops.enabled' => false]);
        $this->submit(900, 'suspend')->assertStatus(404)->assertJsonPath('code', 'OPS_DISABLED');
        $this->getJson(self::BASE.'/changes', $this->gw(900))->assertOk();
    }

    public function test_every_action_maps_to_its_downstream_call(): void
    {
        $plan = [
            'suspend' => [['reason_type' => 'violation'], 'company-ops', '/api/v1/internal/customer-ops/companies/12/suspend', ['reason_type' => 'violation']],
            'resume' => [[], 'company-ops', '/api/v1/internal/customer-ops/companies/12/restore', []],
            'freeze' => [['scope' => 'overage'], 'billing-ops', '/api/v1/internal/billing/customer-ops/12/freeze', ['frozen' => true, 'scope' => 'overage']],
            'unfreeze' => [[], 'billing-ops', '/api/v1/internal/billing/customer-ops/12/freeze', ['frozen' => false, 'scope' => 'all']],
            'extend' => [['days' => 15], 'billing-ops', '/api/v1/internal/billing/customer-ops/12/extend', ['days' => 15, 'kind' => 'EXTEND']],
            'change-edition' => [['edition_code' => 'basic', 'expires_at' => now()->addYear()->format('Y-m-d'), 'cycle' => 'YEAR'], 'billing-ops', '/api/v1/internal/billing/customer-ops/12/edition', ['edition_code' => 'BASIC', 'cycle' => 'YEAR']],
            'revoke-partner' => [['delegation_id' => 55], 'partner-ops', '/api/v1/internal/partner/customer-ops/delegations/55/terminate', ['company_id' => 12]],
        ];
        foreach ($plan as $action => [$params, $host, $path, $expect]) {
            $c = $this->submit(900, $action, $params)->assertStatus(201)->json('data');
            $this->assertSame(\App\Ops\OpsActions::DEFS[$action]['perm'], $c['meta']['perm']);
            $this->approve(901, $c['id'])->assertOk()->assertJsonPath('data.meta.raw_status', 'succeeded');
            $hit = collect($this->hits($host))->last();
            $this->assertSame($path, $hit['path'], $action);
            $this->assertSame('POST', $hit['method']);
            $this->assertSame('cs-ops-'.$c['id'], $hit['headers']['idem']);
            $this->assertSame('客户书面申请处理', $hit['body']['reason']);
            foreach ($expect as $k => $v) {
                $this->assertSame($v, $hit['body'][$k], $action.'.'.$k);
            }
            $this->assertSame(1, DB::table('cs_audit_outbox')->where('action', 'customer_ops.'.$action)->where('result', 'success')->count(), $action);
        }
        // 赠送三种：点数 / 资源包 / 天数
        foreach ([[['kind' => 'pack', 'pack_code' => 'ai_1k'], '/grant', ['pack_code' => 'AI_1K']], [['kind' => 'days', 'days' => 7], '/extend', ['days' => 7, 'kind' => 'GIFT_DAYS']]] as [$p, $tail, $expect]) {
            $c = $this->submit(900, 'gift', $p)->assertStatus(201)->json('data');
            $this->approve(901, $c['id'])->assertOk()->assertJsonPath('data.meta.raw_status', 'succeeded');
            $hit = collect($this->hits('billing-ops'))->last();
            $this->assertSame('/api/v1/internal/billing/customer-ops/12'.$tail, $hit['path']);
            foreach ($expect as $k => $v) {
                $this->assertSame($v, $hit['body'][$k]);
            }
        }
        // 7 个动作 + 2 个赠送，执行成功后都通知了客户超管
        $this->assertCount(9, $this->hits('notify'));
    }

    public function test_reset_admin_only_sends_link_and_fails_without_channel(): void
    {
        $before = count($this->calls);
        $r = $this->submit(900, 'reset-admin')->assertStatus(201)->json('data');
        $this->assertSame('ops:customer:admin-reset:sensitive', $r['meta']['perm']);
        $this->approve(901, $r['id'])->assertOk()->assertJsonPath('data.meta.raw_status', 'succeeded');
        $new = array_slice($this->calls, $before);
        $this->assertSame(['notify.test'], array_values(array_unique(array_filter(array_column($new, 'host'), fn ($h) => $h !== 'ops.test'))), '不调任何改密码接口');
        $msg = end($new)['body'];
        $this->assertSame('/login/reset-pwd', $msg['link']);
        $this->assertSame(501, $msg['user_id']);
        $this->assertSame('urgent', $msg['level']);
        $this->assertSame('none', DB::table('cs_ops_requests')->where('id', $r['id'])->value('notify_status'), '链接本身就是通知，不再发第二条');

        config(['custops_ops.notify.inbox_url' => '']);
        $r2 = $this->submit(900, 'reset-admin')->assertStatus(201)->json('data');
        $this->approve(901, $r2['id'])->assertOk()->assertJsonPath('data.meta.error_code', 'NOTIFY_NOT_CONFIGURED');
    }

    public function test_notify_retry_and_lists_and_context(): void
    {
        $this->answer['notify.test'] = [500, ['ok' => false, 'error' => 'insert_failed']];
        $c = $this->submit(900, 'resume')->assertStatus(201)->json('data');
        $this->approve(901, $c['id'])->assertOk();
        $row = DB::table('cs_ops_requests')->where('id', $c['id'])->first();
        $this->assertSame(['succeeded', 'failed', 1], [$row->status, $row->notify_status, (int) $row->notify_attempts]);
        unset($this->answer['notify.test']);
        DB::table('cs_ops_requests')->where('id', $c['id'])->update(['notify_next_at' => now()->subMinute()->format('Y-m-d H:i:s')]);
        $this->artisan('custops:ops-notify')->assertSuccessful();
        $this->assertSame('sent', DB::table('cs_ops_requests')->where('id', $c['id'])->value('notify_status'));

        $this->submit(900, 'suspend')->assertStatus(201);
        $this->submit(900, 'suspend', [], [], 13)->assertStatus(201);
        $l = $this->getJson(self::BASE.'/changes?status=pending&company_id=12', $this->gw(901))->assertOk()->json('data');
        $this->assertSame(1, $l['pending_count']);
        $this->assertSame(['approve' => true, 'reject' => true, 'withdraw' => false], $l['items'][0]['actions']);
        $g = $this->getJson(self::BASE.'/changes?status=all', $this->gw(901))->assertOk()->json('data');
        $this->assertCount(3, $g['items']);
        $this->assertSame(2, $g['pending_count']);
        $this->assertSame('13', $g['items'][0]['subject']['id']);
        $this->assertCount(1, $this->getJson(self::BASE.'/changes?status=all&subject_id=13', $this->gw(901))->assertOk()->json('data.items'), 'subject_id = 企业号');

        $ctx = $this->getJson(self::BASE.'/customers/12/context', $this->gw(900))->assertOk()->json('data');
        $this->assertCount(9, $ctx['actions']);
        $this->assertSame(['suspend', 'resume', 'freeze', 'unfreeze', 'extend', 'gift', 'change-edition', 'revoke-partner', 'reset-admin'], array_column($ctx['actions'], 'action'));
        foreach ($ctx['actions'] as $a) {
            $this->assertTrue($a['needs_2fa'] && $a['needs_reason'] && $a['needs_review']);
        }
        $this->assertSame('ok', $ctx['delegations']['status']);
        $this->assertSame(7, $ctx['me']['staff_id']);
        $this->assertSame(1, $ctx['pending_count']);
        $this->getJson(self::BASE.'/customers/999/context', $this->gw(900))->assertStatus(404);
    }

    /** RT1：认不出人一律拒绝；临时关闭双审期间行为不变 */
    public function test_unregistered_people_cannot_review(): void
    {
        $this->eachBadStaffMap(0, 900, fn (string $why) => $this->assertStaffRefused($this->submit(900, 'suspend', ['reason_type' => 'overdue']), '发起：'.$why));
        $this->assertSame(0, DB::table('cs_ops_requests')->count());
        $id = $this->submit(900, 'suspend', ['reason_type' => 'overdue'])->assertStatus(201)->json('data.id');
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($this->approve(901, $id), '复核：'.$why));
        $this->assertSame([], $this->hits('company-ops'));
        $this->assertSame('pending', DB::table('cs_ops_requests')->where('id', $id)->value('status'));
        DB::table('cs_ops_requests')->where('id', $id)->update(['status' => 'failed', 'outcome_unknown' => true]);
        $this->eachBadStaffMap(900, 901, fn (string $why) => $this->assertStaffRefused($this->step(901, $id, 'retry', ['verify_token' => self::TOKEN]), '重试：'.$why));
        DB::table('cs_ops_requests')->where('id', $id)->update(['status' => 'pending', 'outcome_unknown' => false]);
        \Jdy2\OpsClient\SameStaff::useMap([901 => 1]);
        $this->step(901, $id, 'reject', ['reason' => '发起人没登记'])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    /** 临时关闭双审期间和以前一样：自己能过自己的，对照表读不到也不拦 */
    public function test_self_review_window_ignores_staff_map(): void
    {
        \Jdy2\OpsClient\SameStaff::useMap(null);
        \Jdy2\OpsClient\SameStaff::useMapFile('/nonexistent/map.json');
        try {
            config(['custops_ops.self_review_until' => now()->addDays(5)->toIso8601String()]);
            $id = $this->submit(900, 'suspend', ['reason_type' => 'overdue'])->assertStatus(201)->json('data.id');
            $this->approve(900, $id)->assertOk()->assertJsonPath('data.status', 'approved');
            // 到点自动恢复：这时才开始拦
            config(['custops_ops.self_review_until' => now()->subSecond()->toIso8601String()]);
            $this->submit(900, 'resume', [])->assertStatus(409)->assertJsonPath('code', 'STAFF_MAP_UNAVAILABLE');
        } finally {
            \Jdy2\OpsClient\SameStaff::useMapFile(null);
        }
    }
}
