<?php

namespace App\Domain\Guide;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** 文本向量（智谱 embedding）。任何失败都返回 null：检索退回关键词，问答不中断。 */
class Embedder
{
    public function available(): bool
    {
        return (bool) config('guide.embedding.enabled') && trim((string) config('ai_models.providers.zhipu.api_key', '')) !== '';
    }

    /** 换型号 / 换维度后旧向量要作废，拼进条目的 embed_hash */
    public function signature(): string
    {
        return config('guide.embedding.model').':'.config('guide.embedding.dimensions');
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>>|null  与入参同序，已归一化
     */
    public function embed(array $texts): ?array
    {
        if ($texts === [] || ! $this->available()) {
            return $texts === [] ? [] : null;
        }
        $out = [];
        try {
            foreach (array_chunk($texts, (int) config('guide.embedding.batch', 32)) as $chunk) {
                $res = Http::withToken(trim((string) config('ai_models.providers.zhipu.api_key')))
                    ->timeout((int) config('guide.embedding.timeout', 15))->connectTimeout(5)->retry(2, 400, throw: false)
                    ->post(rtrim((string) config('ai_models.providers.zhipu.base_url'), '/').'/embeddings', [
                        'model' => config('guide.embedding.model'),
                        'input' => array_map(static fn (string $t): string => mb_substr($t, 0, 1800), $chunk),
                        'dimensions' => config('guide.embedding.dimensions'),
                    ]);
                $rows = $res->successful() ? (array) $res->json('data', []) : [];
                if (count($rows) !== count($chunk)) {
                    Log::warning('guide.embedding_failed', ['status' => $res->status(), 'want' => count($chunk), 'got' => count($rows)]);

                    return null;
                }
                usort($rows, static fn ($a, $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
                foreach ($rows as $r) {
                    $out[] = self::normalize(array_map('floatval', (array) ($r['embedding'] ?? [])));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('guide.embedding_failed', ['exception' => $e::class]);

            return null;
        }

        return $out;
    }

    /** @param list<list<float>> $vectors */
    public static function pack(array $vectors): string
    {
        return implode('|', array_map(static fn (array $v): string => base64_encode(pack('g*', ...$v)), $vectors));
    }

    /** @return list<list<float>> */
    public static function unpack(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        return array_map(static fn (string $p): array => array_values(unpack('g*', (string) base64_decode($p)) ?: []), explode('|', $raw));
    }

    /** @param list<float> $v @return list<float> */
    private static function normalize(array $v): array
    {
        $n = sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $v)));

        return $n > 0 ? array_map(static fn (float $x): float => $x / $n, $v) : $v;
    }
}
