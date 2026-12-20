<?php

namespace Jdy2\TenantKit\Tests\Support;

use Jdy2\TenantKit\Merge\ProductionStateReader;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Merge\UndoCapableWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\DocumentStore;
use Jdy2\TenantKit\Store\TableNames;

/**
 * 测试替身：在临时库上模拟各服务写接口的语义（不是生产实现！生产走 installer 的 HttpProductionWriter）。
 *  - 表单定义 insert-only（MySQL 行 + Mongo 正文），最新 = id 最大；
 *  - 审批流多版本：新建 draft、createVersion 复制 active、enable 把同栏目旧 active 降 history；
 *  - 打印模板原地改，删除 = deleted_at；栏目删除 = 软删，可 restore；client_node_id 幂等；
 *  - 发布配置整份替换；publishForm(null) 已有配置不动。
 * 单测跑 SQLite，回环测试跑真 MySQL（新系统的分表用 CREATE TABLE ... LIKE 模板表）。
 *
 * W1：也模拟 overlay 内部口（补丁 57）——删一版定义（被实例引用时拒绝）、按原 id 恢复打印模板；$undoCapable=false 模拟接口未部署（404）。
 * $failOn：注入故障（'createDefinition' 等方法名），测「关键步骤失败即停 + 自动回滚」。
 */
final class EmulatedWriter implements ProductionWriter, UndoCapableWriter, ProductionStateReader
{
    public ?string $failOn = null;

    public int $calls = 0;

    /** false = 模拟补丁 57 没打（两个内部口 404），Rollbacker 应退回旧做法 */
    public bool $undoCapable = true;

    public function __construct(
        private readonly Db $db,
        private readonly DocumentStore $docs,
        private readonly int $companyId,
        private readonly TableNames $names = new TableNames(),
        private readonly ?int $templateApp = null,
    ) {}

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function guard(string $method, string $key = ''): void
    {
        $this->calls++;
        if ($this->failOn === $method) {
            throw new WriteFailure($method, $key, '注入的故障：'.$method, 500);
        }
    }

    public function createApp(string $name): int
    {
        $this->guard(__FUNCTION__);

        return $this->db->insert('system_apps', ['name' => $name, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    public function renameApp(int $app, string $name): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE system_apps SET name = ? WHERE id = ?', [$name, $app]);
    }

    public function deleteApp(int $app): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('DELETE FROM system_apps WHERE id = ?', [$app]);
        $this->db->exec('DELETE FROM '.$this->db->q($this->names->columns($app)).' WHERE system_app_id = ?', [$app]);
    }

    public function countAppData(int $app): int
    {
        $t = $this->names->instancesIndex($app);

        return $this->db->hasTable($t) ? (int) ($this->db->first('SELECT COUNT(*) AS n FROM '.$this->db->q($t)." WHERE system_id = ? AND status <> 'deleted'", [$app])['n'] ?? 0) : 0;
    }

    public function createColumn(int $app, string $nodeType, string $name, ?int $parentId, string $clientNodeId): int
    {
        $this->guard(__FUNCTION__, $clientNodeId);
        $t = $this->db->q($this->names->columns($app));
        $hit = $this->db->first('SELECT id FROM '.$t.' WHERE system_app_id = ? AND client_node_id = ?', [$app, $clientNodeId]);
        if ($hit) {
            return (int) $hit['id'];
        }
        $id = $this->db->insert($this->names->columns($app), [
            'system_app_id' => $app, 'parent_id' => $parentId, 'node_type' => $nodeType, 'name' => $name, 'sort_no' => 1000,
            'status' => 'active', 'client_node_id' => $clientNodeId, 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1,
            'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);
        $this->db->exec('UPDATE '.$t.' SET code = ? WHERE id = ?', ['col_'.$id, $id]);

        return $id;
    }

    public function renameColumn(int $app, int $column, string $name): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE '.$this->db->q($this->names->columns($app)).' SET name = ?, version = version + 1 WHERE id = ?', [$name, $column]);
    }

    public function moveColumn(int $app, int $column, ?int $parentId): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE '.$this->db->q($this->names->columns($app)).' SET parent_id = ? WHERE id = ?', [$parentId, $column]);
    }

    public function deleteColumn(int $app, int $column): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE '.$this->db->q($this->names->columns($app)).' SET deleted_at = ? WHERE id = ?', [$this->now(), $column]);
    }

