<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * 分片上传的临时会话（overlay 新增文件）。
 *
 * 正式站前面的 CDN / WAF 会拦十几 MB 以上的请求体，大文件只能切成小片传。每个会话一个目录：
 *   <root>/<id>/meta.json   企业、用户、文件名、大小、业务域……；完成后写入 result，重复「完成」直接回同一条记录
 *   <root>/<id>/data        按偏移写入的文件本体（各片写各自的位置，收齐就是成品，不用再合并）
 *   <root>/<id>/p/<n>       第 n 片已收齐的标记
 * 目录在 storage/app 下，不在 public 里，外面访问不到。超过 chunk_idle_minutes 没有新片的会话，下次有人开始上传时清掉。
 */
final class Jdy2ChunkUploads
{
    public static function partBytes(): int
    {
        return max(1, (int) config('jdy2_oss.chunk_part_mb', 4)) * 1048576;
    }

    /**
     * @param  array<string, mixed>  $meta  要有 enterprise_id、user_id、size
     * @return array<string, mixed>
     */
    public static function create(array $meta): array
    {
        $id = bin2hex(random_bytes(16));
        $meta += ['id' => $id, 'part_bytes' => self::partBytes(), 'created_at' => time()];
        $meta['parts'] = (int) ceil($meta['size'] / $meta['part_bytes']);
        $dir = self::dir($id);
        if (! @mkdir($dir.'/p', 0770, true) && ! is_dir($dir.'/p')) {
            throw new RuntimeException('创建上传目录失败');
        }
        self::save($meta);

        return $meta;
    }

    /** 只认同一个企业、同一个人开的会话；别人的按不存在处理 */
    public static function find(string $id, int $companyId, int $userId): ?array
    {
        $meta = self::read($id);

        return $meta !== null && $meta['enterprise_id'] === $companyId && $meta['user_id'] === $userId ? $meta : null;
    }

    /** 第 $n 片（从 1 数）应有的字节数 */
    public static function expectedBytes(array $meta, int $n): int
    {
        return $n < $meta['parts'] ? $meta['part_bytes'] : $meta['size'] - ($meta['parts'] - 1) * $meta['part_bytes'];
    }

    public static function writePart(array $meta, int $n, UploadedFile $part): void
    {
        $dir = self::dir($meta['id']);
        $in = @fopen($part->getRealPath(), 'rb');
        $out = @fopen($dir.'/data', 'cb');
        try {
            if ($in === false || $out === false || fseek($out, ($n - 1) * $meta['part_bytes']) !== 0
                || stream_copy_to_stream($in, $out) !== self::expectedBytes($meta, $n) || ! fflush($out)) {
                throw new RuntimeException('分片保存失败，请重试');
            }
        } finally {
            foreach ([$in, $out] as $h) {
                if (is_resource($h)) {
                    fclose($h);
                }
            }
        }
        if (! @touch($dir.'/p/'.$n) || ! @touch($dir.'/meta.json')) {
            throw new RuntimeException('分片保存失败，请重试');
        }
    }

    /** @return list<int> 还没收到的片号 */
    public static function missing(array $meta): array
    {
        $dir = self::dir($meta['id']).'/p/';

        return array_values(array_filter(range(1, $meta['parts']), static fn (int $n): bool => ! is_file($dir.$n)));
    }

    /**
     * 独占执行「完成」。网络中断后客户端会重发完成请求：第二个请求在这里等第一个做完，再读到它写下的 result。
     *
     * @template T
     *
     * @param  callable(array<string, mixed>): T  $fn  参数是拿到锁之后重新读的 meta
     * @return T|null 会话已经不在了回 null
     */
    public static function exclusively(string $id, callable $fn): mixed
    {
        $lock = @fopen(self::dir($id).'/lock', 'cb');
        if ($lock === false) {
            return null;
        }
        try {
            flock($lock, LOCK_EX);
            clearstatcache();
            $meta = self::read($id);

            return $meta === null ? null : $fn($meta);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function asUploadedFile(array $meta): UploadedFile
    {
        return new UploadedFile(self::dir($meta['id']).'/data', $meta['filename'], null, UPLOAD_ERR_OK, true);
    }

    /** 记下结果、删掉文件本体；会话留着，到期再清 */
    public static function finish(array $meta, array $result): void
    {
        self::save($meta + ['result' => $result]);
        @unlink(self::dir($meta['id']).'/data');
    }

    public static function delete(string $id): void
    {
        $dir = self::dir($id);
        foreach (array_merge(glob($dir.'/p/*') ?: [], glob($dir.'/*') ?: []) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir.'/p');
        @rmdir($dir);
    }

    /**
     * 清掉过期会话，并统计还在传的。
     *
     * @return array{user: int, company_bytes: int, all_bytes: int} 本人在传的个数；本企业、全部在传的申报大小
     */
    public static function sweep(int $companyId, int $userId): array
    {
        $idle = max(10, (int) config('jdy2_oss.chunk_idle_minutes', 120)) * 60;
        $stat = ['user' => 0, 'company_bytes' => 0, 'all_bytes' => 0];
        foreach (glob(self::root().'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
                continue;
            }
            $at = @filemtime($dir.'/meta.json') ?: (@filemtime($dir) ?: 0);
            if ($at < time() - $idle) {
                self::delete($id);

                continue;
            }
            $meta = self::read($id);
            if ($meta === null || isset($meta['result'])) {
                continue;
            }
            $stat['all_bytes'] += $meta['size'];
            if ($meta['enterprise_id'] === $companyId) {
                $stat['company_bytes'] += $meta['size'];
                $stat['user'] += $meta['user_id'] === $userId ? 1 : 0;
            }
        }

        return $stat;
    }

    public static function root(): string
    {
        $root = (string) config('jdy2_oss.chunk_dir', '');
        $root = $root !== '' ? $root : storage_path('app/jdy2-chunk-uploads');
        if (! is_dir($root) && ! @mkdir($root, 0770, true) && ! is_dir($root)) {
            throw new RuntimeException('创建上传目录失败');
        }

        return $root;
    }

    private static function dir(string $id): string
    {
        // 路由已限定格式；这里再判一次，id 直接拼进路径
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new RuntimeException('上传编号不正确');
        }

        return self::root().'/'.$id;
    }

    private static function read(string $id): ?array
    {
        $raw = @file_get_contents(self::dir($id).'/meta.json');
        $meta = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($meta) && isset($meta['id'], $meta['enterprise_id'], $meta['user_id'], $meta['size'], $meta['parts'], $meta['part_bytes']) ? $meta : null;
    }

    private static function save(array $meta): void
    {
        $file = self::dir($meta['id']).'/meta.json';
        $tmp = $file.'.'.bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false || ! @rename($tmp, $file)) {
            throw new RuntimeException('保存上传信息失败');
        }
    }
}
