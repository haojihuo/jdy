<?php

namespace App\Speech;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 腾讯云语音识别 ·「一句话识别」（SentenceRecognition，一段最长 60 秒）。
 * 签名是腾讯云 API 3.0 的 TC3-HMAC-SHA256，和 Tools\Capabilities\TencentOcr 同一套，只是服务名和接口版本不同。
 *
 * 密钥见 config/speech.php。对方的原始报错只进日志（带错误码，不带密钥），给用户的是一句人话。
 */
class TencentAsr
{
    private const ENDPOINT = 'asr.tencentcloudapi.com';

    private const SERVICE = 'asr';

    private const VERSION = '2019-06-14';

    private const ACTION = 'SentenceRecognition';

    public function isConfigured(): bool
    {
        return (string) config('speech.asr.secret_id', '') !== '' && (string) config('speech.asr.secret_key', '') !== '';
    }

    /**
     * @return array{text: string, duration_ms: int, request_id: string}
     *
     * @throws SpeechException
     */
    public function recognize(WavAudio $audio): array
    {
        if (! $this->isConfigured()) {
            throw SpeechException::notConfigured();
        }

        $body = $this->call([
            'EngSerViceType' => (string) config('speech.asr.engine', '16k_zh'),
            // 1 = 音频数据放在请求体里
            'SourceType' => 1,
            'VoiceFormat' => 'wav',
            'Data' => base64_encode($audio->bytes),
            'DataLen' => strlen($audio->bytes),
            // 下面两项新版接口已经不要求了，老版本要求必填，带上不碍事
            'SubServiceType' => 2,
            'UsrAudioKey' => bin2hex(random_bytes(8)),
            'FilterPunc' => 0,
            'FilterModal' => max(0, min(2, (int) config('speech.asr.filter_modal', 1))),
            'ConvertNumMode' => (int) config('speech.asr.convert_num', 1) === 0 ? 0 : 1,
        ]);

        return [
            'text' => trim((string) ($body['Result'] ?? '')),
            'duration_ms' => (int) ($body['AudioDuration'] ?? 0),
            'request_id' => (string) ($body['RequestId'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function call(array $params): array
    {
        $secretId = (string) config('speech.asr.secret_id');
        $secretKey = (string) config('speech.asr.secret_key');
        $region = (string) config('speech.asr.region', '');

        $payload = json_encode($params, JSON_UNESCAPED_UNICODE);
        if (! is_string($payload)) {
            throw SpeechException::upstream('语音识别请求没能发出去，请再试一次。', true, 500);
        }

        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $contentType = 'application/json; charset=utf-8';
        $canonical = implode("\n", ['POST', '/', '', 'content-type:'.$contentType, 'host:'.self::ENDPOINT, '', 'content-type;host', hash('sha256', $payload)]);
        $scope = $date.'/'.self::SERVICE.'/tc3_request';
        $stringToSign = implode("\n", ['TC3-HMAC-SHA256', (string) $timestamp, $scope, hash('sha256', $canonical)]);
        $kDate = hash_hmac('sha256', $date, 'TC3'.$secretKey, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kDate, true);
        $kSigning = hash_hmac('sha256', 'tc3_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $headers = [
            'Authorization' => sprintf('TC3-HMAC-SHA256 Credential=%s/%s, SignedHeaders=content-type;host, Signature=%s', $secretId, $scope, $signature),
            'Content-Type' => $contentType,
            'X-TC-Action' => self::ACTION,
            'X-TC-Timestamp' => (string) $timestamp,
            'X-TC-Version' => self::VERSION,
        ];
        if ($region !== '') {
            $headers['X-TC-Region'] = $region;
        }

        try {
            $response = Http::timeout(max(5, (int) config('speech.asr.timeout', 20)))
                ->withHeaders($headers)
                ->withBody($payload, $contentType)
                ->post('https://'.self::ENDPOINT.'/');
        } catch (Throwable $e) {
            // 异常信息里可能带请求地址，不带密钥；只进日志
            Log::warning('speech.asr.request_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            throw SpeechException::upstream('语音识别服务暂时连不上，请稍后再试。', true);
        }

        if (! $response->successful()) {
            Log::warning('speech.asr.http_error', ['status' => $response->status()]);
            throw SpeechException::upstream('语音识别服务暂时不能用，请稍后再试。', $response->status() >= 500, 502);
        }

        $json = $response->json();
        $body = is_array($json) && is_array($json['Response'] ?? null) ? $json['Response'] : null;
        if ($body === null) {
            Log::warning('speech.asr.bad_response');
            throw SpeechException::upstream('语音识别服务返回的内容看不懂，请稍后再试。', true, 502);
        }
        if (is_array($body['Error'] ?? null)) {
            throw $this->failure((string) ($body['Error']['Code'] ?? 'Unknown'), (string) ($body['Error']['Message'] ?? ''), (string) ($body['RequestId'] ?? ''));
        }

        return $body;
    }

    /** 腾讯云的错误码 → 给用户看的话。分三类：我们这边没配好 / 对方忙 / 这段录音不行 */
    private function failure(string $code, string $message, string $requestId): SpeechException
    {
        $log = ['code' => $code, 'message' => mb_substr($message, 0, 200), 'request_id' => $requestId];

        // 密钥不对、没开通语音识别、欠费、免费额度用完：用户再试多少次都没用，要平台管理员处理
        foreach (['AuthFailure', 'UnauthorizedOperation', 'ResourceUnavailable', 'FailedOperation.UserNotRegistered', 'FailedOperation.ServiceIsolate', 'FailedOperation.UserHasNoFreeAmount', 'ResourceInsufficient'] as $prefix) {
            if (str_starts_with($code, $prefix)) {
                Log::error('speech.asr.account_problem', $log);

                return SpeechException::upstream('语音转文字暂时不能用，请联系平台管理员。');
            }
        }
        // 对方限流 / 内部错误：过一会儿再试有用
        foreach (['RequestLimitExceeded', 'LimitExceeded', 'InternalError', 'ServiceUnavailable'] as $prefix) {
            if (str_starts_with($code, $prefix)) {
                Log::warning('speech.asr.busy', $log);

                return SpeechException::upstream('语音识别服务正忙，请稍后再试。', true);
            }
        }
        // 其余（识别失败、音频数据不合要求、参数不对）都算「这一段没识别出来」
        Log::info('speech.asr.rejected', $log);

        return SpeechException::badAudio('这段话没有识别出来，请再说一遍。');
    }
}
