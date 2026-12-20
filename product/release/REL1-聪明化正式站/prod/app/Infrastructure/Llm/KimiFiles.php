<?php

namespace App\Infrastructure\Llm;

use App\Infrastructure\DeepSeek\DeepSeekException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Kimi 文件解析（官方文档 platform.kimi.com/docs/api/files，2026-12 核对）：
 *   POST {base}/files            multipart：file、purpose=file-extract → {id, filename, ..., status | extract_status}
 *   GET  {base}/files/{id}/content → 解析出的正文（JSON，content 字段是 Markdown；也兼容直接回纯文本）
 *   DELETE {base}/files/{id}     用完删掉（组织存储默认 10 GiB 上限）
 * 图片不再支持 file-extract，图片走 vision（data URL）。单文件上限 100 MiB（我们自己的上限远小于它）。
 *
 * 按「file」用途的端点链挑第一个配了密钥的 Kimi 端点；没有就返回 null，调用方退回本地抽取。
 */
class KimiFiles
{
    public function __construct(private readonly ModelRegistry $registry, private readonly ModelHealth $health) {}

    public function available(): bool
    {
        return $this->endpoint() !== null;
    }

    public function endpoint(): ?Endpoint
    {
        foreach ($this->health->order('file', $this->registry->chain('file')) as $e) {
            if ($e->provider === 'kimi' && $this->registry->hasKey($e)) {
                return $e;
            }
        }

        return null;
    }

    /**
     * @return array{text: string, endpoint: string}
     *
     * @throws DeepSeekException
     */
    public function extract(string $bytes, string $filename, bool $deleteAfter = true): array
    {
        $e = $this->endpoint();
        if ($e === null) {
            throw new DeepSeekException('没有配置 Kimi，无法用文件解析接口。');
        }
        $conn = $this->registry->connection($e);
        $http = fn () => Http::withToken($conn['api_key'])
            ->timeout(max(30, $conn['timeout']))
            ->connectTimeout($conn['connect_timeout'])
            ->acceptJson();

        // 连不上 / 超时时 Http 抛的是 ConnectionException：包成 DeepSeekException::transport，
        // 调用方（AttachmentService）才会退回本地抽取，主备状态也记得上（XA · RA P2-10）
        try {
            $upload = $http()->attach('file', $bytes, $filename)->post($conn['base'].'/files', ['purpose' => 'file-extract']);
        } catch (\Throwable $ex) {
            $this->health->failed('file', $e, 'upload: '.$ex->getMessage(), true, 'transport');
            throw DeepSeekException::transport($ex->getMessage());
        }
        if (! $upload->successful()) {
            $err = DeepSeekException::http($upload->status(), mb_substr((string) $upload->body(), 0, 500));
            $this->health->failed('file', $e, 'upload HTTP '.$upload->status(), true, FailoverPolicy::classify($err, 'kimi')['code']);
            throw $err;
        }
        $fileId = (string) ($upload->json('id') ?? '');
        if ($fileId === '') {
            throw DeepSeekException::notJson(mb_substr((string) $upload->body(), 0, 200));
        }

        try {
            try {
                $content = $http()->get($conn['base'].'/files/'.rawurlencode($fileId).'/content');
            } catch (\Throwable $ex) {
                $this->health->failed('file', $e, 'content: '.$ex->getMessage(), true, 'transport');
                throw DeepSeekException::transport($ex->getMessage());
            }
            if (! $content->successful()) {
                $err = DeepSeekException::http($content->status(), mb_substr((string) $content->body(), 0, 500));
                $this->health->failed('file', $e, 'content HTTP '.$content->status(), true, FailoverPolicy::classify($err, 'kimi')['code']);
                throw $err;
            }
            $json = $content->json();
            $text = is_array($json) ? (string) ($json['content'] ?? $json['text'] ?? '') : (string) $content->body();
            $this->health->succeeded('file', $e);
            $this->health->used('file', $e);

            return ['text' => $text, 'endpoint' => $e->id];
        } finally {
            if ($deleteAfter) {
                try {
                    $http()->delete($conn['base'].'/files/'.rawurlencode($fileId));
                } catch (\Throwable $ex) {
                    Log::info('ai.kimi.file_delete_failed', ['error' => ModelHealth::scrub($ex->getMessage())]);
                }
            }
        }
    }
}
