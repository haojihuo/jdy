<?php

namespace App\Site\Content;

use App\Site\Access\SourceAccess;
use App\Site\Config\Formats;
use App\Site\Config\HtmlSanitizer;
use App\Site\Models\Site;
use App\Site\Support\SiteException;
use App\Support\FileLink;

/**
 * 内容源读取（H8）：区块 source = {system_id, column_id, filter, sort, limit, map} → 统一形状的条目
 *   ['id' => 记录号, '<槽位>' => 值, …]（槽位按区块 x-slots，值按槽位类型规整；richtext 过白名单，其余纯文本）。
 * 读的身份：站点所属企业 + 站点 owner_user_id（解析栏目发布的表单定义要有设计权限的人）。
 * 来源里带 viewer（只有 PreviewController 会加：还没保存过的来源）：按这个人在表单里的权限读，行和字段都是（SourceAccess）。
 * 只给已提交的记录；来源里带 drafts（SiteVersion::liveConfig 给改造前发布的版本加的）才连草稿一起给，线上展示不变。
 */
class ContentReader
{
    public function __construct(private readonly PlatformClient $platform, private readonly SourceAccess $access) {}

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, array{type: string}>  $slots
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function read(Site $site, array $source, array $slots, int $page = 1, ?int $perPage = null): array
    {
        $sys = (int) ($source['system_id'] ?? 0);
        $col = (int) ($source['column_id'] ?? 0);
        if (isset($source['viewer'])) {
            return $this->readAs((int) $source['viewer'], $site, $source, $slots, $page, $perPage);
        }
        $def = $this->platform->publishedDefinitionId((int) $site->company_id, (int) $site->owner_user_id, $sys, $col);
        if ($def === null) {
            throw new SiteException(422, 'SITE_SOURCE_UNPUBLISHED', '数据来源的表单还没发布，或站点负责人没有这个系统的设计权限');
        }

        return $this->fetch($site, $def, $source, $slots, $page, $perPage);
    }

    /**
     * 按这个人在表单里的权限读：他看得到的记录、他看得到的字段。没有表单权限抛 403 SITE_SOURCE_FORBIDDEN。
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, array{type: string}>  $slots
     * @return array{items: list<array<string, mixed>>, total: int, notices: list<string>}
     */
    public function readAs(int $userId, Site $site, array $source, array $slots, int $page = 1, ?int $perPage = null): array
    {
        $sys = (int) ($source['system_id'] ?? 0);
        $a = $this->access->viewer((int) $site->company_id, $userId, (int) $site->owner_user_id, $sys, (int) ($source['column_id'] ?? 0));
        [$source, $notices] = SourceAccess::strip($source, $a['fields']);
        unset($source['drafts']);

        return $this->fetch($site, $a['definition_id'], $source, $slots, $page, $perPage, $a['headers']) + ['notices' => $notices];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function fetch(Site $site, int $def, array $source, array $slots, int $page, ?int $perPage, array $headers = []): array
    {
        $map = array_filter((array) ($source['map'] ?? []), fn ($f, $slot) => is_string($f) && isset($slots[$slot]), ARRAY_FILTER_USE_BOTH);
        $perPage = max(1, min(200, $perPage ?? (int) ($source['limit'] ?? 6)));
        $body = [
            'definition_id' => $def,
            'page' => max(1, min(500, $page)),
            'per_page' => $perPage,
        ];
        if (empty($source['drafts'])) {
            $body['status'] = 'submitted';
        }
        if ($map !== []) {
            $body['field_ids'] = array_values(array_unique(array_values($map)));
        }
        $filters = [];
        foreach ((array) ($source['filter'] ?? []) as $f) {
            $filters[] = array_filter(['fieldId' => $f['field'], 'operator' => $f['op'], 'value' => $f['value'] ?? null], static fn ($v) => $v !== null);
        }
        if ($filters !== []) {
            $body['filters'] = $filters;
            $body['filter_match_mode'] = 'all';
        }
        if (isset($source['sort']['field'])) {
            $body['sort_field'] = $source['sort']['field'];
            $body['sort_order'] = $source['sort']['order'] ?? 'desc';
        }
        $res = $this->platform->query((int) $site->company_id, (int) ($source['system_id'] ?? 0), $body, $headers);
        $items = [];
        foreach ($res['items'] as $row) {
            $items[] = $this->normalize($row, $map, $slots);
        }

        return ['items' => $items, 'total' => $res['total']];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $map
     * @param  array<string, array{type: string}>  $slots
     * @return array<string, mixed>
     */
    public function normalize(array $row, array $map, array $slots): array
    {
        $id = (string) ($row['mongo_instance_id'] ?? $row['index_id'] ?? '');
        $id = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1 ? $id : substr(hash('sha256', json_encode($row) ?: ''), 0, 24);
        $values = is_array($row['root_values'] ?? null) ? $row['root_values'] : [];
        $item = ['id' => $id];
        foreach ($slots as $slot => $spec) {
            $field = $map[$slot] ?? null;
            $raw = $field !== null ? ($values[$field] ?? null) : null;
            $item[$slot] = self::convert($raw, (string) ($spec['type'] ?? 'text'));
        }
        if (! isset($map['date']) && isset($slots['date']) && is_string($row['created_at'] ?? null)) {
            $item['date'] = substr((string) $row['created_at'], 0, 10);
        }

        return $item;
    }

    public static function convert(mixed $raw, string $type): ?string
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }
        if ($type === 'image' || $type === 'file') {
            $url = self::firstUrl($raw);

            return $url === null ? null : FileLink::forever($url);
        }
        if ($type === 'richtext') {
            return is_string($raw) ? HtmlSanitizer::clean($raw) : null;
        }
        $text = self::text($raw);
        if ($text === null) {
            return null;
        }
        if ($type === 'link') {
            return Formats::httpUrl($text) || Formats::sitePath($text) ? $text : null;
        }
        if ($type === 'date') {
            return preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $m) === 1 ? $m[1] : mb_substr($text, 0, 20);
        }