    public function restoreColumn(int $app, int $column): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE '.$this->db->q($this->names->columns($app)).' SET deleted_at = NULL WHERE id = ?', [$column]);
    }

    public function countColumnData(int $app, int $column): int
    {
        $t = $this->names->instancesIndex($app);

        return $this->db->hasTable($t) ? (int) ($this->db->first('SELECT COUNT(*) AS n FROM '.$this->db->q($t)." WHERE system_id = ? AND column_id = ? AND status <> 'deleted'", [$app, $column])['n'] ?? 0) : 0;
    }

    public function createDefinition(int $app, int $column, array $schema): int
    {
        $this->guard(__FUNCTION__, (string) $column);
        $title = (string) ($schema['formSchema']['title'] ?? '');
        $oid = $this->docs->insertOne($this->names->schemaCollection($app), ['system_id' => $app, 'column_id' => $column, 'schema' => $schema, 'title' => $title, 'created_by' => 1]);

        return $this->db->insert($this->names->definitions($app), [
            'system_id' => $app, 'column_id' => $column, 'mongo_object_id' => $oid, 'form_key' => (string) $column, 'title' => $title,
            'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);
    }

    public function latestDefinitionId(int $app, int $column): ?int
    {
        $r = $this->db->first('SELECT MAX(id) AS id FROM '.$this->db->q($this->names->definitions($app)).' WHERE system_id = ? AND column_id = ?', [$app, $column]);

        return $r && $r['id'] !== null ? (int) $r['id'] : null;
    }

    public function publishForm(int $app, int $column, ?array $scopes): void
    {
        $this->guard(__FUNCTION__);
        $pub = $this->db->first('SELECT id FROM form_publish WHERE system_app_id = ? AND column_id = ?', [$app, $column]);
        if ($scopes === null) {
            if ($pub && $this->db->first('SELECT id FROM form_publish_scope WHERE publish_id = ?', [(int) $pub['id']])) {
                return;
            }
            $scopes = [['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]];
        }
        $this->writePublish($app, $column, $pub ? (int) $pub['id'] : null, null, $scopes);
    }

    private function writePublish(int $app, int $column, ?int $pubId, ?int $definitionId, array $scopes): void
    {
        if ($pubId === null) {
            $pubId = $this->db->insert('form_publish', ['company_id' => $this->companyId, 'system_app_id' => $app, 'column_id' => $column, 'definition_id' => $definitionId, 'form_key' => (string) $column, 'status' => 1, 'version' => 1, 'published_at' => $this->now(), 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        } elseif ($definitionId !== null) {
            $this->db->exec('UPDATE form_publish SET definition_id = ?, version = version + 1 WHERE id = ?', [$definitionId, $pubId]);
        }
        $this->db->exec('DELETE FROM form_publish_scope_member WHERE publish_id = ?', [$pubId]);
        $this->db->exec('DELETE FROM form_publish_scope WHERE publish_id = ?', [$pubId]);
        foreach ($scopes as $i => $s) {
            $sid = $this->db->insert('form_publish_scope', ['company_id' => $this->companyId, 'publish_id' => $pubId, 'system_app_id' => $app, 'column_id' => $column, 'data_scope' => $s['data_scope'], 'member_scope' => $s['member_scope'], 'sort_order' => (int) ($s['sort_order'] ?? $i), 'name' => $s['name'] ?? null, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            foreach ((array) ($s['iam_user_ids'] ?? []) as $uid) {
                $this->db->insert('form_publish_scope_member', ['company_id' => $this->companyId, 'scope_id' => $sid, 'publish_id' => $pubId, 'system_app_id' => $app, 'iam_user_id' => (int) $uid, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            }
        }
    }

    private function flows(int $app): string
    {
        $t = $this->names->approvalFlows($app);
        $this->ensureLike($t, $this->templateApp ? $this->names->approvalFlows($this->templateApp) : null, 'flows');

        return $t;
    }

    private function prints(int $app): string
    {
        $t = $this->names->printTemplates($app);
        $this->ensureLike($t, $this->templateApp ? $this->names->printTemplates($this->templateApp) : null, 'prints');

        return $t;
    }

    private function ensureLike(string $table, ?string $template, string $kind): void
    {
        if ($this->db->hasTable($table)) {
            return;
        }
        if ($this->db->driver() === 'mysql' && $template !== null) {
            $this->db->exec('CREATE TABLE '.$this->db->q($table).' LIKE '.$this->db->q($template));

            return;
        }
        SqliteTenant::createAppTables($this->db, (int) preg_replace('/\D+/', '', $table), $kind);
    }

    public function createApprovalFlow(int $app, int $column, array $flow): int
    {
        $this->guard(__FUNCTION__);
        $t = $this->flows($app);
        $ver = (int) ($this->db->first('SELECT MAX(version) AS v FROM '.$this->db->q($t).' WHERE column_id = ?', [$column])['v'] ?? 0) + 1;

        return $this->db->insert($t, ['system_id' => $app, 'column_id' => $column, 'version' => $ver, 'status' => 'draft', 'flow_json' => json_encode($flow, JSON_UNESCAPED_UNICODE), 'node_count' => count((array) ($flow['nodes'] ?? [])), 'created_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    public function createApprovalFlowVersion(int $app, int $column): int
    {
        $this->guard(__FUNCTION__);
        $t = $this->flows($app);
        $active = $this->db->first('SELECT flow_json FROM '.$this->db->q($t)." WHERE column_id = ? AND status = 'active'", [$column]);

        return $this->createApprovalFlow($app, $column, $active ? (array) json_decode((string) $active['flow_json'], true) : ['nodes' => []]);
    }

    public function saveApprovalFlow(int $app, int $column, int $flowId, array $flow): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE '.$this->db->q($this->flows($app)).' SET flow_json = ?, node_count = ? WHERE id = ?', [json_encode($flow, JSON_UNESCAPED_UNICODE), count((array) ($flow['nodes'] ?? [])), $flowId]);
    }

    public function enableApprovalFlow(int $app, int $flowId): void
    {
        $this->guard(__FUNCTION__);
        $t = $this->db->q($this->flows($app));
        $row = $this->db->first('SELECT column_id FROM '.$t.' WHERE id = ?', [$flowId]);
        if (! $row) {
            throw new WriteFailure('flows', (string) $flowId, 'approval flow version not found', 422);
        }
        $this->db->exec('UPDATE '.$t." SET status = 'history' WHERE column_id = ? AND status = 'active'", [(int) $row['column_id']]);
        $this->db->exec('UPDATE '.$t." SET status = 'active', published_at = ? WHERE id = ?", [$this->now(), $flowId]);
    }

    public function activeApprovalFlowId(int $app, int $column): ?int
    {
        $t = $this->names->approvalFlows($app);
        if (! $this->db->hasTable($t)) {
            return null;
        }
        $r = $this->db->first('SELECT id FROM '.$this->db->q($t)." WHERE column_id = ? AND status = 'active'", [$column]);

        return $r ? (int) $r['id'] : null;
    }

    public function createPrintTemplate(int $app, int $column, string $name, array $data): int
    {
        $this->guard(__FUNCTION__);
        $t = $this->prints($app);
        $oid = $this->docs->insertOne($t, $data + ['system_id' => $app, 'column_id' => $column, 'created_by' => 1]);
        $id = $this->db->insert($t, ['system_id' => $app, 'column_id' => $column, 'name' => $name, 'mongo_object_id' => $oid, 'is_default' => 0, 'created_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        $this->docs->replaceOne($t, $oid, $data + ['system_id' => $app, 'column_id' => $column, 'created_by' => 1, 'mysql_id' => $id]);

        return $id;
    }

    public function updatePrintTemplate(int $app, int $templateId, string $name, array $data): void
    {
        $this->guard(__FUNCTION__);
        $t = $this->prints($app);
        $row = $this->db->first('SELECT column_id, mongo_object_id FROM '.$this->db->q($t).' WHERE id = ?', [$templateId]);
        $this->db->exec('UPDATE '.$this->db->q($t).' SET name = ? WHERE id = ?', [$name, $templateId]);
        $this->docs->replaceOne($t, (string) $row['mongo_object_id'], $data + ['system_id' => $app, 'column_id' => (int) $row['column_id'], 'created_by' => 1, 'mysql_id' => $templateId]);
    }

    public function deletePrintTemplate(int $app, int $templateId): void
    {
        $this->guard(__FUNCTION__);
        $this->db->exec('UPDATE '.$this->db->q($this->prints($app)).' SET deleted_at = ? WHERE id = ?', [$this->now(), $templateId]);
    }

    public function deleteDefinition(int $app, int $column, int $definitionId): bool
    {
        $this->guard(__FUNCTION__, (string) $column);
        if (! $this->undoCapable) {
            throw new WriteFailure('definitions', (string) $definitionId, '资源不存在', 404);
        }
        $t = $this->names->definitions($app);
        $row = $this->db->first('SELECT id, mongo_object_id FROM '.$this->db->q($t).' WHERE id = ? AND system_id = ? AND column_id = ?', [$definitionId, $app, $column]);
        if ($row === null) {
            return true;
        }
        $idx = $this->names->instancesIndex($app);
        if ($this->db->hasTable($idx) && (int) ($this->db->first('SELECT COUNT(*) AS n FROM '.$this->db->q($idx).' WHERE definition_id = ?', [$definitionId])['n'] ?? 0) > 0) {
            return false;
        }
        $this->db->exec('DELETE FROM '.$this->db->q($t).' WHERE id = ?', [$definitionId]);
        $this->docs->deleteByIds($this->names->schemaCollection($app), [(string) $row['mongo_object_id']]);

        return true;
    }

    public function restorePrintTemplate(int $app, int $templateId): void
    {
        $this->guard(__FUNCTION__);
        if (! $this->undoCapable) {
            throw new WriteFailure('prints', (string) $templateId, '资源不存在', 404);
        }
        $this->db->exec('UPDATE '.$this->db->q($this->prints($app)).' SET deleted_at = NULL WHERE id = ?', [$templateId]);
    }

    public function unpublishForm(int $app, int $column): void
    {
        $this->guard(__FUNCTION__, (string) $column);
        if (! $this->undoCapable) {
            throw new WriteFailure('publish', (string) $column, '资源不存在', 404);
        }
        foreach ($this->db->select('SELECT id FROM form_publish WHERE system_app_id = ? AND column_id = ?', [$app, $column]) as $p) {
            $this->db->exec('DELETE FROM form_publish_scope_member WHERE publish_id = ?', [(int) $p['id']]);
            $this->db->exec('DELETE FROM form_publish_scope WHERE publish_id = ?', [(int) $p['id']]);
            $this->db->exec('DELETE FROM form_publish WHERE id = ?', [(int) $p['id']]);
        }
    }

    public function createPageDefinition(int $app, int $column, string $kind, array $schema): int
    {
        $this->guard(__FUNCTION__);
        $t = $kind === 'dashboard' ? 'dashboard_definitions' : 'aggregate_definitions';
        $ver = (int) ($this->db->first('SELECT MAX(version) AS v FROM '.$t.' WHERE system_app_id = ? AND column_id = ?', [$app, $column])['v'] ?? 0) + 1;

        return $this->db->insert($t, ['system_app_id' => $app, 'column_id' => $column, 'version' => $ver, 'schema_json' => json_encode($schema, JSON_UNESCAPED_UNICODE), 'created_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    public function publishPage(int $app, int $column, int $definitionId, ?array $scopes): void
    {
        $this->guard(__FUNCTION__);
        $pub = $this->db->first('SELECT id FROM form_publish WHERE system_app_id = ? AND column_id = ?', [$app, $column]);
        if ($pub && $scopes === null) {
            $this->db->exec('UPDATE form_publish SET definition_id = ? WHERE id = ?', [$definitionId, (int) $pub['id']]);

            return;
        }
        $this->writePublish($app, $column, $pub ? (int) $pub['id'] : null, $definitionId, $scopes ?? [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]]);
    }

    public function publishedPageDefinitionId(int $app, int $column): ?int
    {
        $r = $this->db->first('SELECT definition_id FROM form_publish WHERE system_app_id = ? AND column_id = ?', [$app, $column]);

        return $r && $r['definition_id'] !== null ? (int) $r['definition_id'] : null;
    }

    /** XB2：读当前发布范围（同 TenantReader::publishScopes 的口径） */
    public function currentPublishScopes(int $app, int $column): ?array
    {
        $pubs = $this->db->select('SELECT id FROM form_publish WHERE system_app_id = ? AND column_id = ? ORDER BY id', [$app, $column]);
        if ($pubs === []) {
            return null;
        }
        $all = [];
        foreach ($pubs as $p) {
            foreach ($this->db->select('SELECT id, data_scope, member_scope FROM form_publish_scope WHERE publish_id = ?', [(int) $p['id']]) as $sc) {
                $all[] = ['data_scope' => $sc['data_scope'], 'member_scope' => $sc['member_scope'],
                    'iam_user_ids' => array_map('intval', array_column($this->db->select('SELECT iam_user_id FROM form_publish_scope_member WHERE scope_id = ?', [(int) $sc['id']]), 'iam_user_id'))];
            }
        }

        return TenantReader::normalizeScopes($all);
    }
}
