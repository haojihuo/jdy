<?php

namespace Tests\Feature;

use App\Domain\Forms\FormInstanceService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（合作伙伴 F 包）：委托回滚内部口的口令与入参；以及它依赖的上游私有方法还在（上游改名时这里先红）。
 * X2：回滚参数只认 partner 兑换的票据（企业号不信请求体）。
 */
class Jdy2DelegationInstancesTest extends TestCase
{
    private const PATHS = [
        '/api/v1/internal/jdy2/instances/restore',
        '/api/v1/internal/jdy2/instances/revert',
        '/api/v1/internal/jdy2/instances/soft-delete',
    ];

    public function test_rejects_without_or_with_wrong_partner_token(): void
    {
        config(['jdy2_delegation.partner_internal_token' => 'ptok']);
        foreach (self::PATHS as $p) {
            $this->postJson($p, ['company_id' => 1])->assertStatus(403);
            $this->withHeaders(['X-Partner-Internal-Token' => 'nope'])->postJson($p, ['company_id' => 1])->assertStatus(403);
            // 通用内部口令不能代替 partner 口令
            $this->withHeaders(['X-Internal-Service-Token' => 'ptok'])->postJson($p, ['company_id' => 1])->assertStatus(403);
        }
    }

    public function test_closed_when_token_not_configured(): void
    {
        config(['jdy2_delegation.partner_internal_token' => '']);
        foreach (self::PATHS as $p) {
            $this->withHeaders(['X-Partner-Internal-Token' => ''])->postJson($p, [])->assertStatus(403);
        }
    }

    public function test_validates_input_with_token(): void
    {
        config(['jdy2_delegation.partner_internal_token' => 'ptok', 'jdy2_delegation.partner_url' => 'http://partner.stub']);
        $h = ['X-Partner-Internal-Token' => 'ptok'];
        // X2：没有票据一律 422，请求体里的参数不再被当成回滚依据
        foreach (self::PATHS as $p) {
            $this->withHeaders($h)->postJson($p, ['company_id' => 1, 'system_id' => 1, 'definition_id' => 1, 'instance_ids' => [str_repeat('a', 24)]])
                ->assertStatus(422);
        }
        // 票据兑换出来的参数同样要过校验
        $this->fakePartner(['company_id' => 1, 'system_id' => 1, 'definition_id' => 1, 'instance_ids' => ['../x']]);
        $this->withHeaders($h)->postJson(self::PATHS[0], ['ticket' => 't1'])->assertStatus(422);
        $this->fakePartner(['company_id' => 1, 'system_id' => 1, 'definition_id' => 1, 'instance_id' => str_repeat('a', 24), 'values' => []]);
        $this->withHeaders($h)->postJson(self::PATHS[1], ['ticket' => 't2'])->assertStatus(422); // 缺 expect_updated_at：撤销修改必须带版本校验
        // W3：restore 带的 revert（先改后删的前镜像）每条都必须有 values
        $id = str_repeat('a', 24);
        $this->fakePartner(['company_id' => 1, 'system_id' => 1, 'definition_id' => 1, 'instance_ids' => [$id], 'revert' => [$id => ['subform_values' => []]]]);
        $this->withHeaders($h)->postJson(self::PATHS[0], ['ticket' => 't3'])->assertStatus(422);
        $this->fakePartner(['company_id' => 1, 'system_id' => 1, 'definition_id' => 1, 'instance_ids' => [$id], 'revert' => 'x']);
        $this->withHeaders($h)->postJson(self::PATHS[0], ['ticket' => 't4'])->assertStatus(422);
    }

