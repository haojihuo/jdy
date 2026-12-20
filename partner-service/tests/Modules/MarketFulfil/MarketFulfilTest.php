<?php

namespace Tests\Modules\MarketFulfil;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Sandbox\Services\Upstreams;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Delegation\DelegationTestCase;

/**
 * MS2 · MarketFulfil：P8 自动合作（origin = market、幂等、复用已有合作）、P9 委托草稿（先判委托总开关；范围要客户勾的登记 MANUAL 并自动关联）、
 * 委托事件转发 market、试装沙箱建 / 删（判沙箱开关、伪委托号）、内部口令。
 */
class MarketFulfilTest extends DelegationTestCase
{
    /** @var list<array> */
    public array $sbx = [];

    private function url(string $p): string
    {
        return '/api/v1/internal/partner/market/fulfil/'.$p;
    }

    private function draftBody(array $types, int $line = 1): array
    {
        return ['company_id' => 500, 'subject_id' => $this->partnerSid, 'membership_id' => $this->partnerMid, 'order_no' => 'MO20261210000001', 'line_no' => $line,
            'order_line_id' => 1000 + $line, 'work_order_no' => 'SV2026121000000'.$line, 'types' => $types, 'requirement_md' => '市场服务订单'];
    }

    public function test_internal_token_required(): void
    {
        $this->postJson($this->url('cooperations'), [])->assertStatus(403)->assertJsonPath('code', 'PARTNER_FORBIDDEN');
    }

    public function test_cooperation_created_and_idempotent(): void
    {
        $body = ['company_id' => 800, 'subject_id' => $this->partnerSid, 'membership_id' => $this->partnerMid, 'order_no' => 'MO1', 'line_no' => 1, 'ref' => 'SV1'];
        $id = $this->postJson($this->url('cooperations'), $body, $this->internal())->assertOk()->assertJsonPath('data.created', true)->json('data.cooperation_id');
        $c = DB::table('pd_cooperations')->where('id', $id)->first();
        $this->assertSame(['market', 'accepted', '800:'.$this->partnerSid], [$c->origin, $c->status, $c->active_key]);
        $this->postJson($this->url('cooperations'), $body, $this->internal())->assertOk()->assertJsonPath('data.cooperation_id', $id)->assertJsonPath('data.created', false);
        // 已有生效合作（500）：直接复用
        $existing = (int) DB::table('pd_cooperations')->where('company_id', 500)->value('id');
        $this->postJson($this->url('cooperations'), ['company_id' => 500, 'ref' => 'SV2'] + $body, $this->internal())->assertOk()->assertJsonPath('data.cooperation_id', $existing);
        $this->assertSame(2, DB::table('pd_cooperations')->count());
        $this->assertTrue(DB::table('pd_coop_events')->where('cooperation_id', $id)->where('event_type', 'market_created')->exists());
    }

