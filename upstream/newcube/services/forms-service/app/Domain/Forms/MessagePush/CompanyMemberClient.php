<?php

namespace App\Domain\Forms\MessagePush;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * 解析 C 类接收人：企业全员 / 部门成员。走 company-service，不走消息引擎内部通讯录。
 */
class CompanyMemberClient
{
    /**
     * @return list<string>
     */
    public function listAllUserIds(int $companyId, string $authorization): array
    {
        $baseUrl = rtrim((string) config('services.company.url', ''), '/');
        if ($baseUrl === '' || $companyId <= 0) {
            return [];
        }
        $url = $baseUrl.'/api/v1/platform/customers/'.$companyId.'/accounts';

        try {
            $response = $this->http($authorization, $companyId)->get($url);
            if (! $response->successful()) {
                FormMessagePushLog::warning('form_message_push.company_accounts_failed', [
                    'company_id' => $companyId,
                    'status' => $response->status(),
                ]);

                return [];
            }
            $body = $response->json();
            $items = is_array($body) ? ($body['items'] ?? []) : [];

            return $this->userIdsFromItems(is_array($items) ? $items : []);
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.company_accounts_exception', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * user_id / iam id → display_name，供正文占位替换（避免只露出数字 id）。
     *
     * @return array<string, string>
     */
    public function listUserNameMap(int $companyId, string $authorization): array
    {
        $baseUrl = rtrim((string) config('services.company.url', ''), '/');
        if ($baseUrl === '' || $companyId <= 0) {
            return [];
        }
        $url = $baseUrl.'/api/v1/org/members';
        $map = [];
        $page = 1;
        $pageSize = 100;
        $guard = 0;

        try {
            while ($guard < 50) {
                $response = $this->http($authorization, $companyId)->get($url, [
                    'page' => $page,
                    'page_size' => $pageSize,
                ]);
                if (! $response->successful()) {
                    FormMessagePushLog::warning('form_message_push.company_org_members_name_map_failed', [
                        'company_id' => $companyId,
                        'status' => $response->status(),
                    ]);
                    break;
                }
                $body = $response->json();
                $items = is_array($body) ? ($body['items'] ?? []) : [];
                if (! is_array($items) || $items === []) {
                    break;
                }
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $name = trim((string) ($item['display_name'] ?? ($item['name'] ?? '')));
                    if ($name === '' || preg_match('/^\d+$/', $name) === 1) {
                        continue;
                    }
                    // 先落 user_id：iam 与别人的 user_id 撞号时，禁止用 iam 盖掉已有 user_id 姓名
                    // （否则正文「仓库负责人」会显示成另一个人，与选人组件不一致）
                    $userId = trim((string) ($item['user_id'] ?? ''));
                    if ($userId !== '') {
                        $map[$userId] = $name;
                    }
                    foreach (['id', 'iam_user_id'] as $key) {
                        if (! isset($item[$key]) || $item[$key] === '' || $item[$key] === null) {
                            continue;
                        }
                        $iam = trim((string) $item[$key]);
                        if ($iam === '' || isset($map[$iam])) {
                            continue;
                        }
                        $map[$iam] = $name;
                    }
                }
                $total = is_array($body) ? (int) ($body['total'] ?? 0) : 0;
                if ($page * $pageSize >= $total || count($items) < $pageSize) {
                    break;
                }
                $page++;
                $guard++;
            }
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.company_org_members_name_map_exception', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
        }

        return $map;
    }

    /**
     * 选人组件 / 旧任务 sendmanids 常为 iam id；pushmessage 认 platform user_id。
     *
     * 默认 preferPlatformUserId=true：任务库里的 id 经前端落库后已是 user_id。
     * 若「张一凡.user_id」=「津点点.iam」，先当 iam 会二次映射成津点点。
     * 仅选人首次换算 / 表单字段运行时值时传 preferPlatformUserId=false。
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function remapIdsToPlatformUserIds(
        array $ids,
        int $companyId,
        string $authorization,
        bool $preferPlatformUserId = true
    ): array {
        return array_values(array_unique(array_values(
            $this->remapIdsToPlatformUserIdsMap($ids, $companyId, $authorization, $preferPlatformUserId)
        )));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> rawId => platform user_id
     */
    public function remapIdsToPlatformUserIdsMap(
        array $ids,
        int $companyId,
        string $authorization,
        bool $preferPlatformUserId = true,
        bool $allowIdentityFallback = true
    ): array {
        $raw = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $raw[] = $id;
            }
        }
        $raw = array_values(array_unique($raw));
        if ($raw === [] || $companyId <= 0) {
            if (! $allowIdentityFallback) {
                return [];
            }
            $identity = [];
            foreach ($raw as $id) {
                $identity[$id] = $id;
            }

            return $identity;
        }

        $baseUrl = rtrim((string) config('services.company.url', ''), '/');
        if ($baseUrl === '') {
            if (! $allowIdentityFallback) {
                return [];
            }
            $identity = [];
            foreach ($raw as $id) {
                $identity[$id] = $id;
            }

            return $identity;
        }

