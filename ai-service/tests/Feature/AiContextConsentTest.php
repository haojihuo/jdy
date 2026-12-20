<?php

namespace Tests\Feature;

use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentService;
use App\Domain\Context\ExternalAiGate;
use App\Domain\Context\SessionContext;
use App\Domain\Generation\SessionService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Infrastructure\Llm\ModelRegistry;
use App\Models\AiCompanyConsent;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AIK 集成：附件上传 / 识别、联网调研受企业「外部 AI 授权」（ai_company_consents）约束——默认开启：
 * 没有授权记录 = 允许；超管明确关闭（有记录且 allow_external_ai=false）= 禁止；AI 系统设置里的开关可再关。
 * phpunit 缺省 AI_TOOL_CONSENT_DEFAULT_ALLOW=true，这里显式关掉，证明「没有记录 = 允许」不依赖小工具的缺省口径。
 */
class AiContextConsentTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $legacy;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        Storage::fake('local');
        config([
            'tools.consent.default_allow' => false,
            'ai_models.consent.required' => true,
            'ai_models.providers.kimi.api_key' => '',
            'ai_models.providers.zhipu.api_key' => '',
            'ai_models.providers.kimi.base_url' => 'https://kimi.test/v1',
        ]);
        $this->legacy = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->legacy);
    }

    private function newSession(int $company = 7): AiGenSession
    {
        return $this->app->make(SessionService::class)->create($company, 42, '做一个仓库入库管理系统');
    }

    private function headers(int $company = 7): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => '42'];
    }

    private function consent(int $company, array $flags): void
    {
        AiCompanyConsent::query()->updateOrCreate(['company_id' => $company], $flags + ['terms_acknowledged' => true]);
    }

    private function upload(AiGenSession $s, string $name, string $bytes)
    {
        return $this->postJson("/api/v1/ai/sessions/{$s->id}/attachments", [
            'filename' => $name,
            'content_base64' => base64_encode($bytes),
        ], $this->headers((int) $s->company_id));
    }

    public function test_no_consent_record_means_allowed_by_default(): void
    {
        $s = $this->newSession();
        $this->legacy->pushJson(['summary' => '说明', 'forms' => [], 'tables' => [], 'flows' => [], 'pages' => [], 'notes' => []]);
        $this->upload($s, 'a.txt', '入库单：物料名称')->assertStatus(201);
        $this->assertNull(ExternalAiGate::attachmentBlock(7, 'image'));
        $this->assertNull(ExternalAiGate::researchBlock(7));

        $ctx = $this->getJson("/api/v1/ai/sessions/{$s->id}/context", $this->headers())->assertOk();
        $this->assertTrue($ctx->json('data.capabilities.attachments.enabled'));
        $this->assertNull($ctx->json('data.capabilities.attachments.disabled_reason'));
        $this->assertNotSame('consent_required', $ctx->json('data.capabilities.research.reason'));
    }

    public function test_explicitly_turned_off_consent_blocks_upload_and_research(): void
    {
        $this->consent(7, ['allow_external_ai' => false]);
        $s = $this->newSession();
        $this->upload($s, 'a.txt', '入库单：物料名称')->assertStatus(422)->assertJsonPath('code', ExternalAiGate::CODE);
        $this->assertSame(0, AiSessionAttachment::query()->count());

        $ctx = $this->getJson("/api/v1/ai/sessions/{$s->id}/context", $this->headers())->assertOk();
        $this->assertFalse($ctx->json('data.capabilities.attachments.enabled'));
        $this->assertStringContainsString('关闭外部 AI', (string) $ctx->json('data.capabilities.attachments.disabled_reason'));
        $this->assertSame('consent_required', $ctx->json('data.capabilities.research.reason'));
        $this->assertSame([], $this->legacy->calls);
    }

    public function test_ai_settings_switch_can_turn_attachments_off_without_consent_record(): void
    {
        $s = $this->newSession();
        $this->putJson('/api/v1/ai/context/settings', ['attachments_enabled' => false, 'web_search_enabled' => false], $this->headers())->assertOk();
        $this->upload($s, 'a.txt', '入库单')->assertStatus(422);
        $caps = $this->getJson("/api/v1/ai/sessions/{$s->id}/context", $this->headers())->json('data.capabilities');
        $this->assertFalse($caps['attachments']['enabled']);
        $this->assertSame('company_disabled', $caps['research']['reason']);
    }

    public function test_images_and_files_need_their_own_flags(): void
    {
        $this->consent(7, ['allow_external_ai' => true, 'allow_images' => false, 'allow_files' => true]);
        $s = $this->newSession();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $this->upload($s, 'a.png', $png)->assertStatus(422)->assertJsonPath('code', ExternalAiGate::CODE);

        $this->legacy->pushJson(['summary' => '说明', 'forms' => [], 'tables' => [], 'flows' => [], 'pages' => [], 'notes' => []]);
        $id = $this->upload($s, 'a.txt', '入库单：物料名称')->assertStatus(201)->json('data.id');
        $this->assertSame('done', AiSessionAttachment::query()->findOrFail($id)->status);

        $caps = $this->getJson("/api/v1/ai/sessions/{$s->id}/context", $this->headers())->json('data.capabilities.attachments');
        $this->assertTrue($caps['enabled']);
        $this->assertFalse($caps['images_allowed']);
        $this->assertTrue($caps['files_allowed']);
    }

    public function test_revoked_consent_stops_analysis_before_anything_is_sent(): void
    {
        $this->consent(7, ['allow_external_ai' => true, 'allow_files' => true]);
        $s = $this->newSession();
        $a = $this->app->make(AttachmentService::class)->store($s, 42, 'a.txt', '入库单：物料名称');
        $this->consent(7, ['allow_external_ai' => false, 'allow_files' => false]);

        $out = $this->app->make(AttachmentService::class)->analyze($a);
        $this->assertSame('failed', $out->status);
        $this->assertStringContainsString('外部 AI', (string) $out->error);
        $this->assertSame([], $this->legacy->calls);
    }

    public function test_research_blocked_after_explicit_off_and_allowed_again_when_on(): void
    {
        config(['ai_models.providers.kimi.api_key' => 'test-kimi']);
        $kimi = new FakeDeepSeekClient(['provider' => 'kimi', 'model' => 'kimi-k3.1-pro', 'register_label' => false]);
        $this->app->make(ModelRegistry::class)->useClient('kimi:kimi-k3.1-pro', $kimi);
        Http::fake(['kimi.test/v1/tools/search' => Http::response(['search_results' => [['title' => 't', 'url' => 'https://e.test/a', 'snippet' => 's']]], 200)]);
        $s = $this->newSession();
        $ctx = $this->app->make(SessionContext::class);
        $this->consent(7, ['allow_external_ai' => false]);

        $r = $ctx->research($s->id, '仓库');
        $this->assertSame('skipped', $r['status']);
        $this->assertStringContainsString('外部 AI', (string) $r['message']);
        Http::assertNothingSent();

        $this->consent(7, ['allow_external_ai' => true]);
        $kimi->pushJson(['summary' => 'x', 'findings' => []]);
        $this->assertSame('done', $ctx->research($s->id, '仓库')['status']);

        // 关掉约束：回到只看 AG1 企业开关
        config(['ai_models.consent.required' => false]);
        $this->consent(7, ['allow_external_ai' => false]);
        $this->assertNull(ExternalAiGate::researchBlock(7));
    }
}
