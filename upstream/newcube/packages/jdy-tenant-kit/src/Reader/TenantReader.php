<?php

namespace Jdy2\TenantKit\Reader;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Refs\RefRegistry;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\DocumentStore;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Support\OssRefs;

/**
 * 从一家企业的租户库（MySQL + Mongo）读出选定系统集合的逻辑包。只读，不写任何东西。
 *
 * 同一个读出器用在三处，保证三处口径完全一致：
 *  1. 克隆后：沙箱导出 vs 生产导出逐对象比哈希（回环校验，R1）；
 *  2. 提交审核：沙箱导出 = submission 包，和克隆时的 base 包算差异；
 *  3. 发布前：生产导出受影响对象 = pre_publish 快照（回滚依据 + 冲突检测）；回滚后再导出一次比对。
 *
 * 去掉的易变信息：created_at/updated_at/created_by、Mongo _id、definition_id、审批版本号、sort_no（排序不随发布合并，见交接单）、
 * company_id（沙箱与生产不同）、栏目 code（服务端按 id 生成）、client_node_id。
 */
final class TenantReader
{
    private RefRegistry $refs;

    /** @var array<int, int>|null definition_id → column_id */
    private ?array $defColumns = null;

    /** @var array<int, int> 读沙箱时把打印模板里的沙箱 oss 文件 id 换回生产 id（W1：克隆时复制图片的映射，沙箱 id → 生产 id） */
    private array $ossMap = [];

    public function __construct(
        private readonly Db $db,
        private readonly DocumentStore $docs,
        private readonly TableNames $names = new TableNames(),
    ) {
        $this->refs = new RefRegistry();
    }

    /**
     * 读沙箱时用：克隆复制图片后，沙箱打印模板里的 oss 引用是沙箱自己的文件 id；按映射换回生产 id 再导出，
     * 这样基线包 / 提交包 / 生产快照在同一个 id 空间里（回环比对、冲突检测、发布都不受复制影响）。
     *
     * @param  array<int|string, int>  $sandboxToOrigin
     */
    public function withOssMap(array $sandboxToOrigin): self
    {
        $this->ossMap = [];
        foreach ($sandboxToOrigin as $from => $to) {
            if ((int) $from > 0 && (int) $to > 0) {
                $this->ossMap[(int) $from] = (int) $to;
            }
        }

        return $this;
    }

    /**
     * @param  list<int>  $systemIds
     * @param  array<string, mixed>  $meta
     */
    public function read(array $systemIds, array $meta = []): LogicalPackage
    {
        $systemIds = array_values(array_unique(array_map('intval', $systemIds)));
        sort($systemIds);
        $pkg = new LogicalPackage($meta + ['systems' => $systemIds]);
        if ($systemIds === []) {
            return $pkg;
        }

        foreach ($this->db->select('SELECT id, name, icon FROM system_apps WHERE id IN '.Db::in($systemIds).' ORDER BY id') as $app) {
            $appId = (int) $app['id'];
            $sysKey = 'sys:'.$appId;
            $pkg->put($sysKey, 'system', (string) $app['name'], $sysKey, null, ['name' => (string) $app['name'], 'icon' => $app['icon'] !== null ? (string) $app['icon'] : null]);

            $columns = $this->columns($appId);
            foreach ($columns as $c) {
                $colKey = 'col:'.$c['id'];
                $pkg->put($colKey, 'column', (string) $c['name'], $sysKey, $c['parent_id'] ? 'col:'.$c['parent_id'] : $sysKey, [
                    'name' => (string) $c['name'],
                    'node_type' => (string) $c['node_type'],
                ]);
            }
            // 同级栏目的先后（客户在菜单里看到的顺序）：只放在 meta，不进哈希；打包和新建栏目时按它排
            $bySort = $columns;
            usort($bySort, static fn (array $a, array $b): int => [(float) ($a['sort_no'] ?? 0), (int) $a['id']] <=> [(float) ($b['sort_no'] ?? 0), (int) $b['id']]);
            foreach ($bySort as $rank => $c) {
                $pkg->meta['column_sort']['col:'.$c['id']] = $rank + 1;
            }

            $colIds = array_map(static fn (array $c): int => (int) $c['id'], $columns);
            $byId = array_column($columns, null, 'id');
            $this->readForms($pkg, $appId, $byId);
            $this->readFlows($pkg, $appId, $colIds);
            $this->readPrints($pkg, $appId, $colIds);
            $this->readPages($pkg, $appId, $byId);
            $this->readPublish($pkg, $appId, $colIds);
        }

        return $pkg;
    }

