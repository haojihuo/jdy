<?php

namespace App\Site\Access;

use App\Site\Content\PlatformClient;
use App\Site\Support\SiteException;

/**
 * 官网取表单数据时「谁能看、谁能公开」（XK）。
 *
 *   试读 / 预览没保存过的来源：只给这个人在表单里看得到的记录和字段，没有表单权限就不给（viewer）；
 *   把表单接到官网：要能搭建并发布这张表单、并能看它的全部数据（publishProblem），设成隐藏的字段不能新放上去（hidden）；
 *   已经在用的来源（covers）：谁来改官网都不再问，线上站点继续用站点负责人的身份读，展示不受影响。
 */
final class SourceAccess
{
    /** 不在表单里、但每条记录都有的 */
    private const SYSTEM_FIELDS = ['created_at', 'updated_at'];

    public function __construct(private readonly PlatformClient $platform) {}

    /**
     * 这个人试读这张表单时用的：定义号、带给表单服务的权限头、他看得到的字段（null = 全部）。
     *
     * @return array{definition_id: int, headers: array<string, string>, fields: array<string, true>|null, hidden: array<string, string>}
     */
    public function viewer(int $companyId, int $userId, int $ownerId, int $systemId, int $columnId): array
    {
        $a = $this->platform->formAccess($companyId, $userId, $systemId, $columnId);
        if (! $a['can_read']) {
            throw new SiteException(403, 'SITE_SOURCE_FORBIDDEN', '你没有这张表单的数据权限，不能查看它的内容。请让表单的管理员在发布设置里给你开通');
        }
        $mine = $this->platform->publishInfo($companyId, $userId, $systemId, $columnId);
        $def = $mine['definition_id'] ?? $this->platform->publishInfo($companyId, $ownerId, $systemId, $columnId)['definition_id']
            ?? $this->platform->latestDefinitionId($companyId, $systemId, $columnId);
        if ($def === null) {
            throw new SiteException(422, 'SITE_SOURCE_UNPUBLISHED', '这张表单还没有发布，发布后才能取数据');
        }
        $schema = $this->schema($companyId, $systemId, $def);
        $hidden = self::hiddenIn($schema);
        $fields = null;
        if (! $mine['design']) {
            $fields = array_fill_keys(self::SYSTEM_FIELDS, true);
            foreach ($schema as $f) {
                foreach (self::keys($f) as $k) {
                    if (! isset($hidden[$k])) {
                        $fields[$k] = true;
                    }
                }
            }
        }

        return ['definition_id' => $def, 'headers' => $a['headers'], 'fields' => $fields, 'hidden' => $hidden];
    }

    /**
     * 把来源里这个人看不到的字段去掉：显示项去掉并说明；筛选、排序用到就拒绝（去掉会让结果变多，或者能拿来一个个试）。
     *
     * @param  array<string, true>|null  $fields
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function strip(array $source, ?array $fields): array
    {
        if ($fields === null) {
            return [$source, []];
        }
        foreach ((array) ($source['filter'] ?? []) as $f) {
            if (! isset($fields[(string) ($f['field'] ?? '')])) {
                throw new SiteException(422, 'SITE_SOURCE_FIELD_HIDDEN', '筛选条件用到了你看不到的字段（在表单里设成了隐藏，或者已经删掉），换一个字段再试');
            }
        }
        if (isset($source['sort']['field']) && ! isset($fields[(string) $source['sort']['field']])) {
            throw new SiteException(422, 'SITE_SOURCE_FIELD_HIDDEN', '排序用到了你看不到的字段（在表单里设成了隐藏，或者已经删掉），换一个字段再试');
        }
        $map = (array) ($source['map'] ?? []);
        $keep = array_filter($map, static fn ($f): bool => is_string($f) && isset($fields[$f]));
        $source['map'] = $keep;

        return [$source, count($keep) === count($map) ? [] : ['有 '.(count($map) - count($keep)).' 个显示项对应的字段你看不到（在表单里设成了隐藏，或者已经删掉），没有显示']];
    }

    /** 这个人能不能把这张表单接到官网：能搭建它所在的系统，并且有表单的维护 / 发布权限 */
    public function canManage(int $companyId, int $userId, int $systemId, int $columnId): bool
    {
        return $userId > 0 && $this->platform->publishInfo($companyId, $userId, $systemId, $columnId)['design'] && $this->platform->canMaintain($companyId, $userId);
    }

    /**
     * 能不能把这张表单的数据接到官网（XK）：要能搭建并发布它（canManage），还要能看这张表单的全部数据——
     * 官网按筛选条件公开整张表单，只能看部分数据的人不能替别人的记录做公开的决定。返回 null 表示可以，否则是原因。
     */
    public function publishProblem(int $companyId, int $userId, int $systemId, int $columnId): ?string
    {
        if (! $this->canManage($companyId, $userId, $systemId, $columnId)) {
            return '你没有这张表单的管理权限，不能把它的内容接到官网，也不能改显示哪些字段、放宽筛选。请让能搭建并发布这张表单的管理员来设置';
        }
        $a = $this->platform->formAccess($companyId, $userId, $systemId, $columnId);
        if (! $a['can_read'] || $a['headers'] !== []) {
            return '你只能看这张表单的部分数据，官网会公开整张表单里符合筛选条件的记录，所以不能由你来接或放宽。请让能看这张表单全部数据、并能搭建发布它的管理员来设置';
        }

        return null;
    }

