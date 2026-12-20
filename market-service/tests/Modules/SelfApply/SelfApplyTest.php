<?php

namespace Tests\Modules\SelfApply;

use App\Modules\Core\Contracts\SellerWhitelist;
use App\Modules\Core\Services\Features;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** MS2 · SelfApply：伙伴申请 → 平台审核 → SellerWhitelist::add（MB 的实现这里用内存假的）；非伙伴、重复、开关、非平台 */
class SelfApplyTest extends TestCase
{
    use Ms2Fakes;

    public static array $added = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        Features::override(['self_apply' => true]);
        self::$added = [];
        $this->app->bind(SellerWhitelist::class, fn () => new class implements SellerWhitelist
        {
            public function contains(int $subjectId): bool
            {
                return in_array($subjectId, array_column(SelfApplyTest::$added, 0), true);
            }

            public function add(int $subjectId, string $source, int $operatorId): void
            {
                SelfApplyTest::$added[] = [$subjectId, $source, $operatorId];
            }
        });
    }

    private function body(): array
    {
        return ['contact_name' => '张三', 'contact_phone' => '13800000000', 'intro' => '做制造业 ERP 十年', 'product_types' => ['APP_SYSTEM', 'SERVICE'], 'samples' => ['https://example.com/case']];
    }

    public function test_apply_and_approve(): void
    {
        $this->postJson('/api/v1/market/partner/apply', $this->body(), $this->gw(5))->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
        $this->seller(7);
        $no = $this->postJson('/api/v1/market/partner/apply', $this->body(), $this->gw(70))->assertOk()->json('data.application_no');
        $this->postJson('/api/v1/market/partner/apply', $this->body(), $this->gw(70))->assertStatus(409);
        $this->postJson("/api/v1/market/admin/applications/$no/review", ['decision' => 'approve'], $this->gw(70))->assertStatus(403);
        $this->postJson("/api/v1/market/admin/applications/$no/review", ['decision' => 'reject'], $this->admin())->assertStatus(422);
        $this->postJson("/api/v1/market/admin/applications/$no/review", ['decision' => 'approve'], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame([[7, 'self_apply', 900]], self::$added);
        $this->getJson('/api/v1/market/partner/apply', $this->gw(70))->assertOk()->assertJsonPath('data.whitelisted', true);
        $this->postJson('/api/v1/market/partner/apply', $this->body(), $this->gw(70))->assertStatus(409);
    }

    public function test_switch_off(): void
    {
        Features::override(['self_apply' => false]);
        $this->seller(7);
        $this->postJson('/api/v1/market/partner/apply', $this->body(), $this->gw(70))->assertStatus(403)->assertJsonPath('data.feature', 'self_apply');
    }
}
