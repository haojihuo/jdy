<?php

namespace App\Jdy2Io;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay（第四波 Z1）：导入「选择数据」字段——按被关联表单的显示字段（配置里的第一个主表显示字段）找记录。
 *
 * 0 条、多条都报错（契约 Z1 第 4 条）。只在当前用户能看的范围里找：被关联表单的数据权限向 company-service 问
 * （和网关算权限头用的是同一个 effective-access 接口），看不了整张表的直接报错，按创建人限定的只在范围内找——
 * 否则导入就成了查别人看不到的数据的旁路（存进去的显示快照会带出被关联记录的其它显示字段）。
 *
 * 存的值和页面选出来的一样：{mongoInstanceId, indexId, definitionId, displaySnapshot{显示路径: 文本}}。
 * 一期不按「选择数据」配置里的过滤条件再筛（页面选人时才用），交接单已写明。
 */
final class SelectDataMatcher
{
    /** @var array<string, array<string, mixed>> 字段 code => 源表单信息（或 error） */
    private array $sources = [];

    public function __construct(private readonly IoContext $ctx) {}

    /**
     * 和 ValueConverter::convert() 同一约定：[值, 错误, 是否空]（FD8 F-01：原先只回 2 个元素，ImportService 解构第 3 个越界 → 500）。
     *
     * @return array{0: ?array<string, mixed>, 1: ?string, 2: bool}
     */
    public function match(array $field, string $text): array
    {
        $src = $this->source($field);
        if (isset($src['error'])) {
            return [null, (string) $src['error'], false];
        }
        $text = trim($text);
        $candidates = [$text];
        if (is_numeric($text)) {
            $candidates[] = $text + 0;
            $candidates[] = (float) $text;
        }
        $filter = [
            'system_id' => $src['system_id'],
            'column_id' => $src['column_id'],
            // 草稿不是可选的记录（FD8 F-09：和页面「选择数据」一样只认已提交的）
            'status' => ['$nin' => ['deleted', 'draft']],
            'root_values.'.$src['match_code'] => ['$in' => array_values(array_unique($candidates, SORT_REGULAR))],
        ];
        if ($src['created_by'] !== null) {
            $filter['created_by'] = ['$in' => $src['created_by']];
        }
        $rows = app(TenantMongoWriter::class)->findLimitedSorted($this->ctx->dbName, $src['coll'], $filter, ['_id' => 1], 2);
        if ($rows === []) {
            return [null, "在「{$src['title']}」里找不到「{$text}」", false];
        }
        if (count($rows) > 1) {
            return [null, "在「{$src['title']}」里「{$text}」对应多条记录，无法确定选哪一条", false];
        }
        $doc = $rows[0];
        $id = (string) ($doc['_id'] ?? '');
        $indexId = 0;
        if (Schema::connection($this->ctx->conn)->hasTable($src['index_table'])) {
            $indexId = (int) DB::connection($this->ctx->conn)->table($src['index_table'])->where('mongo_instance_id', $id)->value('id');
        }
        $root = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
        $snapshot = [];
        foreach ($src['display'] as $path => $f) {
            $snapshot[$path] = ValueText::of($f, $root[FieldCatalog::code($f)] ?? null);
        }
        $value = [
            'mongoInstanceId' => $id,
            'definitionId' => (int) ($doc['definition_id'] ?? $src['definition_id']),
            'displaySnapshot' => $snapshot,
        ];
        if ($indexId > 0) {
            $value['indexId'] = $indexId;
        }

        return [$value, null, false];
    }

