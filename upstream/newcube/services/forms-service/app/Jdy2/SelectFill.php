<?php

namespace App\Jdy2;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2Rules\FormRuleEngine;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use MongoDB\BSON\ObjectId;

/**
 * jdy2 overlay（RT2-N4）：子表的只读列常常靠「选择数据」带出来（选了产品，单价自动填上且不许改）。
 * 这些值是页面填的，一律不收会让正常单子缺数据，照单全收又等于没有只读。所以到来源记录上查：对得上才收，对不上就改成来源的值。
 *
 * 来源记录本人看不到、不存在、已删除，一律当没有来源处理，三种情况结果一样，不能拿来试别人数据里的值。
 * 没有权限头的内部调用（AI 等）不查本人的范围。
 */
final class SelectFill
{
    /** @var array<string, list<array{select: array<string, mixed>, subform: string, system: int, column: int, rule: array<string, mixed>}>> 目标列 id => 会带出它的选择数据 */
    private array $targets = [];

    /** @var array<string, array<string, mixed>|null> 系统:栏目:记录 => 来源主单；null = 看不到或没有 */
    private array $docs = [];

    /** @var array<string, array<string, list<array<string, mixed>>>> */
    private array $lines = [];

    /**
     * @param  array<int, array<string, mixed>>  $schema
     * @param  array<string, mixed>  $root  主表（改动合并之后）
     * @param  array<string|int, mixed>  $subforms  提交的子表，用来一次把来源都读出来
     * @param  array<string, mixed>  $oldRoot
     */
    public function __construct(private readonly int $companyId, private readonly int $userId, array $schema,
        private readonly array $root, private readonly array $subforms, private readonly array $oldRoot = [])
    {
        $byId = InstanceWritePolicy::byId($schema);
        foreach ($byId as $f) {
            $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            if (! in_array((string) ($f['type'] ?? ''), ['select_data', 'data_select'], true) || ! is_array($s['mappingRules'] ?? null)) {
                continue;
            }
            $owner = InstanceWritePolicy::ownerSubform($f, $byId);
            foreach ($s['mappingRules'] as $rule) {
                $target = is_array($rule) ? self::text($rule['targetFieldId'] ?? $rule['target_field_id'] ?? null) : '';
                if ($target !== '' && isset($byId[$target]) && InstanceWritePolicy::insideSubform($byId[$target], $byId)) {
                    $this->targets[$target][] = ['select' => $f, 'subform' => $owner, 'rule' => $rule,
                        'system' => (int) ($s['sourceSystemId'] ?? $s['source_system_id'] ?? 0), 'column' => (int) ($s['sourceColumnId'] ?? $s['source_column_id'] ?? 0)];
                }
            }
        }
    }

