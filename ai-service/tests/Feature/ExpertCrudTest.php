<?php

namespace Tests\Feature;

use App\Models\AiExpert;
use App\Models\AiExpertPack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 专家的可见性与可写性。
 *
 * 这里钉的是一条产品规则：内置专家全租户共用一份，只有平台公司能改。它没有
 * 独立的中间件把关，而是散在服务层每个写方法前的一句 assertWritable —— 正是
 * 那种漏一处就默默放开的地方，所以逐个动作都测。
 */
class ExpertCrudTest extends TestCase
{
    use RefreshDatabase;

    /** @param bool $platform 模拟网关判定「平台公司的超管」后盖的那个头 */
    private function headers(int $companyId = 7, bool $platform = false): array
    {
        return array_filter([
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => '42',
            'X-Platform-Company' => $platform ? '1' : null,
        ]);
    }

    private function builtin(): AiExpert
    {
        return AiExpert::query()->create([
            'company_id' => null,
            'code' => 'safety_production',
            'name' => '安全生产专家',
            'status' => AiExpert::STATUS_ACTIVE,
        ]);
    }

    public function test_tenant_sees_builtin_and_own_experts_but_not_other_tenants(): void
    {
        $this->builtin();

        AiExpert::query()->create(['company_id' => 7, 'code' => 'mine', 'name' => '我家的专家']);
        AiExpert::query()->create(['company_id' => 9, 'code' => 'theirs', 'name' => '别家的专家']);

        $codes = collect($this->getJson('/api/v1/ai/experts', $this->headers())
            ->assertOk()
            ->json('data'))
            ->pluck('code')
            ->all();

        $this->assertEqualsCanonicalizing(['safety_production', 'mine'], $codes);
    }

    /** 内置专家排在最前：下拉里它才是那个「一般人该选的」 */
    public function test_builtin_experts_are_listed_first(): void
    {
        AiExpert::query()->create(['company_id' => 7, 'code' => 'mine', 'name' => '我家的专家', 'sort_order' => 0]);
        $this->builtin();

        $first = $this->getJson('/api/v1/ai/experts', $this->headers())->json('data.0');

        $this->assertSame('safety_production', $first['code']);
        $this->assertTrue($first['is_builtin']);
    }

    public function test_tenant_cannot_write_a_builtin_expert(): void
    {
        $expert = $this->builtin();

        foreach (['PUT', 'DELETE'] as $method) {
            $this->json($method, "/api/v1/ai/experts/{$expert->id}", ['name' => '改个名'], $this->headers())
                ->assertStatus(403)
                ->assertJsonPath('code', 'EXPERT_READONLY');
        }

        $this->postJson("/api/v1/ai/experts/{$expert->id}/packs", ['pack' => ['modules' => []]], $this->headers())
            ->assertStatus(403);

        $this->assertSame('安全生产专家', $expert->refresh()->name);
    }

    public function test_platform_company_can_write_a_builtin_expert(): void
    {
        $expert = $this->builtin();

        $this->putJson(
            "/api/v1/ai/experts/{$expert->id}",
            ['name' => '安全生产专家（修订）'],
            $this->headers(platform: true),
        )->assertOk();

        $this->assertSame('安全生产专家（修订）', $expert->refresh()->name);
    }

    /** 租户建的专家只能落到自己名下，哪怕它自称内置 */
    public function test_tenant_cannot_forge_a_builtin_expert(): void
    {
        $this->postJson('/api/v1/ai/experts', [
            'code' => 'erp',
            'name' => '离散型 ERP 专家',
            'is_builtin' => true,
        ], $this->headers())->assertCreated()->assertJsonPath('data.is_builtin', false);

        $this->assertSame(7, AiExpert::query()->where('code', 'erp')->value('company_id'));
    }

    public function test_expert_of_another_tenant_is_not_found(): void
    {
        $expert = AiExpert::query()->create(['company_id' => 9, 'code' => 'theirs', 'name' => '别家的专家']);

        $this->getJson("/api/v1/ai/experts/{$expert->id}", $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('code', 'EXPERT_NOT_FOUND');
    }

    /**
     * 每存一次知识包都出新版本，且只有最新那版是 current。
     *
     * 版本而非覆盖是刻意的：生成中的会话记着自己用的是哪一版，中途换蓝本会让
     * 目录和字段对不上。
     */
    public function test_saving_a_pack_creates_a_new_current_version(): void
    {
        $expert = AiExpert::query()->create(['company_id' => 7, 'code' => 'mine', 'name' => '我家的专家']);

        foreach (['risk_control', 'hazard'] as $key) {
            $this->postJson("/api/v1/ai/experts/{$expert->id}/packs", [
                'pack' => ['modules' => [['key' => $key, 'name' => $key, 'forms' => [
                    ['key' => 'frm_'.$key, 'name' => '台账', 'fields' => [['code' => 'a', 'label' => 'A']]],
                ]]]],
            ], $this->headers())->assertCreated();
        }

        $packs = AiExpertPack::query()->where('expert_id', $expert->id)->orderBy('version')->get();

        $this->assertSame([1, 2], $packs->pluck('version')->all());
        $this->assertSame([false, true], $packs->pluck('is_current')->all());
        // 统计在服务端算好存下来，列表页不必自己数一遍
        $this->assertSame(1, $packs->last()->stats_json['forms']);
        $this->assertSame('hazard', $expert->refresh()->knowledgePack()->modules()[0]['key']);
    }

    /** 回滚只是把旧版本重新标成 current，不删掉后来的 */
    public function test_activating_an_older_pack_version_rolls_back(): void
    {
        $expert = AiExpert::query()->create(['company_id' => 7, 'code' => 'mine', 'name' => '我家的专家']);

        foreach (['v1', 'v2'] as $key) {
            $this->postJson("/api/v1/ai/experts/{$expert->id}/packs", [
                'pack' => ['modules' => [['key' => $key, 'name' => $key]]],
            ], $this->headers())->assertCreated();
        }

        $this->postJson("/api/v1/ai/experts/{$expert->id}/packs/1/activate", [], $this->headers())->assertOk();

        $this->assertSame(1, $expert->refresh()->currentPack()->version);
        $this->assertSame(2, AiExpertPack::query()->where('expert_id', $expert->id)->max('version'));
    }

    /** 同一租户里 code 撞了自动让路，不要为了一个编码把新建流程堵住 */
    public function test_duplicate_code_gets_a_suffix(): void
    {
        foreach ([1, 2] as $_) {
            $this->postJson('/api/v1/ai/experts', ['code' => 'erp', 'name' => 'ERP 专家'], $this->headers())
                ->assertCreated();
        }

        $this->assertEqualsCanonicalizing(
            ['erp', 'erp_2'],
            AiExpert::query()->where('company_id', 7)->pluck('code')->all(),
        );
    }
}