    /** @return array<string, mixed> */
    private function source(array $field): array
    {
        $code = FieldCatalog::code($field);
        if (isset($this->sources[$code])) {
            return $this->sources[$code];
        }
        $label = FieldCatalog::label($field);
        $ss = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $sid = (int) ($ss['sourceSystemId'] ?? $ss['source_system_id'] ?? 0);
        $cid = (int) ($ss['sourceColumnId'] ?? $ss['source_column_id'] ?? 0);
        if ($sid <= 0 || $cid <= 0) {
            return $this->sources[$code] = ['error' => "「{$label}」还没有配置关联的表单"];
        }
        $names = app(AppObjectNames::class);
        $defTable = $names->formDefinitions($sid);
        if (! Schema::connection($this->ctx->conn)->hasTable($defTable)) {
            return $this->sources[$code] = ['error' => "「{$label}」关联的表单不存在"];
        }
        $def = DB::connection($this->ctx->conn)->table($defTable)
            ->where('system_id', $sid)->where('column_id', $cid)->orderByDesc('id')->first();
        if ($def === null) {
            return $this->sources[$code] = ['error' => "「{$label}」关联的表单不存在"];
        }
        $schema = [];
        $oid = (string) ($def->mongo_object_id ?? '');
        if (strlen($oid) === 24 && ctype_xdigit($oid)) {
            $doc = app(TenantMongoWriter::class)->findOneById($this->ctx->dbName, $names->mongoFormSchemas($sid), $oid);
            $schema = is_array($doc['schema'] ?? null) ? $doc['schema'] : [];
        }
        $catalog = new FieldCatalog(is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : []);
        $byPath = [];
        foreach ($catalog->rootFields() as $f) {
            $byPath[$this->displayPath($catalog, $f)] = $f;
        }
        $paths = array_values(array_filter(array_map('strval', is_array($ss['formDisplayFields'] ?? null) ? $ss['formDisplayFields'] : [])));
        $display = [];
        foreach ($paths as $p) {
            if (isset($byPath[$p])) {
                $display[$p] = $byPath[$p];
            }
        }
        $match = null;
        foreach ($display as $f) {
            if (! in_array((string) ($f['type'] ?? ''), ['subform', 'attachment', 'image_upload', 'rich_text', 'query', 'select_data'], true)) {
                $match = $f;
                break;
            }
        }
        if ($match === null) {
            return $this->sources[$code] = ['error' => "「{$label}」没有可用来匹配的显示字段"];
        }

        $access = $this->sourceAccess($sid, $cid);
        if (isset($access['error'])) {
            return $this->sources[$code] = ['error' => "「{$label}」：".$access['error']];
        }
        $title = trim((string) ($schema['formSchema']['title'] ?? '')) ?: trim((string) ($def->title ?? '')) ?: '关联表单';

        return $this->sources[$code] = [
            'system_id' => $sid,
            'column_id' => $cid,
            'definition_id' => (int) $def->id,
            'coll' => $names->mongoFormInstances($sid),
            'index_table' => $names->formInstancesIndex($sid),
            'match_code' => FieldCatalog::code($match),
            'display' => $display,
            'title' => $title,
            'created_by' => $access['created_by'],
        ];
    }

    /** 和 FormDesignerDisplayFieldService::buildDisplayPath 一样：从根到自己的标题用「.」连起来 */
    private function displayPath(FieldCatalog $catalog, array $field): string
    {
        $parts = [];
        $cur = $field;
        $guard = 0;
        while ($cur !== null && $guard < 32) {
            $guard++;
            $label = trim((string) ($cur['label'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($cur['code'] ?? ''));
            }
            if ($label !== '') {
                array_unshift($parts, $label);
            }
            $pid = trim((string) ($cur['parentId'] ?? ''));
            $cur = $pid !== '' ? $catalog->byId($pid) : null;
        }

        return implode('.', $parts);
    }

    /** @return array{created_by: ?list<int>}|array{error: string} */
    private function sourceAccess(int $systemId, int $columnId): array
    {
        $base = rtrim((string) config('services.company.url', ''), '/');
        if ($base === '') {
            return ['error' => '暂时无法核对被关联表单的权限'];
        }
        try {
            $r = Http::timeout(10)->acceptJson()->withHeaders([
                'X-Company-Id' => (string) $this->ctx->companyId,
                'X-User-Id' => (string) $this->ctx->userId,
            ])->get($base.'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/publish/effective-access');
        } catch (\Throwable) {
            return ['error' => '暂时无法核对被关联表单的权限'];
        }
        if ($r->status() === 403 || $r->status() === 404) {
            return ['error' => '你没有查看被关联表单的权限'];
        }
        $data = $r->json();
        if (! $r->successful() || ! is_array($data)) {
            return ['error' => '暂时无法核对被关联表单的权限'];
        }
        if (empty($data['can_read'])) {
            return ['error' => '你没有查看被关联表单的权限'];
        }
        $ids = $data['created_by_user_ids'] ?? null;
        if ($ids === null || ! array_key_exists('created_by_user_ids', $data)) {
            return ['created_by' => null];
        }
        $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0))) : [];
        if ($ids === []) {
            return ['error' => '被关联表单里没有你能看到的记录'];
        }

        return ['created_by' => $ids];
    }
}