        return mb_substr($text, 0, 2000);
    }

    private static function text(mixed $raw): ?string
    {
        if (is_bool($raw)) {
            return $raw ? '是' : '否';
        }
        if (is_scalar($raw)) {
            return Formats::stripControl(trim((string) $raw), true);
        }
        if (is_array($raw)) {
            foreach (['label', 'name', 'display', 'text', 'value'] as $k) {
                if (isset($raw[$k]) && is_scalar($raw[$k])) {
                    return Formats::stripControl(trim((string) $raw[$k]));
                }
            }
            $parts = [];
            foreach ($raw as $v) {
                $t = self::text($v);
                if ($t !== null && $t !== '') {
                    $parts[] = $t;
                }
                if (count($parts) >= 20) {
                    break;
                }
            }

            return $parts === [] ? null : implode('、', $parts);
        }

        return null;
    }

    /** 附件 / 图片字段：取第一个地址；只认 https?:// 或以 / 开头的站内地址（没有引号、空白、尖括号） */
    private static function firstUrl(mixed $raw): ?string
    {
        $cand = null;
        if (is_string($raw)) {
            $cand = $raw;
        } elseif (is_array($raw)) {
            foreach (['url', 'file_url', 'path', 'src'] as $k) {
                if (isset($raw[$k]) && is_string($raw[$k])) {
                    $cand = $raw[$k];
                    break;
                }
            }
            if ($cand === null) {
                foreach ($raw as $v) {
                    $u = self::firstUrl($v);
                    if ($u !== null) {
                        return $u;
                    }
                }
            }
        }
        if ($cand === null) {
            return null;
        }
        $cand = trim($cand);
        if (strlen($cand) > 1000 || preg_match('/[\s<>"\'`\\\\]/', $cand) === 1) {
            return null;
        }
        if (Formats::httpUrl($cand) || (str_starts_with($cand, '/') && ! str_starts_with($cand, '//'))) {
            return $cand;
        }

        return null;
    }
}
