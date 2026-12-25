<?php

namespace Tests\Feature;

use App\Models\AiCompanyConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** XH：page-service 查「能不能用外部 AI」的内部接口：只读、要 AI 内部口令、只回这家企业的授权本身。 */
class InternalConsentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/ai/internal/tools/consent';

    public function test_token_is_required_and_only_consent_is_returned(): void
    {
        config(['atomic.acl_enabled' => true, 'atomic.internal_token' => 'ai-token', 'atomic.gateway_token_enforce' => false, 'tools.consent.default_allow' => false]);
        AiCompanyConsent::query()->updateOrCreate(['company_id' => 7], ['terms_acknowledged' => true, 'allow_external_ai' => true]);
        $h = ['X-Company-Id' => '7', 'X-User-Id' => '42'];
        $this->getJson(self::URL, $h)->assertStatus(403);
        $this->getJson(self::URL, $h + ['X-Ai-Internal-Token' => 'wrong'])->assertStatus(403);

        $r = $this->getJson(self::URL, $h + ['X-Ai-Internal-Token' => 'ai-token'])->assertOk();
        $r->assertJsonPath('data.allow_external_ai', true)->assertJsonPath('data.company_id', 7);
        $this->assertIsArray($r->json('data.providers'));
        $this->assertArrayNotHasKey('can_edit', (array) $r->json('data'));
        $this->getJson(self::URL, ['X-Company-Id' => '8', 'X-Ai-Internal-Token' => 'ai-token'])->assertOk()->assertJsonPath('data.allow_external_ai', false)->assertJsonPath('data.company_id', 8);
    }
}
