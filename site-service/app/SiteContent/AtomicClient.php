<?php

namespace App\SiteContent;

use App\Site\Support\SiteException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 内容开通用到的几个**现有**原子服务接口（不改 forms-service / company-service；写法同 ai-service Publish\TenantWriter）：
 *   company-service  POST /api/v1/system-apps {name, description}                         建应用
 *                    POST /api/v1/system-apps/{app}/columns {node_type, name, client_node_id} 建栏目（client_node_id 幂等）
 *                    GET|PUT /api/v1/system-apps/{app}/columns/{col}/publish               发布表单权限
 *                    GET /api/v1/system-apps、/api/v1/system-apps/{app}/columns             列企业已有表单（选择已有表单）
 *   forms-service    POST /api/v1/forms/designer/definitions {system_id, column_id, schema} 建表单定义
 * 租户上下文靠 X-Company-Id / X-User-Id（= 企业里有设计权限的人：站点 owner_user_id 或开通人），服务间口令 X-Internal-Service-Token。
 */
class AtomicClient
{
    public function __construct(private readonly int $companyId, private readonly int $userId) {}

    public function createApp(string $name, string $description): int
    {
        return $this->id($this->send('app', fn (PendingRequest $c) => $c->post($this->company('/api/v1/system-apps'), ['name' => $name, 'description' => $description])));
    }

    public function createColumn(int $appId, string $name, string $clientNodeId): int
    {
        return $this->id($this->send('column', fn (PendingRequest $c) => $c->post($this->company('/api/v1/system-apps/'.$appId.'/columns'), [
            'node_type' => 'form', 'name' => $name, 'client_node_id' => $clientNodeId,
        ])));
    }

    public function createDefinition(int $appId, int $columnId, array $schema): int
    {
        return $this->id($this->send('definition', fn (PendingRequest $c) => $c->post($this->forms('/api/v1/forms/designer/definitions'), [
            'system_id' => $appId, 'column_id' => $columnId, 'schema' => $schema,
        ])));
    }

    /** 从未发布过才写默认权限「全员 · 添加并管理本人数据」（同 TenantWriter::publishForm）；管理员配过的不动 */
    public function publishForm(int $appId, int $columnId): bool
    {
        $path = '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/publish';
        $current = $this->send('publish', fn (PendingRequest $c) => $c->get($this->company($path)))->json();
        if (is_array($current) && (int) ($current['id'] ?? 0) > 0 && is_array($current['scopes'] ?? null) && $current['scopes'] !== []) {
            return false;
        }
        $this->send('publish', fn (PendingRequest $c) => $c->put($this->company($path), [
            'form_key' => (string) $columnId,
            'scopes' => [['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]],
        ]));

        return true;
    }

    /** @return list<array{id: int, name: string}> */
    public function apps(): array
    {
        $rows = $this->send('apps', fn (PendingRequest $c) => $c->get($this->company('/api/v1/system-apps')))->json();
        $rows = is_array($rows['data'] ?? null) ? $rows['data'] : $rows;
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (is_array($r) && (int) ($r['id'] ?? 0) > 0) {
                $out[] = ['id' => (int) $r['id'], 'name' => mb_substr((string) ($r['name'] ?? ''), 0, 100)];
            }
        }

        return $out;
    }

    /** 表单类栏目（form / flow_form） @return list<array{id: int, name: string}> */
    public function formColumns(int $appId): array
    {
        $rows = $this->send('columns', fn (PendingRequest $c) => $c->get($this->company('/api/v1/system-apps/'.$appId.'/columns')))->json();
        $rows = is_array($rows['data'] ?? null) ? $rows['data'] : $rows;
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (is_array($r) && (int) ($r['id'] ?? 0) > 0 && in_array((string) ($r['node_type'] ?? ''), ['form', 'flow_form'], true)) {
                $out[] = ['id' => (int) $r['id'], 'name' => mb_substr((string) ($r['name'] ?? ''), 0, 100)];
            }
        }

        return $out;
    }

    private function send(string $step, callable $call): Response
    {
        try {
            $res = $call($this->client());
        } catch (ConnectionException) {
            throw new SiteException(503, 'CONTENT_UPSTREAM_UNAVAILABLE', '表单服务暂时连不上（'.$step.'），请稍后重试');
        }
        if ($res->failed()) {
            $msg = $res->json('message');
            throw new SiteException(
                $res->status() === 403 ? 403 : 502,
                'CONTENT_UPSTREAM_FAILED',
                '创建表单失败（'.$step.'）：'.(is_string($msg) && $msg !== '' ? mb_substr($msg, 0, 120) : 'HTTP '.$res->status()),
            );
        }

        return $res;
    }

    private function id(Response $res): int
    {
        $id = (int) ($res->json('id') ?? $res->json('data.id') ?? 0);
        if ($id <= 0) {
            throw new SiteException(502, 'CONTENT_UPSTREAM_FAILED', '接口成功返回但没有给出 id');
        }

        return $id;
    }

    private function client(): PendingRequest
    {
        $token = (string) (config('jdy2_internal.internal_service_token') ?: config('site_admin.internal_service_token', ''));

        return Http::timeout((int) config('site_admin.atomic_timeout', 30))->connectTimeout(3)->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $this->companyId,
            'X-User-Id' => (string) $this->userId,
            'X-Operator-Id' => (string) $this->userId,
        ] + ($token === '' ? [] : ['X-Internal-Service-Token' => $token]));
    }

    private function company(string $path): string
    {
        return rtrim((string) config('site.company_url', 'http://127.0.0.1:9207'), '/').$path;
    }

    private function forms(string $path): string
    {
        return rtrim((string) config('site.forms_url', 'http://127.0.0.1:9202'), '/').$path;
    }
}
