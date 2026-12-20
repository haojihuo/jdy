<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：数据维护委托（生产）下，委托 token 能打开哪些 OSS 文件。
 *
 * 为什么要单独管：oss/files/{id}、/raw、/temporary-url、/thumbnails 只按「文件属于本企业」放行（Jdy2OssGuard），
 * 而文件 id 是自增整数——委托人可以挨个试，读到范围外栏目甚至整个企业的附件。网关从文件 id 看不出它挂在哪个栏目，
 * 所以反过来只放「委托人在范围内合法见过的文件」：
 *   1. 本委托自己上传的文件（POST oss/files 的响应 id）；
 *   2. 本委托读（view）范围内表单实例时，**附件 / 图片类型字段**（按表单定义的字段类型判断）的值里的文件。
 * X2 修 R1 P1-1：原来扫整个响应里任意字符串的 /oss/files/{id} 和任意「像文件的对象」，而这些内容正是委托人自己能写的——
 * 在文本字段里写 /oss/files/123 再读回来，名单就多了 123。现在：
 *   - 只看定义里 type 为附件 / 图片的字段，自由文本一律不扫；
 *   - 只从读响应收集，写操作的响应不收；
 *   - 敏感字段（企业勾了打码的）里的附件不进名单；
 *   - 写附件字段时，值里的文件 id 必须已在名单里（自己上传或读到过的），不能把别处的文件 id 塞进附件字段再读回来（见 Guard）。
 * 不在名单里的一律 403。名单按委托单存在网关缓存里，与委托 token 同寿命（8 小时），最多记 5000 个。
 * 沙箱模式不走这里：沙箱企业里只有克隆出来的系统和样例数据。
 */
final class Jdy2DelegationFiles
{
    private const MAX = 5000;

    private const TTL = 8 * 3600;

    /** 表单设计器里值为文件的字段类型（upstream vueweb form-designer/types/schema.ts 的 FieldType） */
    public const FILE_TYPES = ['attachment', 'image_upload'];

    public static function allows(int $delegationId, int $fileId): bool
    {
        if ($delegationId <= 0 || $fileId <= 0) {
            return false;
        }
        try {
            $set = Cache::get(self::key($delegationId));
        } catch (Throwable) {
            return false;
        }

        return is_array($set) && isset($set[$fileId]);
    }

    /** @param list<int> $ids */
    public static function remember(int $delegationId, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v) => $v > 0)));
        if ($delegationId <= 0 || $ids === []) {
            return;
        }
        try {
            $set = Cache::get(self::key($delegationId));
            $set = is_array($set) ? $set : [];
            foreach ($ids as $id) {
                $set[$id] = 1;
            }
            if (count($set) > self::MAX) {
                $set = array_slice($set, -self::MAX, null, true);
            }
            Cache::put(self::key($delegationId), $set, self::TTL);
        } catch (Throwable) {
            // 记不住只会让委托人打不开附件（403），不会多放
        }
    }

    /**
     * 从表单实例数据里取文件 id：只取 $fileKeys（附件 / 图片字段的 code 与 id）下面的值，跳过 $excludeKeys（敏感字段）。
     * root_values、子表行、列表 items 里的同名键都认；字符串内容一律不扫。
     *
     * @param  array<string, true>  $fileKeys
     * @param  array<string, true>  $excludeKeys
     * @return list<int>
     */
    public static function harvest(mixed $data, array $fileKeys, array $excludeKeys = [], int $depth = 0): array
    {
        if ($depth > 12 || ! is_array($data) || $fileKeys === []) {
            return [];
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && isset($fileKeys[$k])) {
                if (! isset($excludeKeys[$k])) {
                    array_push($out, ...self::idsInValue($v));
                }

                continue;
            }
            if (is_array($v)) {
                array_push($out, ...self::harvest($v, $fileKeys, $excludeKeys, $depth + 1));
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 附件 / 图片字段的值：文件对象列表（{id, name, url, …}）、单个文件对象，或文件 id 列表。
     *
     * @return list<int>
     */
    public static function idsInValue(mixed $v): array
    {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return [(int) $v];
        }
        if (! is_array($v)) {
            return [];
        }
        if (! array_is_list($v)) {
            foreach (['id', 'file_id', 'oss_file_id', 'fileId'] as $k) {
                if (isset($v[$k]) && (is_int($v[$k]) || (is_string($v[$k]) && ctype_digit($v[$k])))) {
                    return [(int) $v[$k]];
                }
            }

            return [];
        }
        $out = [];
        foreach (array_slice($v, 0, 500) as $item) {
            array_push($out, ...self::idsInValue($item));
        }

        return $out;
    }

    /**
     * 表单定义里附件 / 图片类型字段的键（code 与 id 都算：实例值按 code 存，老数据可能按 id）。
     * 定义只经 forms-service 读（企业号取自登录态），缓存 5 分钟；读不到返回 null，调用方按「不收集、不放行写附件」处理。
     *
     * @return array<string, true>|null
     */
    public static function fileFieldKeys(int $companyId, int $systemId, int $definitionId, callable $fetch): ?array
    {
        $key = 'jdy2:dlg:file-fields:'.$companyId.':'.$systemId.':'.$definitionId;
        try {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
        }
        $schema = $fetch();
        if (! is_array($schema)) {
            return null;
        }
        $keys = [];
        self::collectFileKeys($schema['schema']['fieldSchema'] ?? $schema['fieldSchema'] ?? $schema['schema']['fields'] ?? $schema['fields'] ?? [], $keys);
        try {
            Cache::put($key, $keys, 300);
        } catch (Throwable) {
        }

        return $keys;
    }

    /** @param array<string, true> $keys */
    private static function collectFileKeys(mixed $fields, array &$keys, int $depth = 0): void
    {
        if (! is_array($fields) || $depth > 6) {
            return;
        }
        foreach ($fields as $f) {
            if (! is_array($f)) {
                continue;
            }
            if (in_array((string) ($f['type'] ?? ''), self::FILE_TYPES, true)) {
                foreach (['code', 'id'] as $k) {
                    if (is_string($f[$k] ?? null) && $f[$k] !== '') {
                        $keys[$f[$k]] = true;
                    }
                }
            }
            self::collectFileKeys($f['children'] ?? null, $keys, $depth + 1);
        }
    }

    private static function key(int $delegationId): string
    {
        return 'jdy2:dlg:files:'.$delegationId;
    }
}
