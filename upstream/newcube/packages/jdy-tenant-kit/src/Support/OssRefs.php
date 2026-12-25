<?php

namespace Jdy2\TenantKit\Support;

/**
 * 打印模板正文里的 oss 文件引用（第二批 W1，G §5 ③「沙箱克隆时复制 oss 图片并改写打印模板里的引用」）。
 *
 * 认两种写法（上游打印设计器插图默认内嵌 data:URL，不涉及 oss；会指向 oss 的是：粘贴的 oss 地址、图片白名单里自家 oss 域名的链接、
 * 以后按文件 id 存的图片）：
 *   1. 字符串里出现 /oss/files/{id}（/raw、/content、/thumbnails、temporary-url 都是这个前缀）；
 *   2. 键名是 fileId / file_id / ossFileId / oss_file_id 的整数（或纯数字串）。
 * data:URL、BSON 对象（ObjectId、日期）原样不动。
 */
final class OssRefs
{
    private const KEY = '/^(oss_?)?file_?id$/i';

    private const URL = '#/oss/files/(\d+)#';

    /** @return list<int> 引用到的文件 id（去重、升序） */
    public static function find(mixed $data): array
    {
        $ids = [];
        self::walk($data, static function (int $id) use (&$ids): int {
            $ids[$id] = true;

            return $id;
        });
        $out = array_map('intval', array_keys($ids));
        sort($out);

        return $out;
    }

    /**
     * 按映射改写（旧 id → 新 id），不在映射里的原样保留。
     *
     * @param  array<int|string, int>  $map
     */
    public static function rewrite(mixed $data, array $map): mixed
    {
        if ($map === []) {
            return $data;
        }

        return self::walk($data, static fn (int $id): int => (int) ($map[$id] ?? $id));
    }

    private static function walk(mixed $v, callable $fn, ?string $key = null): mixed
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::walk($x, $fn, is_string($k) ? $k : null);
            }

            return $v;
        }
        if ($key !== null && preg_match(self::KEY, $key)) {
            if (is_int($v) && $v > 0) {
                return $fn($v);
            }
            if (is_string($v) && preg_match('/^[1-9]\d{0,18}$/', $v)) {
                return (string) $fn((int) $v);
            }
        }
        if (is_string($v) && ! str_starts_with($v, 'data:') && str_contains($v, '/oss/files/')) {
            return (string) preg_replace_callback(self::URL, static fn (array $m): string => '/oss/files/'.$fn((int) $m[1]), $v);
        }

        return $v;
    }
}