    public function test_invalid_ticket_is_rejected_and_partner_down_fails_closed(): void
    {
        config(['jdy2_delegation.partner_internal_token' => 'ptok', 'jdy2_delegation.partner_url' => 'http://partner.stub']);
        $h = ['X-Partner-Internal-Token' => 'ptok'];
        // Http::fake 的桩按登记顺序匹配、后登记的不覆盖前面的，所以用一个闭包按开关切换「票据无效」与「partner 挂了」
        $partnerDown = false;
        Http::fake(['partner.stub/*' => function () use (&$partnerDown) {
            return $partnerDown ? Http::response('down', 502) : Http::response(['code' => 'ROLLBACK_TICKET_INVALID', 'data' => null], 403);
        }]);
        $this->mock(FormInstanceService::class, fn ($m) => $m->shouldNotReceive('updateInstance', 'deleteInstance'));
        foreach (self::PATHS as $p) {
            $this->withHeaders($h)->postJson($p, ['ticket' => 'forged', 'company_id' => 7, 'system_id' => 1, 'definition_id' => 1,
                'instance_ids' => [str_repeat('a', 24)], 'instance_id' => str_repeat('a', 24), 'values' => [], 'expect_updated_at' => 'x'])
                ->assertStatus(403)->assertJson(['code' => 'ROLLBACK_TICKET_INVALID']);
        }
        Http::assertSent(fn ($r) => $r->url() === 'http://partner.stub/api/v1/internal/partner/data-changes/rollback-tickets/redeem'
            && $r->header('X-Partner-Internal-Token')[0] === 'ptok' && $r['action'] === 'restore' && $r['ticket'] === 'forged');

        $partnerDown = true;
        $this->withHeaders($h)->postJson(self::PATHS[1], ['ticket' => 't'])->assertStatus(503);
    }

    public function test_company_and_values_come_from_ticket_not_request_body(): void
    {
        config(['jdy2_delegation.partner_internal_token' => 'ptok', 'jdy2_delegation.partner_url' => 'http://partner.stub']);
        $id = str_repeat('b', 24);
        $this->fakePartner(['company_id' => 12, 'system_id' => 3, 'definition_id' => 900, 'instance_id' => $id, 'values' => ['f' => 1], 'expect_updated_at' => '2026-12-08 10:00:00', 'delegation_id' => 77]);
        $this->mock(FormInstanceService::class, function ($m) use ($id) {
            $m->shouldReceive('updateInstance')->once()->withArgs(fn (...$a) => $a[0] === 12 && $a[1] === 900 && $a[2] === $id && $a[3] === ['f' => 1] && $a[6] === 3
                && $a[9] === '2026-12-08 10:00:00')->andReturn([]);
        });
        // 请求体里写别家企业（999）和别的值：一律不采信
        $this->withHeaders(['X-Partner-Internal-Token' => 'ptok'])->postJson(self::PATHS[1], [
            'ticket' => 'good', 'company_id' => 999, 'system_id' => 5, 'definition_id' => 5, 'instance_id' => str_repeat('c', 24),
            'values' => ['f' => 'evil'], 'expect_updated_at' => 'x',
        ])->assertOk()->assertJsonPath('data.items.0.result', 'ok')->assertJsonPath('data.items.0.instance_id', $id);
    }

    /** @param array<string, mixed> $payload partner 兑换票据返回的参数 */
    private ?array $partnerPayload = null;

    /** 同一用例里多次调用只登记一次桩（Http::fake 后登记的不覆盖先登记的），之后只换返回的票据内容 */
    private function fakePartner(array $payload): void
    {
        $first = $this->partnerPayload === null;
        $this->partnerPayload = $payload;
        if ($first) {
            Http::fake(['partner.stub/*' => fn () => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $this->partnerPayload], 200)]);
        }
    }

    public function test_upstream_helpers_still_exist(): void
    {
        foreach (['indexTable', 'instancesColl', 'ensureMysqlIndexTable', 'resolveDefinitionColumnScope', 'updateInstance', 'deleteInstance'] as $m) {
            $this->assertTrue(method_exists(FormInstanceService::class, $m), $m);
        }
        $this->assertTrue(defined(FormInstanceService::class.'::ERR_INSTANCE_STALE'));
    }
}
