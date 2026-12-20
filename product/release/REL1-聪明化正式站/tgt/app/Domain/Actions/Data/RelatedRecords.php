<?php

namespace App\Domain\Actions\Data;

use App\Domain\Actions\ActionRefused;
use App\Insight\Access\ScopeResolver;

/**
 * 「选择数据」字段：按文字到被关联的表单里找那条记录。用操作人自己在那张表单上的权限查；找不到或不止一条都算没填对。
 */
class RelatedRecords
{
    /** @var array<string, array{0: mixed, 1: ?string}> */
    private array $memo = [];

    public function __construct(private readonly ScopeResolver $scopes, private readonly int $companyId, private readonly int $userId) {}

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    public function match(array $field, string $text): array
    {
        return $this->memo[FormSchema::code($field).'|'.$text] ??= $this->find($field, $text);
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    private function find(array $field, string $text): array
    {
        $ss = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $sid = (int) ($ss['sourceSystemId'] ?? $ss['source_system_id'] ?? 0);
        $cid = (int) ($ss['sourceColumnId'] ?? $ss['source_column_id'] ?? 0);
        if ($sid <= 0 || $cid <= 0) {
            return [null, '还没有设置关联哪张表单，请打开记录填写'];
        }
        $access = $this->scopes->resolve($this->companyId, $this->userId, $sid, $cid);
        if ($access->isEmptyScope()) {
            return [null, '你没有查看被关联表单的权限'];
        }
        try {
            $client = new FormsClient($this->companyId, $this->userId, $sid, $cid, $access);
            $def = $client->definition();
            $schema = $def['schema'];

            $byPath = [];
            foreach ($schema->fields() as $f) {
                $byPath[$schema->displayPath($f)] = $f;
            }
            $display = [];
            foreach (is_array($ss['formDisplayFields'] ?? null) ? $ss['formDisplayFields'] : [] as $path) {
                if (is_scalar($path) && isset($byPath[(string) $path])) {
                    $display[(string) $path] = $byPath[(string) $path];
                }
            }
            $key = null;
            foreach ($display as $f) {
                if (in_array((string) ($f['type'] ?? ''), ['input_text', 'textarea', 'serial_number', 'number', 'select', 'radio', 'date_time'], true)) {
                    $key = $f;
                    break;
                }
            }
            if ($key === null) {
                return [null, '没有能用来查找的显示字段，请打开记录填写'];
            }
            $want = $text;
            if (in_array((string) $key['type'], ['select', 'radio'], true)) {
                $want = ValueConverter::matchOption(FormSchema::allOptions($key), $text) ?? $text;
            }
            $found = $client->query($def['id'], [['fieldId' => FormSchema::code($key), 'operator' => 'eq', 'value' => $want]], 'all', [FormSchema::code($key) => (string) $key['type']], 20);
        } catch (ActionRefused $e) {
            return [null, \App\Support\Text::rtrim($e->getMessage(), '。')];
        }

        // 草稿不能被引用（和页面选择时一样）；再按存的值核一遍，不全信查询条件
        $rows = array_values(array_filter($found['items'], static fn (array $r): bool => (string) ($r['status'] ?? '') !== 'draft'
            && is_scalar($r['root_values'][FormSchema::code($key)] ?? null)
            && trim((string) $r['root_values'][FormSchema::code($key)]) === trim((string) $want)));
        if ($rows === []) {
            return [null, "在「{$schema->title}」里找不到「{$text}」"];
        }
        if (count($rows) > 1 || $found['total'] > 20) {
            return [null, "在「{$schema->title}」里有多条「{$text}」，分不清是哪一条，请打开记录选择"];
        }
        $row = $rows[0];
        $snapshot = [];
        foreach ($display as $path => $f) {
            $snapshot[$path] = FormSchema::display($f, $row['root_values'][FormSchema::code($f)] ?? null);
        }
        $value = ['mongoInstanceId' => (string) $row['mongo_instance_id'], 'definitionId' => (int) ($row['definition_id'] ?? $def['id']), 'displaySnapshot' => $snapshot];
        if ((int) ($row['index_id'] ?? 0) > 0) {
            $value['indexId'] = (int) $row['index_id'];
        }

        return [$value, null];
    }
}