        $iamToUser = [];
        $userIds = [];
        $iamIds = [];
        $url = $baseUrl.'/api/v1/org/members';
        $page = 1;
        $pageSize = 100;
        $guard = 0;

        try {
            while ($guard < 50) {
                $response = $this->http($authorization, $companyId)->get($url, [
                    'page' => $page,
                    'page_size' => $pageSize,
                ]);
                if (! $response->successful()) {
                    FormMessagePushLog::warning('form_message_push.remap_members_failed', [
                        'company_id' => $companyId,
                        'status' => $response->status(),
                    ]);
                    break;
                }
                $body = $response->json();
                $items = is_array($body) ? ($body['items'] ?? []) : [];
                if (! is_array($items) || $items === []) {
                    break;
                }
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $iam = trim((string) ($item['id'] ?? ($item['iam_user_id'] ?? '')));
                    if ($iam !== '') {
                        $iamIds[$iam] = true;
                    }
                    $userId = '';
                    if (isset($item['user_id']) && $item['user_id'] !== '' && $item['user_id'] !== null) {
                        $userId = trim((string) $item['user_id']);
                    }
                    if ($userId !== '') {
                        $userIds[$userId] = true;
                        if ($iam !== '') {
                            $iamToUser[$iam] = $userId;
                        }
                    }
                }
                $total = is_array($body) ? (int) ($body['total'] ?? 0) : 0;
                if ($page * $pageSize >= $total || count($items) < $pageSize) {
                    break;
                }
                $page++;
                $guard++;
            }
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.remap_members_exception', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
            if (! $allowIdentityFallback) {
                return [];
            }
            $identity = [];
            foreach ($raw as $id) {
                $identity[$id] = $id;
            }

            return $identity;
        }

        $out = [];
        $skipped = [];
        foreach ($raw as $id) {
            if ($preferPlatformUserId) {
                if (isset($userIds[$id])) {
                    $out[$id] = $id;
                    continue;
                }
                if (isset($iamToUser[$id])) {
                    $out[$id] = $iamToUser[$id];
                    continue;
                }
                $skipped[] = $id;
                continue;
            }
            if (isset($iamToUser[$id])) {
                $out[$id] = $iamToUser[$id];
                continue;
            }
            if (isset($userIds[$id]) && ! isset($iamIds[$id])) {
                $out[$id] = $id;
                continue;
            }
            $skipped[] = $id;
        }
        if ($skipped !== []) {
            FormMessagePushLog::warning('form_message_push.remap_unmapped_ids', [
                'company_id' => $companyId,
                'ids' => array_slice($skipped, 0, 20),
            ]);
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public function listUserIdsByDept(int $companyId, string $deptId, string $authorization): array
    {
        $baseUrl = rtrim((string) config('services.company.url', ''), '/');
        if ($baseUrl === '' || $companyId <= 0 || trim($deptId) === '') {
            return [];
        }
        $url = $baseUrl.'/api/v1/org/members';
        $ids = [];
        $page = 1;
        $pageSize = 100;
        $guard = 0;

        try {
            while ($guard < 50) {
                $response = $this->http($authorization, $companyId)->get($url, [
                    'dept_id' => $deptId,
                    'page' => $page,
                    'page_size' => $pageSize,
                ]);
                if (! $response->successful()) {
                    FormMessagePushLog::warning('form_message_push.company_org_members_failed', [
                        'company_id' => $companyId,
                        'dept_id' => $deptId,
                        'status' => $response->status(),
                    ]);
                    break;
                }
                $body = $response->json();
                $items = is_array($body) ? ($body['items'] ?? []) : [];
                if (! is_array($items) || $items === []) {
                    break;
                }
                $ids = array_merge($ids, $this->userIdsFromItems($items));
                $total = is_array($body) ? (int) ($body['total'] ?? 0) : 0;
                if ($page * $pageSize >= $total || count($items) < $pageSize) {
                    break;
                }
                $page++;
                $guard++;
            }
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.company_org_members_exception', [
                'company_id' => $companyId,
                'dept_id' => $deptId,
                'error' => $e->getMessage(),
            ]);
        }

        return array_values(array_unique($ids));
    }

    private function http(string $authorization, int $companyId): PendingRequest
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $companyId,
        ];
        $auth = trim($authorization);
        if ($auth !== '') {
            $headers['Authorization'] = str_starts_with($auth, 'Bearer ') ? $auth : ('Bearer '.$auth);
        }

        return Http::timeout((int) config('services.company.timeout', 15))
            ->acceptJson()
            ->withHeaders($headers);
    }

    /**
     * @param  list<mixed>  $items
     * @return list<string>
     */
    private function userIdsFromItems(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $uid = '';
            if (isset($item['user_id']) && $item['user_id'] !== '' && $item['user_id'] !== null) {
                $uid = (string) $item['user_id'];
            }
            // 禁止回落 iam id：会和别人的 platform user_id 撞号，把信发给另一个人
            if ($uid !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $uid)) {
                $ids[] = $uid;
            }
        }

        return $ids;
    }
}
