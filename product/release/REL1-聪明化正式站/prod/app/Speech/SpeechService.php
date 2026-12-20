<?php

namespace App\Speech;

use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * 语音转文字：一段录音进来 → 核授权 → 量时长 → 向 billing 预留 → 交给腾讯云识别 → 识别出文字才记用量。
 *
 * 计量（billing 的 asr_minutes，FLOW，单位分钟）：
 *  - 按这一段录音的实际时长记，精确到万分之一分钟；不满一分钟的零头 billing 会留着和下一段接着累计，所以是「按累计时长」；
 *  - 先预留、后识别：额度不够时 billing 回 402 QUOTA_EXCEEDED（或余额不足 INSUFFICIENT_BALANCE），原样给前端，
 *    这一段不会发给腾讯云；
 *  - 没识别出文字（静音、杂音）或识别失败：预留释放，不计时；
 *  - billing 暂时不可用：放行，用量进待补账（BillingClient 的老规矩，小操作不因为计费服务抖动而用不了）。
 */
class SpeechService
{
    public function __construct(
        private readonly TencentAsr $asr,
        private readonly BillingClient $billing,
        private readonly ExternalAiConsent $consent,
    ) {}

    /**
     * 现在能不能用、本月用了多少。任何登录成员可读：设计器里开开关时给提示，填表的人点「语音输入」前先问一下。
     *
     * @return array<string, mixed>
     */
    public function status(int $companyId): array
    {
        $quota = $this->quota($this->billing->entitlements($companyId));
        if ($quota !== null && $quota['exhausted']) {
            // 快照有 60 秒缓存：显示「用完了」之前重新问一次，刚升级 / 刚买了资源包的不该被旧数据挡住
            $quota = $this->quota($this->billing->entitlements($companyId, true)) ?? $quota;
        }

        return [
            'configured' => $this->asr->isConfigured(),
            'consent_required' => (bool) config('speech.require_consent', true),
            'consent_ok' => ! config('speech.require_consent', true)
                || $this->consent->speechAllowed($companyId, (string) config('speech.consent_provider')),
            // billing 没接 / 问不到时是 null：前端不显示用量，能不能用以识别时的回答为准
            'quota' => $quota,
            'max_seconds' => (float) config('speech.max_seconds', 60),
            'min_seconds' => (float) config('speech.min_seconds', 0.3),
        ];
    }

    /**
     * 权益快照里「语音转文字」这一项，整理成前端要的样子。billing 没接 / 问不到回 null。
     *
     * @param  array<string, mixed>|null  $snap
     * @return array{limit: float, used: float, available: ?float, pack_remaining: float, unit: string, unlimited: bool, overage: bool, exhausted: bool, upgrade_to: ?string}|null
     */
    private function quota(?array $snap): ?array
    {
        if ($snap === null) {
            return null;
        }
        $meter = BillingClient::meter($snap, (string) config('speech.meter')) ?? [];
        $num = static fn (string $k): ?float => is_numeric($meter[$k] ?? null) ? (float) $meter[$k] : null;

        // 快照里没有这一项（billing 还没装这个计量项）按 0 算，和 billing 判额时一致
        $limit = BillingClient::unrestricted($snap) ? -1.0 : ($num('limit') ?? 0.0);
        $used = $num('used') ?? 0.0;
        $pack = $num('pack_remaining') ?? 0.0;
        // 还能用多少 = 套餐剩的 + 资源包剩的 − 正在识别的；老快照没有这一项就自己算
        $available = $limit < 0 ? null : ($num('available') ?? max(0.0, $limit - $used + $pack));
        // 套餐额度用完以后能不能从余额接着用（余额续用）
        $overage = ! empty($snap['overage_enabled']) && ! empty($meter['can_overage']);

        return [
            'limit' => $limit,
            'used' => $used,
            'available' => $available,
            'pack_remaining' => $pack,
            'unit' => (string) ($meter['unit'] ?? '分钟'),
            'unlimited' => $limit < 0,
            'overage' => $overage,
            'exhausted' => $limit >= 0 && $available !== null && $available <= 0 && ! $overage,
            'upgrade_to' => isset($meter['upgrade_to']) ? (string) $meter['upgrade_to'] : null,
        ];
    }

