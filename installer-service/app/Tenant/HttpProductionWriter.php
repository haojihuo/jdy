<?php

namespace App\Tenant;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Merge\ProductionStateReader;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\UndoCapableWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Store\ArrayDocumentStore;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\TableNames;

/**
 * 回写客户正式企业的唯一实现：**全部走各服务的写接口**（URL、请求头与 ai-service/app/Publish/TenantWriter.php 一致），
 * 不直写任何正式库 —— jdy2_installer_rw 对正式库本来就只有 SELECT（I 包交接单）。
 *
 * 直连原子服务（不经网关）：网关的设计锁 423 只拦非委托人的设计写，发布本来就要写被锁的系统；
 * 原子服务自己的校验（字段 code、审批可发布性、懒建表、缓存）照常生效。请求头：
 *   X-Company-Id / X-User-Id / X-Operator-Id（发布人 = 客户企业点「发布」的人）、X-Internal-Service-Token（公共内部口令，审计 Z-036）、
 *   打印另带 X-System-Id。
 * 读方法（最新定义、启用版本、数据条数）走只读库连接，省掉一串 GET。
 *
 * W1（G §5 ①）：回滚用的三个反操作走 overlay 内部口（补丁 57）：
 *   DELETE forms   /api/v1/internal/jdy2/form-definitions/{id}        删一版定义（被数据引用 → 409 DEFINITION_IN_USE → 返回 false）
 *   POST   print   /api/v1/internal/jdy2/print-templates/{id}/restore 按原 id 恢复软删的打印模板
 *   DELETE company /api/v1/internal/jdy2/form-publish/{app}/{col}     删发布时为已有栏目新写的发布配置
 * 接口不在（404/405）时 Rollbacker 退回旧做法。
 *
 * XB2（RB2 P1-2）：三个撤销口不再认全平台共享的 INTERNAL_SERVICE_TOKEN，改认 installer 专用的 INSTALLER_UNDO_TOKEN
 * （头 X-Installer-Undo-Token，只写进 installer / company / forms / print 四方 .env，25 与 apply-overlay 生成和写入），
 * 并且只对「本次任务登记过的补偿对象」发出（limitUndoTo：发布任务自己的 journal、企业回滚的那次发布的 journal、
 * 残留清理里核对过属于该企业发布的条目）；没登记的对象一律不调，直接按 403 失败进残留。
 * XB2（RB2 P1-3）：实现 ProductionStateReader，回滚 / 重试前读当前发布范围与补偿记录比对。
 */
class HttpProductionWriter implements ProductionWriter, UndoCapableWriter, ProductionStateReader
{
    private TenantReader $reader;

