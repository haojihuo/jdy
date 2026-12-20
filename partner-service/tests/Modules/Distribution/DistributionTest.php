<?php

namespace Tests\Modules\Distribution;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Core\CoreTestCase;

/**
 * 官网 Q4 · 分销中心（partner 侧）：内部口 subject（正常 / 拉黑 / 退出 / 除名 / 冻结仍计 / 口令）、伙伴端 overview / commissions（主体只从网关上下文推导、开关）。
 */
class DistributionTest extends CoreTestCase
{
    private function subjectState(int $sid): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/v1/internal/partner/distribution/subject?subject_id='.$sid, $this->internal(0, 'billing-service'));
    }

    public function test_internal_subject_status(): void
    {
        $mid = $this->activeMembership(100);
        $sid = $this->subjectId($mid);
        $this->subjectState($sid)->assertOk()->assertJsonPath('data.active', true)->assertJsonPath('data.partner_company_id', 100);
        DB::table('pt_memberships')->where('id', $mid)->update(['hold_flags' => json_encode(['PLATFORM_FROZEN'])]);
        $this->subjectState($sid)->assertJsonPath('data.active', true);
        DB::table('pt_memberships')->where('id', $mid)->update(['hold_flags' => json_encode(['EXPELLED'])]);
        $this->subjectState($sid)->assertJsonPath('data.active', false)->assertJsonPath('data.reason', 'expelled');
        DB::table('pt_memberships')->where('id', $mid)->update(['hold_flags' => json_encode([])]);
        $this->forceStatus($mid, 'EXITED');
        $this->subjectState($sid)->assertJsonPath('data.active', false)->assertJsonPath('data.reason', 'no_membership');
        $this->forceStatus($mid, 'ACTIVE');
        DB::table('pt_subjects')->where('id', $sid)->update(['status' => 'BLACKLISTED']);
        $this->subjectState($sid)->assertJsonPath('data.active', false)->assertJsonPath('data.reason', 'blacklisted');
        $this->subjectState(999999)->assertJsonPath('data.active', false)->assertJsonPath('data.reason', 'subject_missing');
        $this->getJson('/api/v1/internal/partner/distribution/subject', $this->internal())->assertStatus(422);
        $this->getJson('/api/v1/internal/partner/distribution/subject?subject_id='.$sid, ['X-Partner-Internal-Token' => 'wrong'])->assertStatus(403);
    }

    public function test_partner_endpoints_forward_own_subject(): void
    {
        $sid = $this->subjectId($this->activeMembership(100));
        $this->billingHook = function (string $method, string $path) {
            if (str_starts_with($path, '/commission/subjects/')) {
                return Http::response(['code' => 'OK', 'data' => ['path' => $path]]);
            }

            return null;
        };
        $this->getJson('/api/v1/partner/distribution/overview?subject_id=1', $this->gw(100))->assertOk()
            ->assertJsonPath('data.path', '/commission/subjects/'.$sid.'/distribution');
        $this->getJson('/api/v1/partner/distribution/commissions?status=DUE&revenue_type=SALE', $this->gw(100))->assertOk()
            ->assertJsonPath('data.path', '/commission/subjects/'.$sid.'/items');
        $url = (string) collect(Http::recorded())->map(fn ($p) => $p[0]->url())->filter(fn ($u) => str_contains($u, '/items'))->last();
        $this->assertStringContainsString('revenue_type=DISTRIBUTION', $url);
        $this->assertStringContainsString('status=DUE', $url);
        $this->getJson('/api/v1/partner/distribution/overview', $this->gw(999))->assertStatus(404);
        $this->getJson('/api/v1/partner/distribution/overview', $this->gw(100, 77, 'member'))->assertStatus(403);
        config(['distribution.enabled' => false]);
        $this->getJson('/api/v1/partner/distribution/overview', $this->gw(100))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
    }
}