    /**
     * @param  array<string, string>  $context  这段话是在哪填的（system_key / column_key / field_id / field_label），只用来记在用量明细里
     * @param  string|null  $clientKey  浏览器给这一段录音起的号（Idempotency-Key）：同一段重发不重复识别、不重复计时
     * @return array{text: string, seconds: float, minutes: float, billed: bool, replayed?: bool}
     *
     * @throws ToolException|BillingDenied
     */
    public function recognize(int $companyId, int $userId, string $audioBase64, array $context = [], ?string $clientKey = null): array
    {
        if (! $this->asr->isConfigured()) {
            throw SpeechException::notConfigured();
        }
        if (config('speech.require_consent', true)) {
            $this->consent->assertSpeechAllowed($companyId, (string) config('speech.consent_provider'));
        }

        $audio = WavAudio::fromBase64($audioBase64);
        $min = (float) config('speech.min_seconds', 0.3);
        $max = (float) config('speech.max_seconds', 60);
        if ($audio->seconds < $min) {
            throw SpeechException::badAudio('这段录音太短了，请再说一遍。');
        }
        // 留一点余量：前端按采样点数切段，正好切在上限上时别因为差几毫秒被拒
        if ($audio->seconds > $max + 0.5) {
            throw SpeechException::badAudio('一段录音最长 '.(int) $max.' 秒，请分段说。');
        }

        $replayKey = $this->replayKey($companyId, $userId, $clientKey);
        if ($replayKey !== null && is_array($cached = Cache::get($replayKey))) {
            return $cached + ['replayed' => true];
        }

        $this->throttle($companyId, $userId);

        $meter = (string) config('speech.meter');
        // 万分之一分钟是 billing 的最小精度；再短也至少记一个最小单位
        $minutes = max(0.0001, round($audio->seconds / 60, 4));
        $billingKey = 'speech:'.$companyId.':'.$userId.':'.Str::ulid();

        // 不够就在这里抛 BillingDenied（402 / 403，原样给前端）；这一段不会发出去
        $reservation = $this->billing->reserve($companyId, $meter, $minutes, $billingKey, 120, $userId, false);

        try {
            $result = $this->asr->recognize($audio);
        } catch (Throwable $e) {
            $this->billing->release($companyId, $reservation, $userId);

            throw $e;
        }

        $text = $result['text'];
        $billed = $text !== '';
        if ($billed) {
            $this->billing->commit($companyId, $meter, $minutes, $billingKey, [
                'ref_type' => 'speech',
                'ref_id' => $result['request_id'] !== '' ? $result['request_id'] : null,
                'detail' => array_filter([
                    'seconds' => round($audio->seconds, 2),
                    'chars' => mb_strlen($text),
                    'engine' => (string) config('speech.asr.engine', '16k_zh'),
                ] + $context, static fn ($v): bool => $v !== null && $v !== ''),
            ], $reservation, $userId);
        } else {
            // 没识别出文字（静音 / 杂音）：不计时
            $this->billing->release($companyId, $reservation, $userId);
        }

        Log::info('speech.recognized', [
            'company_id' => $companyId, 'user_id' => $userId,
            'seconds' => round($audio->seconds, 2), 'chars' => mb_strlen($text), 'billed' => $billed,
        ]);

        $out = ['text' => $text, 'seconds' => round($audio->seconds, 2), 'minutes' => $billed ? $minutes : 0.0, 'billed' => $billed];
        if ($replayKey !== null) {
            Cache::put($replayKey, $out, max(60, (int) config('speech.replay_seconds', 600)));
        }

        return $out;
    }

    private function replayKey(int $companyId, int $userId, ?string $clientKey): ?string
    {
        $clientKey = trim((string) $clientKey);
        if ($clientKey === '' || strlen($clientKey) > 200) {
            return null;
        }

        return 'speech:replay:'.$companyId.':'.$userId.':'.sha1($clientKey);
    }

    /** @throws SpeechException */
    private function throttle(int $companyId, int $userId): void
    {
        $limits = [
            "speech:u:{$companyId}:{$userId}" => (int) config('speech.rate.per_user_per_minute', 40),
            "speech:c:{$companyId}" => (int) config('speech.rate.per_company_per_minute', 600),
        ];
        foreach ($limits as $key => $max) {
            if ($max > 0 && RateLimiter::tooManyAttempts($key, $max)) {
                throw SpeechException::rateLimited(max(1, RateLimiter::availableIn($key)));
            }
        }
        foreach ($limits as $key => $max) {
            if ($max > 0) {
                RateLimiter::hit($key, 60);
            }
        }
    }
}