    /** @var array<string, true>|null 允许撤销的对象（null = 还没登记 = 一个都不允许） */
    private ?array $undoScope = null;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
        private readonly Db $readDb,
        private readonly TableNames $names,
    ) {
        $this->reader = new TenantReader($readDb, new ArrayDocumentStore(), $names);
    }

    public function createApp(string $name): int
    {
        return $this->id($this->send('app', $name, fn (PendingRequest $c) => $c->post($this->url('company', '/api/v1/system-apps'), ['name' => mb_substr($name, 0, 50)])), 'app', $name);
    }

    public function renameApp(int $app, string $name): void
    {
        $this->send('app', (string) $app, fn (PendingRequest $c) => $c->put($this->url('company', '/api/v1/system-apps/'.$app), ['name' => mb_substr($name, 0, 50)]));
    }

    public function deleteApp(int $app): void
    {
        $this->send('app', (string) $app, fn (PendingRequest $c) => $c->delete($this->url('company', '/api/v1/system-apps/'.$app)));
    }

    public function countAppData(int $app): int
    {
        return array_sum($this->reader->dataCounts($app, array_map(static fn ($c) => (int) $c['id'], $this->reader->columns($app))));
    }

    public function createColumn(int $app, string $nodeType, string $name, ?int $parentId, string $clientNodeId): int
    {
        $payload = ['node_type' => $nodeType, 'name' => mb_substr($name, 0, 100), 'client_node_id' => $clientNodeId];
        if ($parentId !== null && $parentId > 0) {
            $payload['parent_id'] = $parentId;
        }

        return $this->id($this->send('columns', $clientNodeId, fn (PendingRequest $c) => $c->post($this->url('company', '/api/v1/system-apps/'.$app.'/columns'), $payload)), 'columns', $clientNodeId);
    }

    public function renameColumn(int $app, int $column, string $name): void
    {
        $this->send('columns', (string) $column, fn (PendingRequest $c) => $c->put($this->url('company', '/api/v1/system-apps/'.$app.'/columns/'.$column.'/name'), ['name' => mb_substr($name, 0, 100)]));
    }

    public function moveColumn(int $app, int $column, ?int $parentId): void
    {
        // parent_id 校验是 min:1，顶层靠「不传」表达（与 TenantWriter::moveColumn 同）
        $payload = $parentId !== null && $parentId > 0 ? ['parent_id' => $parentId] : [];
        $this->send('columns', (string) $column, fn (PendingRequest $c) => $c->put($this->url('company', '/api/v1/system-apps/'.$app.'/columns/'.$column.'/move'), $payload));
    }

    public function deleteColumn(int $app, int $column): void
    {
        $this->send('columns', (string) $column, fn (PendingRequest $c) => $c->delete($this->url('company', '/api/v1/system-apps/'.$app.'/columns/'.$column)));
    }

    public function restoreColumn(int $app, int $column): void
    {
        $this->send('columns', (string) $column, fn (PendingRequest $c) => $c->post($this->url('company', '/api/v1/system-apps/'.$app.'/columns/'.$column.'/restore')));
    }

    public function countColumnData(int $app, int $column): int
    {
        return (int) ($this->reader->dataCounts($app, [$column])[$column] ?? 0);
    }

    public function createDefinition(int $app, int $column, array $schema): int
    {
        return $this->id($this->send('definitions', (string) $column, fn (PendingRequest $c) => $c->post($this->url('forms', '/api/v1/forms/designer/definitions'), ['system_id' => $app, 'column_id' => $column, 'schema' => $schema])), 'definitions', (string) $column);
    }

    public function latestDefinitionId(int $app, int $column): ?int
    {
        return $this->reader->latestDefinitionId($app, $column);
    }

    public function publishForm(int $app, int $column, ?array $scopes): void
    {
        $path = '/api/v1/system-apps/'.$app.'/columns/'.$column.'/publish';
        if ($scopes === null) {
            $cur = $this->send('publish', (string) $column, fn (PendingRequest $c) => $c->get($this->url('company', $path)))->json();
            if (is_array($cur) && (int) ($cur['id'] ?? 0) > 0 && ! empty($cur['scopes'])) {
                return;
            }
            $scopes = [['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]];
        }
        // K1：发布配置是整份替换，不带 definition_id 时 company-service 会把它置空；docgen 建 / 启用规则按「已发布定义」认表单
        // （publishedDefinitionId 为空 → 「来源表单还没有发布」），装出来的单据转换规则全部启用失败。带上本栏目最新一版定义（同设计器发布）
        $this->publishVersion($app, $column, $scopes, $this->latestDefinitionId($app, $column));
    }

    /** 发布指定的那一版（收回、放回填写权限用：不能顺手把客户后来存的草稿发布出去） */
    public function publishVersion(int $app, int $column, array $scopes, ?int $def): void
    {
        $path = '/api/v1/system-apps/'.$app.'/columns/'.$column.'/publish';
        $this->send('publish', (string) $column, fn (PendingRequest $c) => $c->put($this->url('company', $path), ['form_key' => (string) $column, 'scopes' => $scopes]
            + ($def !== null ? ['definition_id' => $def] : [])));
    }

    public function createApprovalFlow(int $app, int $column, array $flow): int
    {
        return $this->id($this->send('flows', (string) $column, fn (PendingRequest $c) => $c->post($this->url('workflow', '/api/v1/approval-flows'), ['system_id' => $app, 'column_id' => $column, 'flow' => $flow])), 'flows', (string) $column);
    }

    public function createApprovalFlowVersion(int $app, int $column): int
    {
        return $this->id($this->send('flows', (string) $column, fn (PendingRequest $c) => $c->post($this->url('workflow', '/api/v1/approval-flows/versions'), ['system_id' => $app, 'column_id' => $column])), 'flows', (string) $column);
    }

    public function saveApprovalFlow(int $app, int $column, int $flowId, array $flow): void
    {
        $this->send('flows', (string) $column, fn (PendingRequest $c) => $c->post($this->url('workflow', '/api/v1/approval-flows'), ['system_id' => $app, 'column_id' => $column, 'id' => $flowId, 'flow' => $flow]));
    }

    public function enableApprovalFlow(int $app, int $flowId): void
    {
        $this->send('flows', (string) $flowId, fn (PendingRequest $c) => $c->post($this->url('workflow', '/api/v1/approval-flows/'.$flowId.'/enable'), ['system_id' => $app]));
    }

    public function activeApprovalFlowId(int $app, int $column): ?int
    {
        return $this->reader->activeFlowId($app, $column);
    }

    public function createPrintTemplate(int $app, int $column, string $name, array $data): int
    {
        return $this->id($this->send('prints', $name, fn (PendingRequest $c) => $c->withHeaders(['X-System-Id' => (string) $app])->post($this->url('print', '/api/v1/print-templates'), ['system_id' => $app, 'column_id' => $column, 'name' => $name, 'data' => $data])), 'prints', $name);
    }

    public function updatePrintTemplate(int $app, int $templateId, string $name, array $data): void
    {
        $this->send('prints', (string) $templateId, fn (PendingRequest $c) => $c->withHeaders(['X-System-Id' => (string) $app])->put($this->url('print', '/api/v1/print-templates/'.$templateId), ['system_id' => $app, 'name' => $name, 'data' => $data]));
    }

    public function deletePrintTemplate(int $app, int $templateId): void
    {
        $this->send('prints', (string) $templateId, fn (PendingRequest $c) => $c->withHeaders(['X-System-Id' => (string) $app])->delete($this->url('print', '/api/v1/print-templates/'.$templateId)));
    }

    public function deleteDefinition(int $app, int $column, int $definitionId): bool
    {
        $this->assertUndoAllowed('definitions', 'def:'.$app.':'.$column.':'.$definitionId);
        try {
            $r = $this->sendUndo('definitions', (string) $definitionId, fn (PendingRequest $c) => $c->delete($this->url('forms', '/api/v1/internal/jdy2/form-definitions/'.$definitionId), ['system_id' => $app, 'column_id' => $column]));
        } catch (WriteFailure $e) {
            if ($e->httpStatus === 409) {
                return false; // DEFINITION_IN_USE：已被数据引用
            }
            throw $e;
        }

        return (bool) ($r->json('data.deleted') ?? true) || $r->json('data.reason') === 'NOT_FOUND';
    }

    public function restorePrintTemplate(int $app, int $templateId): void
    {
        $this->assertUndoAllowed('prints', 'print:'.$app.':'.$templateId);
        $this->sendUndo('prints', (string) $templateId, fn (PendingRequest $c) => $c->withHeaders(['X-System-Id' => (string) $app])->post($this->url('print', '/api/v1/internal/jdy2/print-templates/'.$templateId.'/restore'), ['system_id' => $app]));
    }

    public function unpublishForm(int $app, int $column): void
    {
        $this->assertUndoAllowed('publish', 'publish:'.$app.':'.$column);
        $this->sendUndo('publish', (string) $column, fn (PendingRequest $c) => $c->delete($this->url('company', '/api/v1/internal/jdy2/form-publish/'.$app.'/'.$column)));
    }

    public function createPageDefinition(int $app, int $column, string $kind, array $schema): int
    {
        $seg = $kind === 'dashboard' ? 'dashboard' : 'aggregate';

        return $this->id($this->send('pages', (string) $column, fn (PendingRequest $c) => $c->post($this->url('company', '/api/v1/system-apps/'.$app.'/columns/'.$column.'/'.$seg.'/definition'), ['schema' => $schema])), 'pages', (string) $column);
    }

    public function publishPage(int $app, int $column, int $definitionId, ?array $scopes): void
    {
        $path = '/api/v1/system-apps/'.$app.'/columns/'.$column.'/publish';
        if ($scopes === null) {
            // 发布配置整份替换：保留企业已配的范围，只换 definition_id（TenantWriter::publishPage 同）
            $cur = $this->send('pages', (string) $column, fn (PendingRequest $c) => $c->get($this->url('company', $path)))->json();
            $scopes = [];
            foreach ((is_array($cur) && is_array($cur['scopes'] ?? null)) ? $cur['scopes'] : [] as $i => $s) {
                if (! is_array($s) || ! isset($s['data_scope'], $s['member_scope'])) {
                    continue;
                }
                $row = ['data_scope' => (string) $s['data_scope'], 'member_scope' => (string) $s['member_scope'], 'sort_order' => (int) ($s['sort_order'] ?? $i)];
                if ($row['member_scope'] === 'custom') {
                    $row['iam_user_ids'] = array_values(array_map('intval', (array) ($s['iam_user_ids'] ?? [])));
                }
                $scopes[] = $row;
            }
            $scopes = $scopes ?: [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]];
        }
        $this->send('pages', (string) $column, fn (PendingRequest $c) => $c->put($this->url('company', $path), ['definition_id' => $definitionId, 'scopes' => $scopes]));
    }

    public function publishedPageDefinitionId(int $app, int $column): ?int
    {
        return $this->reader->publishedPageDefinitionId($column);
    }

    public function currentPublishScopes(int $app, int $column): ?array
    {
        return $this->reader->publishScopes($app, $column);
    }

    /**
     * 登记本次允许撤销的对象（取自补偿记录）。只认三类会调撤销口的记录：
     * definition_saved（删那一版定义）、print_deleted（按原 id 恢复）、form_published（删发布配置）。可多次调用，累加。
     *
     * @param  list<array<string, mixed>>  $entries
     */
    public function limitUndoTo(array $entries): void
    {
        $this->undoScope ??= [];
        foreach ($entries as $e) {
            if (! is_array($e)) {
                continue;
            }
            $app = (int) ($e['app'] ?? 0);
            switch ($e['op'] ?? '') {
                case 'definition_saved':
                    $this->undoScope['def:'.$app.':'.(int) ($e['col'] ?? 0).':'.(int) ($e['def'] ?? 0)] = true;
                    break;
                case 'print_deleted':
                    $this->undoScope['print:'.$app.':'.(int) ($e['tpl'] ?? 0)] = true;
                    break;
                case 'form_published':
                    $this->undoScope['publish:'.$app.':'.(int) ($e['col'] ?? 0)] = true;
                    break;
            }
        }
    }

    private function assertUndoAllowed(string $step, string $key): void
    {
        if (! isset($this->undoScope[$key])) {
            throw new WriteFailure($step, $key, '撤销口只对本次任务登记过的补偿对象发出，'.$key.' 不在其中', 403);
        }
    }

    // ------------------------------------------------------------------

    /** 撤销口：只带 installer 专用口令（不带公共内部口令） */
    private function sendUndo(string $step, string $key, callable $call): Response
    {
        $token = (string) config('installer.services.undo_token', '');
        if ($token === '') {
            throw new WriteFailure($step, $key, 'installer 没有配置 INSTALLER_UNDO_TOKEN（重跑 25-installer-service.sh），撤销口不调', 403);
        }

        // 撤销口在上游服务里同样先过内部口令中间件（INTERNAL_TOKEN_ENFORCE 打开后不带就 401，回滚全失败）：与正式写口一样带上
        $internal = (string) config('installer.services.internal_service_token', '');

        return $this->send($step, $key, $call, Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter([
            'X-Company-Id' => (string) $this->companyId,
            'X-User-Id' => (string) $this->userId,
            'X-Operator-Id' => (string) $this->userId,
            'X-Internal-Service-Token' => $internal !== '' ? $internal : null,
            'X-Installer-Undo-Token' => $token,
            'X-Service-Name' => 'installer-service',
        ])));
    }

    private function send(string $step, string $key, callable $call, ?PendingRequest $client = null): Response
    {
        try {
            $r = $call($client ?? $this->client());
        } catch (ConnectionException $e) {
            throw new WriteFailure($step, $key, '服务不可达：'.$e->getMessage());
        }
        if ($r->failed()) {
            $msg = (string) ($r->json('message') ?? '');
            $errors = $r->json('errors');
            if (is_array($errors)) {
                $flat = [];
                array_walk_recursive($errors, static function ($v) use (&$flat) {
                    if (is_string($v)) {
                        $flat[] = $v;
                    }
                });
                $msg .= $flat !== [] ? '：'.implode('；', array_slice($flat, 0, 5)) : '';
            }
            throw new WriteFailure($step, $key, $msg !== '' ? $msg : 'HTTP '.$r->status(), $r->status());
        }

        return $r;
    }

    private function id(Response $r, string $step, string $key): int
    {
        $id = (int) ($r->json('id') ?? $r->json('data.id') ?? 0);
        if ($id <= 0) {
            throw new WriteFailure($step, $key, '接口成功返回但没有给出 id', $r->status());
        }

        return $id;
    }

    private function client(): PendingRequest
    {
        $token = (string) config('installer.services.internal_service_token', '');

        return Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter([
            'X-Company-Id' => (string) $this->companyId,
            'X-User-Id' => (string) $this->userId,
            'X-Operator-Id' => (string) $this->userId,
            'X-Internal-Service-Token' => $token !== '' ? $token : null,
            'X-Service-Name' => 'installer-service',
            'X-Jdy2-Undo-Systems' => \App\Market\Support\GoneSystems::undoHeader($this->companyId), // jdy2-close: undo systems
            'X-Installer-Undo-Token' => \App\Market\Support\GoneSystems::undoToken($this->companyId),
        ]));
    }

    private function url(string $svc, string $path): string
    {
        return config('installer.services.'.$svc).$path;
    }
}