    /** 带出它的那个选择数据，这次换了记录没有 */
    public function moved(array $field, string $subformId, array $row, array $old): bool
    {
        foreach ($this->sources($field, $subformId) as $src) {
            $now = self::ids($this->selected($src, $row, $this->root));
            if ($now !== self::ids($this->selected($src, $old, $this->oldRoot))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 提交的值和来源对不对得上。
     *
     * @return array{0: 'match'|'unknown'|'source'|'none', 1: mixed}
     *                                                                match 对得上；unknown 没法核对（来源表单改过）；source 对不上，后面是来源的值；none 没有来源
     *
     * @throws \InvalidArgumentException 权限暂时问不到
     */
    public function check(array $field, string $subformId, array $row, mixed $value): array
    {
        $type = (string) ($field['type'] ?? '');
        $candidates = [];
        $one = null;
        foreach ($this->sources($field, $subformId) as $src) {
            $ids = self::ids($this->selected($src, $row, $this->root));
            if ($ids === []) {
                continue;
            }
            $at = $this->locate($src);
            if ($at === null) {
                return ['unknown', $value]; // 来源表单改过、规则指的字段没了：没法核对，照旧收
            }
            $each = [];
            foreach ($ids as $id) {
                $doc = $this->doc($src['system'], $src['column'], $id);
                if ($doc === null) {
                    continue;
                }
                if ($at['subform'] !== '') {
                    foreach ($this->sourceLines($src['system'], $id, $at['subform']) as $l) {
                        $candidates[] = self::coerce(self::pick($l, $at['keys']), $type);
                    }
                } else {
                    $each[] = self::coerce(self::pick($doc, $at['keys']), $type);
                }
            }
            if ($each !== []) {
                $one ??= count($each) === 1 ? $each[0] : self::merge($each);
                $candidates[] = count($each) === 1 ? $each[0] : self::merge($each);
            }
        }
        foreach ($candidates as $c) {
            if (RowValue::same($c, $value)) {
                return ['match', $value];
            }
        }

        return $one !== null ? ['source', $one] : ['none', null];
    }

    /** @return list<array{select: array<string, mixed>, subform: string, system: int, column: int, rule: array<string, mixed>}> */
    private function sources(array $field, string $subformId): array
    {
        // 行里的选择数据只带同一行；主表的选择数据带的是来源子表，一条来源行对一行
        return array_values(array_filter($this->targets[self::text($field['id'] ?? null)] ?? [],
            static fn (array $s): bool => $s['subform'] === '' || $s['subform'] === $subformId));
    }

    private function selected(array $src, array $row, array $root): mixed
    {
        return self::pick($src['subform'] === '' ? $root : $row, self::valueKeys($src['select']));
    }

    /** 规则指的来源字段在哪：主表还是子表、用什么键 @return array{subform: string, keys: list<string>}|null */
    private function locate(array $src): ?array
    {
        $schema = app(FormRuleEngine::class)->forCompany($this->companyId)->latestFieldSchema($src['system'], $src['column']) ?? [];
        $byId = InstanceWritePolicy::byId($schema);
        $want = self::text($src['rule']['sourceFieldId'] ?? $src['rule']['source_field_id'] ?? null);
        $path = self::text($src['rule']['sourceDisplayPath'] ?? $src['rule']['source_display_path'] ?? null);
        $hit = $byId[$want] ?? null;
        foreach ($hit === null ? $byId : [] as $f) {
            $label = self::text($f['label'] ?? null);
            if (($want !== '' && self::text($f['code'] ?? null) === $want)
                || ($path !== '' && $label !== '' && ($path === $label || str_ends_with($path, '.'.$label)))) {
                $hit = $f;
                break;
            }
        }

        return $hit === null ? null : ['subform' => InstanceWritePolicy::ownerSubform($hit, $byId), 'keys' => self::valueKeys($hit)];
    }

    private function doc(int $systemId, int $columnId, string $id): ?array
    {
        $at = $systemId.':'.$columnId.':';
        if (! array_key_exists($at.$id, $this->docs)) {
            $this->load($systemId, $columnId, array_unique([$id, ...$this->pending($systemId, $columnId)]));
        }

        return $this->docs[$at.$id] ?? null;
    }

    /** 这次提交里指向同一张来源表的全部记录，一次读完 @return list<string> */
    private function pending(int $systemId, int $columnId): array
    {
        $ids = [];
        foreach ($this->targets as $list) {
            foreach ($list as $src) {
                if ($src['system'] !== $systemId || $src['column'] !== $columnId) {
                    continue;
                }
                foreach ($src['subform'] === '' ? [[]] : (array) ($this->subforms[$src['subform']] ?? []) as $row) {
                    foreach (is_array($row) ? self::ids($this->selected($src, $row, $this->root)) : [] as $id) {
                        $ids[$id] = true;
                    }
                }
            }
        }

        return array_map('strval', array_keys($ids));
    }

    /** @param  array<int, string>  $ids */
    private function load(int $systemId, int $columnId, array $ids): void
    {
        $at = $systemId.':'.$columnId.':';
        foreach ($ids as $id) {
            $this->docs[$at.$id] = null;
        }
        if ($systemId <= 0 || $columnId <= 0) {
            return;
        }
        $seen = ['can_read' => true, 'created_by' => null];
        if (app()->bound('request') && (string) request()->headers->get('X-Form-Access-Enforce', '') === '1') {
            try {
                $seen = app(ColumnAccess::class)->of($this->companyId, $this->userId, $systemId, $columnId);
            } catch (\Throwable) {
                throw new \InvalidArgumentException('暂时无法核对「选择数据」带出的内容，请稍后再试');
            }
        }
        if (! $seen['can_read']) {
            return;
        }
        foreach (array_chunk(array_values($ids), 1000) as $part) {
            $found = app(TenantMongoWriter::class)->findManyByIds($this->db(), app(AppObjectNames::class)->mongoFormInstances($systemId), $part);
            foreach ($found as $id => $d) {
                if ((int) ($d['system_id'] ?? 0) === $systemId && (int) ($d['column_id'] ?? 0) === $columnId
                    && ! in_array((string) ($d['status'] ?? ''), ['deleted', 'draft'], true)
                    && ($seen['created_by'] === null || in_array((int) ($d['created_by'] ?? 0), $seen['created_by'], true))) {
                    $this->docs[$at.$id] = is_array($d['root_values'] ?? null) ? $d['root_values'] : [];
                }
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function sourceLines(int $systemId, string $id, string $subformId): array
    {
        $key = $systemId.':'.$id;
        if (! isset($this->lines[$key])) {
            $this->lines[$key] = [];
            foreach (app(TenantMongoWriter::class)->findLimitedSorted($this->db(), app(AppObjectNames::class)->mongoFormInstanceLines($systemId),
                ['instance_id' => new ObjectId($id)], ['line_no' => 1], 10000) as $l) {
                $this->lines[$key][(string) ($l['subform_field_id'] ?? '')][] = is_array($l['values'] ?? null) ? $l['values'] : [];
            }
        }

        return $this->lines[$key][$subformId] ?? [];
    }

    private function db(): string
    {
        return app(TenantConnectionManager::class)->tenantMysqlDatabaseName($this->companyId);
    }

    /** 和页面 coerceFillValue 一样 */
    private static function coerce(mixed $raw, string $type): mixed
    {
        if ($type === 'number') {
            return is_numeric($raw) ? $raw + 0 : null;
        }
        if ($type === 'checkbox' || $type === 'multi_select') {
            $list = is_array($raw) ? $raw : (preg_split('/[,，]/u', self::text($raw)) ?: []);

            return array_values(array_filter(array_map(self::text(...), $list), static fn (string $v): bool => $v !== ''));
        }
        if ($type === 'date_range') {
            return is_array($raw) ? $raw : [];
        }

        return $raw;
    }

    /** 选了多条时，和页面 mergeSelectDataFillUpdates 一样合在一起 */
    private static function merge(array $values): mixed
    {
        $out = array_shift($values);
        foreach ($values as $v) {
            if (is_array($out) || is_array($v)) {
                $out = array_merge(is_array($out) ? $out : [], is_array($v) ? $v : []);
            } elseif (is_string($out) || is_string($v)) {
                $a = self::text($out);
                $b = self::text($v);
                $out = $a === '' ? $v : ($b === '' ? $out : $a.'、'.$b);
            } else {
                $out = $v;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function valueKeys(array $field): array
    {
        return array_values(array_unique(array_filter([self::text($field['code'] ?? null), ...InstanceWritePolicy::keys($field)], static fn (string $k): bool => $k !== '')));
    }

    private static function pick(array $values, array $keys): mixed
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $values)) {
                return $values[$k];
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function ids(mixed $v): array
    {
        if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
            $v = json_decode($v, true);
        }
        $out = [];
        foreach (is_array($v) && array_is_list($v) ? $v : [$v] as $it) {
            $id = is_array($it) ? ($it['mongoInstanceId'] ?? $it['mongo_instance_id'] ?? $it['instanceId'] ?? null) : $it;
            if (is_string($id) && strlen($id) === 24 && ctype_xdigit($id)) {
                $out[] = strtolower($id);
            }
        }

        return array_values(array_unique($out));
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }
}
