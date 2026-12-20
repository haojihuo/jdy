<?php

namespace App\Hs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 平台 SDK（ai-locked）：沙箱里访问平台数据的唯一通道。
 * 走 unix socket（nginx 监听 /run/hs/gw/gateway.sock → 控制面 /internal/v1/*），服务账号 Bearer；
 * 哪些能调由控制面 scope 决定，关掉就是 403 HS_SCOPE_DENIED。
 */
final class PlatformClient
{
    /** @param array<string, mixed> $cfg config('hs.platform') */
    public function __construct(private readonly array $cfg) {}

    /** @return array<string, mixed> */
    public function whoami(): array
    {
        return $this->get('/whoami');
    }

    /**
     * 企业成员搜索（只回 user_id / display_name / level / 部门，不回手机号）。
     *
     * @param  list<int>  $ids
     * @return array{items: list<array<string, mixed>>}
     */
    public function users(?Identity $onBehalf, string $keyword = '', ?int $deptId = null, array $ids = [], int $limit = 50): array
    {
        $q = array_filter(['keyword' => $keyword, 'dept_id' => $deptId, 'ids' => $ids ? implode(',', $ids) : null, 'limit' => $limit], fn ($v) => $v !== null && $v !== '');

        return $this->get('/users', $q, $onBehalf);
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function orgTree(?Identity $onBehalf = null): array
    {
        return $this->get('/org/tree', [], $onBehalf);
    }

    /**
     * 解析某成员在本系统的权限点与数据范围。
     *
     * @return array{user: array<string, mixed>, permissions: array<string, string>, ttl: int}
     */
    public function resolvePermissions(int $userId): array
    {
        $r = $this->get('/perms/resolve', ['user_id' => $userId]);
        $r['permissions'] = (array) ($r['permissions'] ?? []);

        return $r;
    }

    // ---- 公共能力（第 4 批 b 接真实现；现在控制面回 501 HS_NOT_IMPLEMENTED，业务代码请按签名调用并容错）----

    /**
     * 站内信（scope platform.messages.send）：给企业成员发一条通知，走平台消息中心（手机端 / PC 端同时可见）。
     *
     * @param  list<int>  $userIds  收件人 user_id
     * @param  array{link?: string, level?: 'info'|'warn'|'urgent', ref_type?: string, ref_id?: string}  $opts  link 是本系统内相对路径（如 /hazards/12）
     * @return string 消息批次 id
     *
     * @throws HsException HS_SCOPE_DENIED / HS_NOT_IMPLEMENTED / HS_PLATFORM_ERROR
     */
    public function notify(array $userIds, string $title, string $content, array $opts = []): string
    {
        $r = $this->post('/notify', ['user_ids' => array_values(array_map('intval', $userIds)), 'title' => $title, 'content' => $content] + $opts);

        return (string) ($r['id'] ?? '');
    }

    /**
     * 发起平台审批（scope platform.workflow.start）：按本系统 manifest 里声明的 flow_key 起一条审批流。
     *
     * @param  array<string, mixed>  $payload  表单数据（审批单上显示的字段）
     * @return string 审批实例 id
     */
    public function startApproval(string $flowKey, array $payload, int $applicantId): string
    {
        $r = $this->post('/approvals/start', ['flow_key' => $flowKey, 'payload' => $payload, 'applicant_id' => $applicantId]);

        return (string) ($r['id'] ?? '');
    }

    /**
     * 某人的待办 / 已办（scope platform.workflow.tasks）。
     *
     * @param  array{status?: 'todo'|'done'|'all', flow_key?: string, page?: int, page_size?: int}  $filter
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function myTasks(int $userId, array $filter = []): array
    {
        $r = $this->get('/approvals/tasks', ['user_id' => $userId] + $filter);

        return ['items' => (array) ($r['items'] ?? []), 'total' => (int) ($r['total'] ?? 0), 'page' => (int) ($r['page'] ?? 1), 'page_size' => (int) ($r['page_size'] ?? 20)];
    }

    /**
     * 处理一条审批任务（scope platform.workflow.tasks）。
     *
     * @param  'approve'|'reject'|'transfer'|'addsign'  $action
     * @param  array{comment?: string, to_user_id?: int}  $opts  transfer / addsign 需要 to_user_id
     */
    public function actTask(string $taskId, string $action, array $opts = []): void
    {
        $this->post('/approvals/tasks/'.rawurlencode($taskId).'/act', ['action' => $action] + $opts);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = [], ?Identity $onBehalf = null): array
    {
        $resp = $this->http($onBehalf)->get($this->cfg['base_url'].$path, $query);

        return $this->unwrap($resp);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body = [], ?Identity $onBehalf = null): array
    {
        $resp = $this->http($onBehalf)->post($this->cfg['base_url'].$path, $body);

        return $this->unwrap($resp);
    }

    private function http(?Identity $onBehalf): PendingRequest
    {
        $req = Http::timeout((int) $this->cfg['timeout'])
            ->acceptJson()
            ->withToken((string) $this->cfg['token']);
        if ($onBehalf !== null) {
            $req = $req->withHeaders(['X-HS-On-Behalf' => (string) $onBehalf->userId]);
        }
        $socket = (string) $this->cfg['socket'];
        if ($socket !== '') {
            $req = $req->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $socket]]);
        }

        return $req;
    }

    /** @return array<string, mixed> */
    private function unwrap(Response $resp): array
    {
        if ($resp->successful()) {
            return (array) $resp->json();
        }
        $code = (string) ($resp->json('code') ?? 'HS_PLATFORM_ERROR');
        $msg = (string) ($resp->json('message') ?? ('平台接口 http '.$resp->status()));
        $status = match ($resp->status()) {
            403 => 403, 501 => 501, 422 => 422, default => 502
        };
        throw new HsException($code, $msg, $status, ['scope' => $resp->json('scope')]);
    }
}
