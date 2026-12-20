<?php

namespace Tests\Feature;

use App\Speech\WavAudio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * 语音转文字（表单输入框的「语音输入」）：
 * 录音格式和时长怎么认 → 发给腾讯云的请求长什么样 → 时长怎么记进 billing（预留 / 提交 / 释放）→
 * 额度不够、没授权、没配置、对方报错时怎么回 → 同一段重发不重复计 → 普通成员也能用。
 */
class SpeechRecognizeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/ai/speech/recognize';

    /** @var list<array{status: int, body: array<string, mixed>}> 腾讯云依次回什么 */
    private array $answers = [];

    /** @var list<ClientRequest> 发给腾讯云的请求 */
    private array $asked = [];

    private ?BillingFake $billing = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'speech.asr.secret_id' => 'AKIDunittest',
            'speech.asr.secret_key' => 'unit-test-secret',
            'speech.asr.region' => '',
            'speech.asr.engine' => '16k_zh',
            'atomic.company_url' => 'http://company.stub',
        ]);

        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'asr.tencentcloudapi.com')) {
                $this->asked[] = $request;
                $next = array_shift($this->answers) ?? ['status' => 500, 'body' => ['error' => '测试没有安排这次回答']];

                return Http::response($next['body'], $next['status']);
            }
            if (str_starts_with($url, BillingFake::URL)) {
                // 交给 BillingFake::install() 自己挂的那一个（Http::fake 的每个回调都会被调一遍，这里再处理就记成两次了）
                return null;
            }
            if (str_contains($url, '/internal/admin-perm/effective')) {
                return Http::response(['permission_level' => 'employee'], 200);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    /** 一段指定时长的录音（16 kHz、16 位、单声道），base64 */
    private function audio(float $seconds, int $rate = 16000): string
    {
        $pcm = str_repeat("\x00\x10", (int) round(16000 * $seconds));
        $wav = WavAudio::wrap($pcm);
        if ($rate !== 16000) {
            // 把文件头里的采样率改掉（偏移 24）
            $wav = substr($wav, 0, 24).pack('V', $rate).substr($wav, 28);
        }

        return base64_encode($wav);
    }

    private function said(string $text): array
    {
        return ['status' => 200, 'body' => ['Response' => ['Result' => $text, 'AudioDuration' => 6000, 'RequestId' => 'req-1']]];
    }

    private function failed(string $code): array
    {
        return ['status' => 200, 'body' => ['Response' => ['Error' => ['Code' => $code, 'Message' => 'x'], 'RequestId' => 'req-e']]];
    }

    private function withBilling(float $limit = 10, float $used = 0): BillingFake
    {
        $this->billing = BillingFake::install();
        $this->billing->company(7, ['asr_minutes' => ['type' => 'FLOW', 'limit' => $limit, 'used' => $used, 'unit' => '分钟']]);

        return $this->billing;
    }

    // ---------- 录音本身 ----------

    public function test_wav_duration_is_measured_from_the_audio_bytes(): void
    {
        $this->assertEqualsWithDelta(6.0, WavAudio::fromBase64($this->audio(6))->seconds, 0.001);
        // 文件头里的数据长度写成 0（边录边写的文件）：按实际字节数算
        $wav = base64_decode($this->audio(2));
        $broken = substr($wav, 0, 40).pack('V', 0).substr($wav, 44);
        $this->assertEqualsWithDelta(2.0, WavAudio::fromBytes($broken)->seconds, 0.001);
        // data: 前缀也认
        $this->assertEqualsWithDelta(1.0, WavAudio::fromBase64('data:audio/wav;base64,'.$this->audio(1))->seconds, 0.001);
    }

    public function test_bad_audio_is_rejected_before_anything_is_sent_or_charged(): void
    {
        $fake = $this->withBilling();
        foreach ([
            base64_encode('这不是录音'),
            '%%%不是 base64%%%',
            $this->audio(2, 8000),   // 采样率不对
            $this->audio(0.1),       // 太短
            $this->audio(61),        // 超过一段的上限
        ] as $audio) {
            $this->postJson(self::URL, ['audio' => $audio], $this->headers())
                ->assertStatus(400)
                ->assertJsonPath('code', 'SPEECH_BAD_AUDIO');
        }
        $this->postJson(self::URL, [], $this->headers())->assertStatus(422);

        $this->assertSame([], $this->asked);
        $this->assertSame([], $fake->calls('/reserve'));
        $this->assertSame([], $fake->commits);
    }

    // ---------- 识别 + 计时 ----------

    public function test_recognize_returns_text_and_meters_the_duration_in_minutes(): void
    {
        $fake = $this->withBilling(10, 0);
        $this->answers = [$this->said('配电箱门没有关。')];

        $this->postJson(self::URL, [
            'audio' => $this->audio(6),
            'context' => ['system_key' => '5', 'column_key' => '208', 'field_id' => 'scene_desc', 'field_label' => '现场综合描述'],
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.text', '配电箱门没有关。')
            ->assertJsonPath('data.billed', true)
            ->assertJsonPath('data.seconds', 6)
            ->assertJsonPath('data.minutes', 0.1);

        // 发给腾讯云的：接口、版本、签名里的服务名、音频参数
        $this->assertCount(1, $this->asked);
        $req = $this->asked[0];
        $this->assertSame('https://asr.tencentcloudapi.com/', $req->url());
        $this->assertSame('SentenceRecognition', $req->header('X-TC-Action')[0]);
        $this->assertSame('2019-06-14', $req->header('X-TC-Version')[0]);
        $this->assertSame([], $req->header('X-TC-Region'));
        $this->assertStringStartsWith('TC3-HMAC-SHA256 Credential=AKIDunittest/', $req->header('Authorization')[0]);
        $this->assertStringContainsString('/asr/tc3_request', $req->header('Authorization')[0]);
        $this->assertStringNotContainsString('unit-test-secret', $req->header('Authorization')[0]);
        $sent = json_decode($req->body(), true);
        $this->assertSame('16k_zh', $sent['EngSerViceType']);
        $this->assertSame(1, $sent['SourceType']);
        $this->assertSame('wav', $sent['VoiceFormat']);
        $this->assertSame(44 + 6 * 32000, $sent['DataLen']);
        $this->assertSame($sent['DataLen'], strlen(base64_decode($sent['Data'])));

        // billing：预留 0.1 分钟 → 提交 0.1 分钟（同一笔预留），明细里记着时长和在哪填的
        $reserves = $fake->calls('/reserve');
        $this->assertCount(1, $reserves);
        $this->assertSame('asr_minutes', $reserves[0]['body']['meter']);
        $this->assertEqualsWithDelta(0.1, $reserves[0]['body']['qty'], 0.00001);
        $this->assertCount(1, $fake->commits);
        $commit = array_values($fake->commits)[0];
        $this->assertSame('asr_minutes', $commit['meter']);
        $this->assertEqualsWithDelta(0.1, $commit['qty'], 0.00001);
        $this->assertSame('r1', $commit['reservation_id']);
        $this->assertSame('speech', $commit['ref_type']);
        $this->assertSame('req-1', $commit['ref_id']);
        $this->assertSame(42, $commit['user_id']);
        $this->assertEquals(6, $commit['detail']['seconds']);
        $this->assertSame(8, $commit['detail']['chars']);
        $this->assertSame('scene_desc', $commit['detail']['field_id']);
        $this->assertSame([], $fake->released);
    }

    public function test_seconds_accumulate_as_fractions_of_a_minute(): void
    {
        $fake = $this->withBilling(10, 0);
        $this->answers = [$this->said('一'), $this->said('二'), $this->said('三')];
        foreach ([2.5, 7, 20] as $seconds) {
            $this->postJson(self::URL, ['audio' => $this->audio($seconds)], $this->headers())->assertOk();
        }

        $total = array_sum(array_map(static fn (array $c): float => (float) $c['qty'], $fake->commits));
        // 2.5 + 7 + 20 = 29.5 秒 ≈ 0.4917 分钟（每段四舍五入到万分之一分钟）
        $this->assertEqualsWithDelta(29.5 / 60, $total, 0.0002);
    }

    public function test_quota_exhausted_is_passed_through_and_nothing_is_sent_out(): void
    {
        $fake = $this->withBilling(10, 10);

        $this->postJson(self::URL, ['audio' => $this->audio(6)], $this->headers())
            ->assertStatus(402)
            ->assertJsonPath('code', 'QUOTA_EXCEEDED')
            ->assertJsonPath('data.meter', 'asr_minutes');

        $this->assertSame([], $this->asked);
        $this->assertSame([], $fake->commits);
    }

    public function test_plan_without_speech_minutes_is_denied(): void
    {
        $fake = $this->withBilling(0, 0);

        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(402)
            ->assertJsonPath('code', 'QUOTA_EXCEEDED');
        $this->assertSame([], $this->asked);
        $this->assertSame([], $fake->commits);
    }

    public function test_silence_is_not_charged(): void
    {
        $fake = $this->withBilling();
        $this->answers = [$this->said('')];

        $this->postJson(self::URL, ['audio' => $this->audio(4)], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.text', '')
            ->assertJsonPath('data.billed', false)
            ->assertJsonPath('data.minutes', 0);

        $this->assertSame([], $fake->commits);
        $this->assertSame(['r1'], $fake->released);
    }

    public function test_upstream_failures_release_the_reservation_and_hide_the_raw_error(): void
    {
        $fake = $this->withBilling();
        $this->answers = [
            $this->failed('FailedOperation.UserNotRegistered'),
            $this->failed('AuthFailure.SignatureFailure'),
            $this->failed('RequestLimitExceeded'),
            $this->failed('FailedOperation.ErrorRecognize'),
            ['status' => 500, 'body' => ['oops' => true]],
        ];

        $res = $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(503)->assertJsonPath('code', 'SPEECH_UPSTREAM')->assertJsonPath('retryable', false);
        $this->assertStringNotContainsString('UserNotRegistered', (string) $res->getContent());
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(503)->assertJsonPath('code', 'SPEECH_UPSTREAM');
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(503)->assertJsonPath('code', 'SPEECH_UPSTREAM')->assertJsonPath('retryable', true);
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(400)->assertJsonPath('code', 'SPEECH_BAD_AUDIO');
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(502)->assertJsonPath('code', 'SPEECH_UPSTREAM');

        $this->assertSame([], $fake->commits);
        $this->assertCount(5, $fake->released);
    }

    public function test_same_segment_sent_twice_is_recognized_and_charged_once(): void
    {
        $fake = $this->withBilling();
        $this->answers = [$this->said('只算一次。'), $this->said('不该走到这里')];
        // 号放在请求体里（网关透传不带 Idempotency-Key 头）
        $body = ['audio' => $this->audio(5), 'key' => 'seg-0001'];

        $this->postJson(self::URL, $body, $this->headers())->assertOk()->assertJsonPath('data.text', '只算一次。');
        $this->postJson(self::URL, $body, $this->headers())
            ->assertOk()
            ->assertJsonPath('data.text', '只算一次。')
            ->assertJsonPath('data.replayed', true);

        $this->assertCount(1, $this->asked);
        $this->assertCount(1, $fake->commits);

        // 别人用同一个号不会拿到这个人的结果
        $this->postJson(self::URL, ['audio' => $this->audio(5)], $this->headers(7, 43) + ['Idempotency-Key' => 'seg-0001'])
            ->assertOk()->assertJsonPath('data.text', '不该走到这里');
    }

    public function test_too_many_segments_per_minute_are_throttled(): void
    {
        config(['speech.rate.per_user_per_minute' => 2]);
        $this->answers = [$this->said('一'), $this->said('二'), $this->said('三')];

        $this->postJson(self::URL, ['audio' => $this->audio(1)], $this->headers())->assertOk();
        $this->postJson(self::URL, ['audio' => $this->audio(1)], $this->headers())->assertOk();
        $this->postJson(self::URL, ['audio' => $this->audio(1)], $this->headers())
            ->assertStatus(429)
            ->assertJsonPath('code', 'SPEECH_RATE_LIMITED');
        $this->assertCount(2, $this->asked);
    }

    // ---------- 没配置 / 没授权 ----------

    public function test_not_configured(): void
    {
        config(['speech.asr.secret_id' => '', 'speech.asr.secret_key' => '']);

        $this->getJson('/api/v1/ai/speech/status', $this->headers())->assertOk()->assertJsonPath('data.configured', false);
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(503)
            ->assertJsonPath('code', 'SPEECH_NOT_CONFIGURED');
        $this->assertSame([], $this->asked);
    }

    public function test_company_without_external_ai_consent_is_refused_unless_the_requirement_is_off(): void
    {
        config(['tools.consent.default_allow' => false]);
        $this->answers = [$this->said('可以了。')];

        $this->getJson('/api/v1/ai/speech/status', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.consent_required', true)
            ->assertJsonPath('data.consent_ok', false);
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())
            ->assertStatus(403)
            ->assertJsonPath('code', 'TOOL_CONSENT_REQUIRED');
        $this->assertSame([], $this->asked);

        config(['speech.require_consent' => false]);
        $this->getJson('/api/v1/ai/speech/status', $this->headers())->assertJsonPath('data.consent_ok', true);
        $this->postJson(self::URL, ['audio' => $this->audio(3)], $this->headers())->assertOk()->assertJsonPath('data.text', '可以了。');
    }

    // ---------- 状态 / 权限 ----------

    public function test_status_shows_this_months_usage(): void
    {
        $this->withBilling(120, 37);

        $this->getJson('/api/v1/ai/speech/status', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.consent_ok', true)
            ->assertJsonPath('data.quota.limit', 120)
            ->assertJsonPath('data.quota.used', 37)
            ->assertJsonPath('data.quota.unit', '分钟')
            ->assertJsonPath('data.quota.unlimited', false)
            ->assertJsonPath('data.quota.available', 83)
            ->assertJsonPath('data.quota.exhausted', false)
            ->assertJsonPath('data.max_seconds', 60);

        // 用完了：显示之前会重新问一次 billing（快照有缓存）；资源包里还有的不算用完
        $this->billing->company(9, ['asr_minutes' => ['type' => 'FLOW', 'limit' => 10, 'used' => 10, 'unit' => '分钟']]);
        $before = count($this->billing->calls('/entitlements'));
        $this->getJson('/api/v1/ai/speech/status', $this->headers(9))->assertOk()->assertJsonPath('data.quota.exhausted', true);
        $this->assertSame($before + 2, count($this->billing->calls('/entitlements')));
        $this->billing->company(10, ['asr_minutes' => ['type' => 'FLOW', 'limit' => 10, 'used' => 10, 'unit' => '分钟', 'pack_remaining' => 300, 'available' => 300]]);
        $this->getJson('/api/v1/ai/speech/status', $this->headers(10))
            ->assertOk()
            ->assertJsonPath('data.quota.exhausted', false)
            ->assertJsonPath('data.quota.pack_remaining', 300);
        // 不受限的企业（平台 / 内部版）
        $this->billing->company(11, [], [], ['exempt' => true]);
        $this->getJson('/api/v1/ai/speech/status', $this->headers(11))
            ->assertOk()
            ->assertJsonPath('data.quota.unlimited', true)
            ->assertJsonPath('data.quota.exhausted', false);

        // 没接 billing：不给用量
        $this->billing = null;
        config(['billing.enabled' => false]);
        $this->getJson('/api/v1/ai/speech/status', $this->headers(8))->assertOk()->assertJsonPath('data.quota', null);
    }

    public function test_any_member_can_use_it_without_ai_workbench_permission(): void
    {
        config(['atomic.acl_enabled' => true]);
        $this->answers = [$this->said('普通成员也能用。')];

        // 这个人没有 AI 工作台权限
        $this->getJson('/api/v1/ai/systems', $this->headers())->assertStatus(403);

        $this->getJson('/api/v1/ai/speech/status', $this->headers())->assertOk();
        $this->postJson(self::URL, ['audio' => $this->audio(2)], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.text', '普通成员也能用。');

        // 没带企业 / 用户的照样拒
        $this->postJson(self::URL, ['audio' => $this->audio(2)], [])->assertStatus(401);
    }
}
