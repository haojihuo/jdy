<?php

namespace Tests\Feature;

use App\Billing\AiService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** S19 M2：页面助手查「外部 AI 授权」要走 ai-service 的内部接口并带口令；以前不带口令打业务接口，ai-service 一开拦截就按「没授权」算。 */
class AiConsentTokenTest extends TestCase
{
    public function test_consent_is_read_from_the_internal_route_with_token(): void
    {
        Cache::flush();
        config(['assistant.ai_service_url' => 'http://ai.test', 'assistant.ai_internal_token' => 'ai-token']);
        Http::fake(fn (Request $r) => $r->header('X-Ai-Internal-Token') === ['ai-token'] && str_contains($r->url(), '/api/v1/ai/internal/tools/consent')
            ? Http::response(['data' => ['allow_external_ai' => true, 'providers' => []]])
            : Http::response(['code' => 'INTERNAL_TOKEN_REQUIRED'], 403));

        $this->assertTrue(app(AiService::class)->dataAllowed(7, 42));
        Http::assertSent(fn (Request $r) => $r->header('X-Company-Id') === ['7'] && $r->header('X-User-Id') === ['42']);
    }
}