    /** 站点负责人的身份读不读得到这张表单 */
    public function canResolve(int $companyId, int $userId, int $systemId, int $columnId): bool
    {
        return $userId > 0 && $this->platform->publishInfo($companyId, $userId, $systemId, $columnId)['design'];
    }

    /**
     * 这张表单里设成隐藏的字段：[标识 => 名称]。表单还没有定义就是空的（也就没有数据）。
     *
     * @return array<string, string>
     */
    public function hidden(int $companyId, int $userId, int $systemId, int $columnId): array
    {
        $def = $this->platform->publishInfo($companyId, $userId, $systemId, $columnId)['definition_id'] ?? $this->platform->latestDefinitionId($companyId, $systemId, $columnId);

        return $def === null ? [] : self::hiddenIn($this->schema($companyId, $systemId, $def));
    }

    /**
     * 新的来源有没有超出一个已经在用的：同一张表单，显示的字段不多，筛选一条不少。
     * 再加的筛选、换的排序只能用已经显示或已经在筛选的字段（不然可以拿没公开的字段一个个试）。条数不算。
     */
    public static function covers(array $used, array $new): bool
    {
        if ((int) ($used['system_id'] ?? 0) !== (int) ($new['system_id'] ?? 0) || (int) ($used['column_id'] ?? 0) !== (int) ($new['column_id'] ?? 0)) {
            return false;
        }
        $map = array_values(array_filter((array) ($used['map'] ?? []), 'is_string'));
        if (array_diff(array_values((array) ($new['map'] ?? [])), $map) !== []) {
            return false;
        }
        $key = static fn (array $f): string => (string) json_encode([(string) ($f['field'] ?? ''), (string) ($f['op'] ?? ''), $f['value'] ?? null]);
        $had = array_map($key, (array) ($used['filter'] ?? []));
        $open = array_merge($map, array_column((array) ($used['filter'] ?? []), 'field'));
        $now = [];
        foreach ((array) ($new['filter'] ?? []) as $f) {
            $now[] = $key($f);
            if (! in_array($key($f), $had, true) && ! in_array($f['field'] ?? null, $open, true)) {
                return false;
            }
        }
        if (array_diff($had, $now) !== []) {
            return false;
        }
        $sort = $new['sort']['field'] ?? null;

        return $sort === null || $sort === ($used['sort']['field'] ?? null) || in_array($sort, $open, true);
    }

    /** @param  list<array<string, mixed>>  $used */
    public static function coveredBy(array $used, array $new): bool
    {
        foreach ($used as $u) {
            if (self::covers($u, $new)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 一份配置里的全部来源：["pages[0].sections[1]" => source]
     *
     * @return array<string, array<string, mixed>>
     */
    public static function sources(array $config): array
    {
        $out = [];
        foreach (array_values((array) ($config['pages'] ?? [])) as $i => $p) {
            foreach (array_values((array) ($p['sections'] ?? [])) as $j => $s) {
                if (is_array($s['source'] ?? null)) {
                    $out["pages[$i].sections[$j]"] = $s['source'];
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function schema(int $companyId, int $systemId, int $definitionId): array
    {
        return $this->platform->fieldSchema($companyId, $systemId, $definitionId)
            ?? throw new SiteException(503, 'SITE_SOURCE_UNAVAILABLE', '现在核对不了字段权限，请稍后再试');
    }

    /** @return list<string> */
    private static function keys(array $f): array
    {
        $out = [];
        foreach (['code', 'id'] as $k) {
            $v = $f[$k] ?? null;
            if ((is_string($v) || is_int($v)) && trim((string) $v) !== '') {
                $out[] = trim((string) $v);
            }
        }

        return $out;
    }

    /**
     * 自己隐藏，或者放在隐藏的容器里
     *
     * @param  list<array<string, mixed>>  $schema
     * @return array<string, string>
     */
    private static function hiddenIn(array $schema): array
    {
        $byId = [];
        foreach ($schema as $f) {
            if (isset($f['id']) && is_scalar($f['id'])) {
                $byId[(string) $f['id']] = $f;
            }
        }
        $out = [];
        foreach ($schema as $f) {
            $at = $f;
            for ($i = 0; $i < 32; $i++) {
                if (($at['visible'] ?? true) === false) {
                    foreach (self::keys($f) as $k) {
                        $out[$k] = mb_substr((string) ($f['label'] ?? $f['title'] ?? $k), 0, 40);
                    }
                    break;
                }
                $parent = is_scalar($at['parentId'] ?? null) ? (string) $at['parentId'] : '';
                if ($parent === '' || ! isset($byId[$parent])) {
                    break;
                }
                $at = $byId[$parent];
            }
        }

        return $out;
    }
}