    public function test_draft_respects_delegation_switch_and_forwards_events(): void
    {
        config(['partner.delegation_enabled' => false]);
        $this->postJson($this->url('delegation-drafts'), $this->draftBody(['build_new']), $this->internal())->assertStatus(403)->assertJsonPath('data.feature', 'delegation');
        $this->assertSame(0, DB::table('dlg_delegations')->count());
        config(['partner.delegation_enabled' => true]);
        $d = $this->postJson($this->url('delegation-drafts'), $this->draftBody(['build_new']), $this->internal())->assertOk()->assertJsonPath('data.state', 'DRAFT')->json('data');
        $row = DB::table('dlg_delegations')->where('id', $d['delegation_id'])->first();
        $this->assertSame([500, $this->partnerSid, 'DRAFT'], [(int) $row->customer_company_id, (int) $row->partner_subject_id, $row->status]);
        // 幂等
        $this->postJson($this->url('delegation-drafts'), $this->draftBody(['build_new']), $this->internal())->assertOk()->assertJsonPath('data.delegation_id', $d['delegation_id']);
        // 数据维护要客户勾栏目：登记 MANUAL
        $this->postJson($this->url('delegation-drafts'), $this->draftBody(['data'], 2), $this->internal())->assertOk()->assertJsonPath('data.state', 'MANUAL');

        // 委托事件 → 外发箱（market partner-events），带工单号
        PartnerEvents::emit('delegation.accepted', ['delegation_id' => $d['delegation_id'], 'delegation_no' => $d['delegation_no']], 'delegation.accepted:'.$d['delegation_id']);
        $ob = DB::table('pt_outbox')->where('kind', 'MARKET_FULFIL_EVENT')->first();
        $p = json_decode($ob->payload, true);
        $this->assertSame(['fulfil.delegation.accepted', 'SV20261210000001'], [$p['type'], $p['work_order_no']]);
        // 客户自己新建发给该服务商的委托 → 关联到 MANUAL 工单
        $own = app(DelegationService::class)->createDraft(500, 50, ['types' => ['build_new'], 'partner_subject_id' => $this->partnerSid]);
        PartnerEvents::emit('delegation.created', ['delegation_id' => (int) $own->id, 'delegation_no' => $own->no], 'delegation.created:'.$own->id);
        $this->assertSame((int) $own->id, (int) DB::table('pmf_delegation_links')->where('work_order_no', 'SV20261210000002')->value('delegation_id'));
        $this->assertSame(2, DB::table('pt_outbox')->where('kind', 'MARKET_FULFIL_EVENT')->count());
        // 没关联的委托事件不外发
        $x = app(DelegationService::class)->createDraft(500, 50, ['types' => ['build_new'], 'partner_subject_id' => $this->partnerSid]);
        PartnerEvents::emit('delegation.created', ['delegation_id' => (int) $x->id, 'delegation_no' => $x->no], 'delegation.created:'.$x->id);
        $this->assertSame(2, DB::table('pt_outbox')->where('kind', 'MARKET_FULFIL_EVENT')->count());
    }

    public function test_trial_sandbox_create_and_destroy(): void
    {
        $test = $this;
        $this->app->instance(Upstreams::class, new class($test) extends Upstreams
        {
            public function __construct(private $t) {}

            public function createSandboxCompany(int $originCompanyId, int $delegationId, string $delegationNo): array
            {
                $this->t->sbx[] = ['create', $originCompanyId, $delegationId, $delegationNo];

                return ['sandbox_company_id' => 9001];
            }

            public function markUsersSandbox(int $sandboxCompanyId, int $delegationId): array
            {
                $this->t->sbx[] = ['mark', $sandboxCompanyId, $delegationId];

                return [];
            }

            public function destroySandboxCompany(int $sandboxCompanyId): array
            {
                $this->t->sbx[] = ['destroy', $sandboxCompanyId];

                return [];
            }

            public function unmarkUsersSandbox(int $sandboxCompanyId): array
            {
                return [];
            }

            public function revokeSandboxGrant(int $sandboxCompanyId): array
            {
                return [];
            }
        });
        config(['partner.sandbox_enabled' => false]);
        $this->postJson($this->url('trial-sandboxes'), ['trial_no' => 'DT1', 'origin_company_id' => 500], $this->internal())->assertStatus(403)->assertJsonPath('data.feature', 'sandbox');
        config(['partner.sandbox_enabled' => true]);
        $this->postJson($this->url('trial-sandboxes'), ['trial_no' => 'DT1', 'origin_company_id' => 500], $this->internal())->assertOk()->assertJsonPath('data.sandbox_company_id', 9001);
        $this->postJson($this->url('trial-sandboxes'), ['trial_no' => 'DT1', 'origin_company_id' => 500], $this->internal())->assertOk()->assertJsonPath('data.sandbox_company_id', 9001);
        $pseudo = 8000000000 + (int) DB::table('pmf_trial_sandboxes')->where('trial_no', 'DT1')->value('id');
        $this->assertSame(['create', 500, $pseudo, 'DEMO-DT1'], $this->sbx[0]);
        $this->assertSame(1, count(array_filter($this->sbx, fn ($x) => $x[0] === 'create')));
        $this->deleteJson($this->url('trial-sandboxes/DT1'), [], $this->internal())->assertOk()->assertJsonPath('data.state', 'DESTROYED');
        $this->assertContains(['destroy', 9001], $this->sbx);
        $this->deleteJson($this->url('trial-sandboxes/NOPE'), [], $this->internal())->assertStatus(404);
    }
}
