<?php

namespace App\Modules\Promo\Zhenyin;

use App\Support\PartnerException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 帧印（jianji）API 客户端。地址与 Key 来自 config('promo.zhenyin')（jdy2.conf → .env），不写死。
 * 接口见 jianji/README.md「API 摘要」：鉴权 Authorization: Bearer zy_live_...，错误 {"error":{"code","message","details"}}。
 * 帧印侧的错误一律转成 PartnerException：4xx → ZHENYIN_REJECTED（带帧印错误码），5xx / 连不上 → UPSTREAM_UNAVAILABLE。
 */
class ZhenyinClient
{
    public function configured(): bool
    {
        return (string) config('promo.zhenyin.base_url') !== '' && (string) config('promo.zhenyin.api_key') !== '';
    }

    /** 上传素材（底片视频 / Logo 图片），返回帧印素材视图 {id, kind, mime, size_bytes, duration, ...} */
    public function uploadAsset(string $bytes, string $filename, string $mime): array
    {
        if ($bytes === '') {
            throw new PartnerException('PROMO_EMPTY_FILE', '文件是空的', 422);
        }
        $res = $this->send(fn (PendingRequest $h) => $h->timeout((int) config('promo.zhenyin.upload_timeout'))
            ->attach('file', $bytes, $filename, ['Content-Type' => $mime])
            ->post($this->url('/v1/assets')));

        return (array) $res->json();
    }

    /** 新建模板，返回 {id, editor_url, editor_url_expires_at, ...} */
    public function createTemplate(string $name, string $aspect, ?string $sampleAssetId, ?string $returnUrl): array
    {
        $body = array_filter([
            'name' => mb_substr($name, 0, 80),
            'aspect' => $aspect,
            'aspect_policy' => 'pad',   // 底片比例不一致时补边，不直接拒绝
            'editor_expires_in' => (int) config('promo.zhenyin.editor_ttl'),
            'sample_asset_id' => $sampleAssetId,
            'return_url' => $returnUrl,
        ], static fn ($v) => $v !== null && $v !== '');

        return (array) $this->send(fn (PendingRequest $h) => $h->post($this->url('/v1/templates'), $body))->json();
    }

    /** 重新签发编辑链接 {url, expires_at, mode} */
    public function editorSession(string $templateId, string $mode, ?string $returnUrl): array
    {
        $body = array_filter(['mode' => $mode, 'expires_in' => (int) config('promo.zhenyin.editor_ttl'), 'return_url' => $returnUrl], static fn ($v) => $v !== null && $v !== '');

        return (array) $this->send(fn (PendingRequest $h) => $h->post($this->url('/v1/templates/'.rawurlencode($templateId).'/editor-sessions'), $body))->json();
    }

    /** 模板详情（含最新版本号与变量清单） */
    public function template(string $templateId): array
    {
        return (array) $this->send(fn (PendingRequest $h) => $h->get($this->url('/v1/templates/'.rawurlencode($templateId))))->json();
    }

    /** 版本快照 {version, doc, variables, ...} */
    public function version(string $templateId, int $version): array
    {
        return (array) $this->send(fn (PendingRequest $h) => $h->get($this->url('/v1/templates/'.rawurlencode($templateId).'/versions/'.$version)))->json();
    }

    /** 出片。$idempotencyKey 防重复提交（帧印按租户 + 键去重；同键不同内容 409） */
    public function createRender(array $body, string $idempotencyKey): array
    {
        return (array) $this->send(fn (PendingRequest $h) => $h->withHeaders(['Idempotency-Key' => $idempotencyKey])->post($this->url('/v1/renders'), $body))->json();
    }

    public function render(string $renderId): array
    {
        return (array) $this->send(fn (PendingRequest $h) => $h->get($this->url('/v1/renders/'.rawurlencode($renderId))))->json();
    }

