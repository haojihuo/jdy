<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Y3 只读代查看：网关逐请求审计用 side=support 写入，平台查询可按 side=support 筛；未知 side 仍拒绝。
 */
class SupportSideTest extends TestCase
{
    public function test_support_side_is_accepted_and_queryable(): void
    {
        $at = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
        $rec = [
            'kind' => 'audit', 'source_id' => 'sv-1', 'at' => $at, 'side' => 'support', 'company_id' => 12,
            'actor_user_id' => 900, 'actor_company_id' => 1, 'acting_as' => '300', 'module' => 'support', 'action' => 'support.view',
            'target_type' => 'support_session', 'target_id' => '5', 'approval_id' => '3', 'method' => 'GET',
            'route' => '/api/v1/forms/instances', 'status' => 200, 'result' => 'success', 'level' => 2, 'ip' => '10.1.2.3',
        ];
        $this->ingest([
            $rec,
            ['source_id' => 'sv-2', 'status' => 403, 'result' => 'denied', 'route' => '/api/v1/forms/instances/query', 'method' => 'POST'] + $rec,
            ['source_id' => 'tn-1', 'side' => 'tenant', 'module' => 'form', 'action' => 'form.save'] + $rec,
            ['source_id' => 'bad-1', 'side' => 'supporter'] + $rec,
        ])->assertOk()->assertJsonPath('data.accepted', 3);
        $this->assertSame(2, DB::table('audit_logs')->where('side', 'support')->count());

        $h = $this->admin();
        $res = $this->getJson('/api/v1/log/admin/audit?side=support&company_id=12', $h)->assertOk();
        $this->assertSame(2, $res->json('data.total'));
        $this->assertSame(['support'], array_values(array_unique(array_column($res->json('data.items'), 'side'))));
        $this->assertSame(1, $this->getJson('/api/v1/log/admin/audit?side=support&result=denied', $h)->json('data.total'));
        $this->getJson('/api/v1/log/admin/audit?side=supporter', $h)->assertStatus(422);
    }
}