    /** 未软删的栏目（软删的不算「现在的系统」） @return list<array<string, mixed>> */
    public function columns(int $appId): array
    {
        $t = $this->names->columns($appId);

        return $this->db->select('SELECT id, parent_id, node_type, name, sort_no FROM '.$this->db->q($t).' WHERE system_app_id = ? AND deleted_at IS NULL ORDER BY id', [$appId]);
    }

    /** 每个栏目「有效数据」条数（审核页「删除字段 X（已有 N 条数据）」、删栏目是否改隐藏） @return array<int, int> */
    public function dataCounts(int $appId, array $columnIds): array
    {
        $t = $this->names->instancesIndex($appId);
        if ($columnIds === [] || ! $this->db->hasTable($t)) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT column_id, COUNT(*) AS n FROM '.$this->db->q($t).' WHERE system_id = ? AND column_id IN '.Db::in($columnIds)." AND status <> 'deleted' GROUP BY column_id", [$appId]) as $r) {
            $out[(int) $r['column_id']] = (int) $r['n'];
        }

        return $out;
    }

    /** 某栏目最新 definition_id（forms 运行态的口径：id 最大） */
    public function latestDefinitionId(int $appId, int $columnId): ?int
    {
        $r = $this->db->first('SELECT MAX(id) AS id FROM '.$this->db->q($this->names->definitions($appId)).' WHERE system_id = ? AND column_id = ?', [$appId, $columnId]);

        return $r && $r['id'] !== null ? (int) $r['id'] : null;
    }

    public function activeFlowId(int $appId, int $columnId): ?int
    {
        $t = $this->names->approvalFlows($appId);
        if (! $this->db->hasTable($t)) {
            return null;
        }
        $r = $this->db->first('SELECT id FROM '.$this->db->q($t)." WHERE system_id = ? AND column_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1", [$appId, $columnId]);

        return $r ? (int) $r['id'] : null;
    }

    public function publishedPageDefinitionId(int $columnId): ?int
    {
        $r = $this->db->first('SELECT definition_id FROM form_publish WHERE column_id = ? ORDER BY id DESC LIMIT 1', [$columnId]);

        return $r && $r['definition_id'] !== null ? (int) $r['definition_id'] : null;
    }

    /** @param array<int|string, array<string, mixed>> $columns */
    private function readForms(LogicalPackage $pkg, int $appId, array $columns): void
    {
        $formCols = array_filter($columns, static fn (array $c): bool => in_array($c['node_type'], ['form', 'flow_form'], true));
        if ($formCols === []) {
            return;
        }
        $defTable = $this->names->definitions($appId);
        $rows = $this->db->select('SELECT d.id, d.column_id, d.mongo_object_id, d.title FROM '.$this->db->q($defTable).' d WHERE d.system_id = ? AND d.column_id IN '.Db::in(array_keys($formCols)).' AND d.id IN (SELECT MAX(id) FROM '.$this->db->q($defTable).' WHERE system_id = ? GROUP BY column_id) ORDER BY d.column_id', [$appId, $appId]);
        $docs = $this->docs->findByIds($this->names->schemaCollection($appId), array_map(static fn (array $r): string => (string) $r['mongo_object_id'], $rows));
        foreach ($rows as $r) {
            $col = (int) $r['column_id'];
            $doc = $docs[(string) $r['mongo_object_id']] ?? null;
            $schema = is_array($doc['schema'] ?? null) ? $doc['schema'] : [];
            // runtimeState 是设计器的临时状态（选中项、折叠），不算内容（与 BlueprintSyncer::sameSchema 同口径）
            unset($schema['runtimeState']);
            $data = [
                'title' => (string) ($doc['title'] ?? $r['title'] ?? ''),
                'formSchema' => $this->refs->encode(is_array($schema['formSchema'] ?? null) ? $schema['formSchema'] : [], $this->defColumn(...)),
                'fieldSchema' => $this->refs->encode(array_values(is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : []), $this->defColumn(...)),
            ];
            $extra = array_diff_key($schema, ['formSchema' => 1, 'fieldSchema' => 1]);
            if ($extra !== []) {
                $data['extra'] = $this->refs->encode($extra, $this->defColumn(...));
            }
            $pkg->put('form:'.$col, 'form', (string) ($columns[$col]['name'] ?? $data['title']), 'sys:'.$appId, 'col:'.$col, $data);
        }
    }

    /** @param list<int> $colIds */
    private function readFlows(LogicalPackage $pkg, int $appId, array $colIds): void
    {
        $t = $this->names->approvalFlows($appId);
        if ($colIds === [] || ! $this->db->hasTable($t)) {
            return;
        }
        $rows = $this->db->select('SELECT id, column_id, flow_json FROM '.$this->db->q($t).' WHERE system_id = ? AND column_id IN '.Db::in($colIds)." AND status = 'active' ORDER BY column_id, id", [$appId]);
        foreach ($rows as $r) {
            $flow = json_decode((string) $r['flow_json'], true);
            $pkg->put('flow:'.$r['column_id'], 'approval', '审批流', 'sys:'.$appId, 'col:'.$r['column_id'], [
                'flow' => $this->refs->encode(is_array($flow) ? $flow : [], $this->defColumn(...)),
            ]);
        }
    }

    /** @param list<int> $colIds */
    private function readPrints(LogicalPackage $pkg, int $appId, array $colIds): void
    {
        $t = $this->names->printTemplates($appId);
        if ($colIds === [] || ! $this->db->hasTable($t)) {
            return;
        }
        $rows = $this->db->select('SELECT id, column_id, name, mongo_object_id, is_default FROM '.$this->db->q($t).' WHERE system_id = ? AND column_id IN '.Db::in($colIds).' AND deleted_at IS NULL ORDER BY id', [$appId]);
        $docs = $this->docs->findByIds($t, array_map(static fn (array $r): string => (string) $r['mongo_object_id'], $rows));
        foreach ($rows as $r) {
            $doc = $docs[(string) $r['mongo_object_id']] ?? [];
            $body = array_diff_key($doc, array_flip(['_id', 'system_id', 'column_id', 'created_by', 'created_at', 'updated_at', 'mysql_id', 'name', 'company_id']));
            if ($this->ossMap !== []) {
                $body = OssRefs::rewrite($body, $this->ossMap);
            }
            $pkg->put('print:'.$appId.'/'.$r['id'], 'print', (string) $r['name'], 'sys:'.$appId, 'col:'.$r['column_id'], [
                'name' => (string) $r['name'],
                'is_default' => (int) $r['is_default'] === 1,
                'body' => $this->refs->encode($body, $this->defColumn(...)),
            ]);
        }
    }

    /** @param array<int|string, array<string, mixed>> $columns */
    private function readPages(LogicalPackage $pkg, int $appId, array $columns): void
    {
        foreach ($columns as $col => $c) {
            $kind = (string) $c['node_type'];
            if (! in_array($kind, ['dashboard', 'aggregate'], true)) {
                continue;
            }
            $table = $kind === 'dashboard' ? 'dashboard_definitions' : 'aggregate_definitions';
            if (! $this->db->hasTable($table)) {
                continue;
            }
            $defId = $this->publishedPageDefinitionId((int) $col);
            $row = $defId !== null
                ? $this->db->first('SELECT id, schema_json FROM '.$this->db->q($table).' WHERE id = ? AND column_id = ?', [$defId, (int) $col])
                : null;
            $published = $row !== null;
            $row ??= $this->db->first('SELECT id, schema_json FROM '.$this->db->q($table).' WHERE system_app_id = ? AND column_id = ? ORDER BY id DESC LIMIT 1', [$appId, (int) $col]);
            if ($row === null) {
                continue;
            }
            $schema = json_decode((string) $row['schema_json'], true);
            $pkg->put('page:'.$col, 'page', (string) $c['name'], 'sys:'.$appId, 'col:'.$col, [
                'kind' => $kind,
                'published' => $published,
                'schema' => $this->refs->encode(is_array($schema) ? $schema : [], $this->defColumn(...)),
            ]);
        }
    }

    /** @param list<int> $colIds */
    private function readPublish(LogicalPackage $pkg, int $appId, array $colIds): void
    {
        if ($colIds === [] || ! $this->db->hasTable('form_publish')) {
            return;
        }
        $pubs = $this->db->select('SELECT id, column_id, status FROM form_publish WHERE system_app_id = ? AND column_id IN '.Db::in($colIds).' ORDER BY column_id', [$appId]);
        foreach ($pubs as $p) {
            $scopes = $this->scopesOf((int) $p['id']);
            $pkg->put('publish:'.$p['column_id'], 'publish_scope', '发布配置', 'sys:'.$appId, 'col:'.$p['column_id'], [
                'status' => (int) $p['status'],
                'scopes' => $scopes,
            ]);
        }
    }

    /** @return list<array{data_scope: string, member_scope: string, sort_order: int, name: ?string, iam_user_ids: list<int>}> */
    private function scopesOf(int $publishId): array
    {
        $scopes = [];
        foreach ($this->db->select('SELECT id, data_scope, member_scope, sort_order, name FROM form_publish_scope WHERE publish_id = ? ORDER BY sort_order, data_scope', [$publishId]) as $s) {
            $members = array_map('intval', array_column($this->db->select('SELECT iam_user_id FROM form_publish_scope_member WHERE scope_id = ? ORDER BY iam_user_id', [(int) $s['id']]), 'iam_user_id'));
            $scopes[] = [
                'data_scope' => (string) $s['data_scope'],
                'member_scope' => (string) $s['member_scope'],
                'sort_order' => (int) $s['sort_order'],
                'name' => $s['name'] !== null ? (string) $s['name'] : null,
                'iam_user_ids' => $members,
            ];
        }

        return $scopes;
    }

    /**
     * XB2（RB2 P1-3）：某栏目当前的发布范围（规范化，见 ProductionStateReader）；没有发布配置返回 null。
     * 有配置但一条范围都没有返回 []（与「没有配置」区分开）。
     *
     * @return list<array{data_scope: string, member_scope: string, iam_user_ids: list<int>}>|null
     */
    public function publishScopes(int $appId, int $columnId): ?array
    {
        if (! $this->db->hasTable('form_publish')) {
            return null;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $this->db->select('SELECT id FROM form_publish WHERE system_app_id = ? AND column_id = ? ORDER BY id', [$appId, $columnId]));
        if ($ids === []) {
            return null;
        }
        $all = [];
        foreach ($ids as $id) {
            $all = array_merge($all, $this->scopesOf($id));
        }

        return self::normalizeScopes($all);
    }

    /**
     * 发布范围的比较口径：只看「谁 + 看哪些数据」，不看排序号和名称。
     *
     * @param  list<array<string, mixed>>  $scopes
     * @return list<array{data_scope: string, member_scope: string, iam_user_ids: list<int>}>
     */
    public static function normalizeScopes(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $s) {
            if (! is_array($s)) {
                continue;
            }
            $ids = array_values(array_unique(array_map('intval', (array) ($s['iam_user_ids'] ?? []))));
            sort($ids);
            $out[] = ['data_scope' => (string) ($s['data_scope'] ?? ''), 'member_scope' => (string) ($s['member_scope'] ?? ''), 'iam_user_ids' => $ids];
        }
        usort($out, static fn ($a, $b) => [$a['data_scope'], $a['member_scope'], $a['iam_user_ids']] <=> [$b['data_scope'], $b['member_scope'], $b['iam_user_ids']]);

        return $out;
    }

    private function defColumn(int $definitionId): ?int
    {
        if ($this->defColumns === null) {
            $this->defColumns = [];
            // 旧单表时一张表就够；按系统分表时由调用方保证 TableNames 一致，这里只扫旧单表（分表模式下引用退化为 def#id，lint 会报出）
            $t = $this->names->definitions(0);
            if ($this->db->hasTable($t)) {
                foreach ($this->db->select('SELECT id, column_id FROM '.$this->db->q($t)) as $r) {
                    $this->defColumns[(int) $r['id']] = (int) $r['column_id'];
                }
            }
        }

        return $this->defColumns[$definitionId] ?? null;
    }
}
