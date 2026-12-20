<?php

namespace App\Domain\Guide;

use App\Domain\Guide\Models\GuideBuild;
use App\Domain\Guide\Models\GuideEntry;
use App\Domain\Guide\Models\GuideImage;
use Illuminate\Support\Facades\DB;

/**
 * 重建资料库：把 resources/guide/kb/*.json 增量同步进库，再补向量。可重复执行，结果一样。
 *   - 文件里新的 → 新增；内容变了 → 更新；文件里没了 → 停用（status=removed，留着历史引用）；
 *   - 后台改过（edited）的不覆盖：代码版本有变化时放进 pending，由管理员选「用新版」或「保留我的」。
 */
class GuideBuilder
{
    public function __construct(private readonly Embedder $embedder) {}

    /** @return array<string, int|string|bool> */
    public function build(?int $actorId = null, ?string $actorName = null): array
    {
        $stats = ['files' => 0, 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'conflicts' => 0, 'images' => 0, 'embedded' => 0, 'embed_missing' => 0];
        $docs = [];
        foreach (glob(rtrim((string) config('guide.kb_path'), '/').'/*.json') ?: [] as $file) {
            $doc = json_decode((string) file_get_contents($file), true);
            if (! is_array($doc) || ! is_array($doc['entries'] ?? null)) {
                throw new \RuntimeException('资料文件格式不对：'.basename($file));
            }
            $stats['files']++;
            $docs[] = $doc;
        }
        if ($docs === []) {
            // 目录没同步过来时不能把全库标成「已移除」
            throw new \RuntimeException('没有找到资料文件，已停止重建');
        }

        DB::transaction(function () use ($docs, &$stats): void {
            $existing = GuideEntry::query()->get()->keyBy('key');
            $seen = [];
            foreach ($docs as $doc) {
                foreach ($doc['entries'] as $raw) {
                    $key = (string) ($raw['id'] ?? '');
                    if ($key === '' || isset($seen[$key])) {
                        throw new \RuntimeException('资料编号缺失或重复：'.$key);
                    }
                    $seen[$key] = true;
                    [$payload, $errors] = EntrySchema::clean($raw);
                    if ($errors !== []) {
                        throw new \RuntimeException("资料 {$key} 不合格：".implode('；', $errors));
                    }
                    $meta = ['module' => (string) $doc['module'], 'module_label' => (string) $doc['module_label']];
                    $hash = hash('sha256', json_encode([$payload, $meta], JSON_UNESCAPED_UNICODE));
                    $row = $existing->get($key);
                    if ($row === null) {
                        GuideEntry::query()->create(['key' => $key, 'source_hash' => $hash, 'status' => 'active', 'payload' => $payload] + $meta + self::columns($payload));
                        $stats['added']++;
                    } elseif ($row->source_hash === $hash && $row->status !== 'removed') {
                        $stats['unchanged']++;
                    } elseif ($row->edited) {
                        $row->update(['pending' => $payload, 'source_hash' => $hash]);
                        $stats['conflicts']++;
                    } else {
                        $row->update(['payload' => $payload, 'source_hash' => $hash, 'status' => $row->status === 'removed' ? 'active' : $row->status] + $meta + self::columns($payload));
                        $stats['updated']++;
                    }
                }
            }
            foreach ($existing as $key => $row) {
                // 后台新增的（没有 source_hash）和后台改过的不动
                if (! isset($seen[$key]) && $row->source_hash !== null && ! $row->edited && $row->status !== 'removed') {
                    $row->update(['status' => 'removed']);
                    $stats['removed']++;
                }
            }
        });

        $stats['images'] = $this->syncImages();
        $stats = array_merge($stats, $this->embedMissing());
        $stats['semantic'] = $this->embedder->available();
        GuideBuild::query()->create(['stats' => $stats + ($actorName === null ? [] : ['actor_name' => mb_substr($actorName, 0, 64)]), 'actor_id' => $actorId]);

        return $stats;
    }

    /** 给没有向量或内容变过的条目补向量；接口不通时留空，检索照常按关键词走 */
    public function embedMissing(): array
    {
        $todo = [];
        foreach (GuideEntry::query()->where('status', 'active')->get() as $e) {
            $texts = self::embedTexts($e);
            $hash = hash('sha256', $this->embedder->signature().'|'.implode('|', $texts));
            if ($e->embed_hash !== $hash || (string) $e->vectors === '') {
                $todo[] = [$e, $texts, $hash];
            }
        }
        $done = 0;
        foreach (array_chunk($todo, 16) as $chunk) {
            $vectors = $this->embedder->embed(array_merge(...array_map(static fn (array $t): array => $t[1], $chunk)));
            if ($vectors === null) {
                break;
            }
            $at = 0;
            foreach ($chunk as [$e, $texts, $hash]) {
                $e->forceFill(['vectors' => Embedder::pack(array_slice($vectors, $at, count($texts))), 'embed_hash' => $hash])->saveQuietly();
                $at += count($texts);
                $done++;
            }
        }

        return ['embedded' => $done, 'embed_missing' => count($todo) - $done];
    }

    /** @param array<string, mixed> $payload */
    public static function columns(array $payload): array
    {
        return ['title' => $payload['title'], 'support' => $payload['support'], 'audience' => $payload['audience']];
    }

    /** 每条两个向量：能力本身、用户会怎么问 */
    private static function embedTexts(GuideEntry $e): array
    {
        $p = (array) $e->payload;

        return [
            $e->module_label.' '.$e->title.'。'.($p['summary'] ?? '').' '.implode('；', array_merge((array) ($p['can'] ?? []), (array) ($p['cannot'] ?? []))),
            $e->title.'。'.implode(' ', (array) ($p['questions'] ?? [])).' '.implode(' ', (array) ($p['keywords'] ?? [])),
        ];
    }

    private function syncImages(): int
    {
        $n = 0;
        foreach (glob(rtrim((string) config('guide.img_path'), '/').'/*') ?: [] as $file) {
            $name = strtolower(basename($file));
            $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'mp4' => 'video/mp4'][pathinfo($name, PATHINFO_EXTENSION)] ?? null;
            $data = $mime === null ? '' : (string) file_get_contents($file);
            if ($data === '' || strlen($data) > (int) config($mime === 'video/mp4' ? 'guide.video_max_kb' : 'guide.image_max_kb') * 1024) {
                continue;
            }
            $sha = hash('sha256', $data);
            if (GuideImage::query()->where('name', $name)->where('sha256', $sha)->exists()) {
                continue;
            }
            GuideImage::query()->updateOrCreate(['name' => $name], ['mime' => $mime, 'sha256' => $sha, 'bytes' => strlen($data), 'data' => $data]);
            $n++;
        }

        return $n;
    }
}