    /**
     * 下载成片到本地临时文件（流式写盘，超过上限中止）。成片地址是帧印签名链接（/files/...?exp&sig），
     * 只接受与 PROMO_ZHENYIN_BASE_URL 同源的地址，防止回调被伪造成让我们去下任意地址（SSRF）。
     */
    public function download(string $url, string $toFile): int
    {
        $base = parse_url((string) config('promo.zhenyin.base_url'));
        $u = parse_url($url);
        if (! is_array($u) || ! is_array($base) || ($u['scheme'] ?? '') !== ($base['scheme'] ?? '') || strtolower($u['host'] ?? '') !== strtolower($base['host'] ?? '')
            || ($u['port'] ?? null) !== ($base['port'] ?? null) || ! str_starts_with((string) ($u['path'] ?? ''), '/files/')) {
            throw new PartnerException('ZHENYIN_BAD_OUTPUT', '成片地址不是帧印的签名链接', 502);
        }
        $max = (int) config('promo.zhenyin.max_output_mb') * 1024 * 1024;
        try {
            $res = Http::timeout((int) config('promo.zhenyin.fetch_timeout'))->withOptions(['sink' => $toFile, 'allow_redirects' => false])->get($url);
        } catch (ConnectionException $e) {
            @unlink($toFile);
            throw PartnerException::upstream('zhenyin', '成片下载失败：'.$e->getMessage());
        }
        if (! $res->successful()) {
            @unlink($toFile);
            throw new PartnerException('ZHENYIN_FETCH_FAILED', '成片下载失败（HTTP '.$res->status().'）', 502, ['status' => $res->status()]);
        }
        clearstatcache(true, $toFile);
        $size = is_file($toFile) ? (int) filesize($toFile) : 0;
        if ($size === 0) {
            // 没走 sink 的情况（测试替身）：响应体在内存里，写盘。真实请求 sink 已经写好，不会进这里
            $body = $res->body();
            if ($body !== '' && strlen($body) <= $max) {
                file_put_contents($toFile, $body);
                $size = strlen($body);
            }
        }
        if ($size <= 0 || $size > $max) {
            @unlink($toFile);
            throw new PartnerException($size <= 0 ? 'ZHENYIN_FETCH_FAILED' : 'ZHENYIN_OUTPUT_TOO_LARGE', $size <= 0 ? '成片是空文件' : '成片超过大小上限', 502);
        }

        return $size;
    }

    private function url(string $path): string
    {
        return config('promo.zhenyin.base_url').$path;
    }

    /** @param callable(PendingRequest):Response $fn */
    private function send(callable $fn): Response
    {
        if (! $this->configured()) {
            throw new PartnerException('ZHENYIN_NOT_CONFIGURED', '视频服务（帧印）未配置', 503);
        }
        $h = Http::timeout((int) config('promo.zhenyin.timeout'))->acceptJson()->withToken((string) config('promo.zhenyin.api_key'));
        try {
            $res = $fn($h);
        } catch (ConnectionException $e) {
            Log::warning('promo.zhenyin_unreachable', ['error' => $e->getMessage()]);
            throw PartnerException::upstream('zhenyin', '视频服务暂时连不上');
        }
        if ($res->successful()) {
            return $res;
        }
        $code = (string) ($res->json('error.code') ?? 'http_'.$res->status());
        $msg = (string) ($res->json('error.message') ?? '');
        Log::info('promo.zhenyin_rejected', ['status' => $res->status(), 'code' => $code]);
        if ($res->status() >= 500 || $res->status() === 429) {
            throw new PartnerException('UPSTREAM_UNAVAILABLE', '视频服务繁忙，请稍后再试', 503, ['service' => 'zhenyin', 'zy_code' => $code]);
        }
        throw new PartnerException('ZHENYIN_REJECTED', '视频服务拒绝了请求：'.($msg !== '' ? mb_substr($msg, 0, 200) : $code), $res->status() === 404 ? 404 : 422,
            ['zy_code' => $code, 'zy_status' => $res->status(), 'details' => $res->json('error.details')]);
    }
}
