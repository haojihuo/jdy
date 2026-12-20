<?php

namespace App\Domain\Org;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * company-service → users-service：平台账号查询与企业成员关系。
 */
class UsersServiceClient
{
    /**
     * @return array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}|null
     */
    public function lookupByMobile(string $mobile, int $companyId): ?array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get($baseUrl.'/api/v1/users/lookup', [
                    'mobile' => $mobile,
                    'company_id' => $companyId,
                ]);

            if ($response->status() === 404) {
                return null;
            }

            if (! $response->successful()) {
                Log::warning('users_service.lookup_failed', [
                    'mobile' => $mobile,
                    'company_id' => $companyId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $body = $response->json();
            if (! is_array($body) || ! isset($body['id'])) {
                return null;
            }

            return [
                'id' => (int) $body['id'],
                'mobile' => isset($body['mobile']) ? (string) $body['mobile'] : null,
                'wechat_bound' => (bool) ($body['wechat_bound'] ?? false),
                'member_status' => isset($body['member_status']) ? (string) $body['member_status'] : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('users_service.lookup_exception', [
                'mobile' => $mobile,
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}|null
     */
    public function provisionByMobile(
        string $mobile,
        int $companyId,
        string $displayName,
        int $operatorUserId
    ): ?array {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->post($baseUrl.'/api/v1/users/provision-by-mobile', [
                    'mobile' => $mobile,
                    'company_id' => $companyId,
                    'display_name' => $displayName,
                    'operator_user_id' => $operatorUserId,
                ]);

            if (! $response->successful()) {
                Log::warning('users_service.provision_failed', [
                    'mobile' => $mobile,
                    'company_id' => $companyId,
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);

                return null;
            }

            $body = $response->json();
            if (! is_array($body) || ! isset($body['id'])) {
                return null;
            }

            return [
                'id' => (int) $body['id'],
                'mobile' => isset($body['mobile']) ? (string) $body['mobile'] : null,
                'wechat_bound' => (bool) ($body['wechat_bound'] ?? false),
                'member_status' => isset($body['member_status']) ? (string) $body['member_status'] : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('users_service.provision_exception', [
                'mobile' => $mobile,
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @throws OrgMemberConflictException
     */
    public function updateUserMobile(
        int $userId,
        string $mobile,
        int $companyId,
        int $operatorUserId
    ): void {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->patch($baseUrl.'/api/v1/users/'.$userId.'/mobile', [
                'mobile' => $mobile,
                'company_id' => $companyId,
                'operator_user_id' => $operatorUserId,
            ]);

        if ($response->successful()) {
            return;
        }

        $message = $this->extractErrorMessage($response->json());
        Log::warning('users_service.update_mobile_failed', [
            'user_id' => $userId,
            'company_id' => $companyId,
            'status' => $response->status(),
            'message' => $message,
        ]);

        throw new OrgMemberConflictException($message);
    }

    /**
     * @throws OrgMemberConflictException
     */
    public function updateMemberStatus(
        int $userId,
        string $memberStatus,
        int $companyId,
        int $operatorUserId
    ): void {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->patch($baseUrl.'/api/v1/user-companies/member-status', [
                'user_id' => $userId,
                'company_id' => $companyId,
                'member_status' => $memberStatus,
                'operator_user_id' => $operatorUserId,
            ]);

        if ($response->successful()) {
            return;
        }

        $message = $this->extractErrorMessage($response->json(), "\u{66f4}\u{65b0}\u{6210}\u{5458}\u{72b6}\u{6001}\u{5931}\u{8d25}");
        Log::warning('users_service.update_member_status_failed', [
            'user_id' => $userId,
            'company_id' => $companyId,
            'status' => $response->status(),
            'message' => $message,
        ]);

        throw new OrgMemberConflictException($message);
    }

    /**
     * @return list<int>
     */
    public function searchUserIdsByMobileKeyword(int $companyId, string $keyword, int $limit = 100): array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '' || $companyId <= 0) {
            return [];
        }

        $digits = preg_replace('/\D+/', '', trim($keyword)) ?? '';
        if ($digits === '' || strlen($digits) < 3) {
            return [];
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get($baseUrl.'/api/v1/users/search-mobile', [
                    'company_id' => $companyId,
                    'q' => $digits,
                    'limit' => $limit,
                ]);

            if (! $response->successful()) {
                Log::warning('users_service.search_mobile_failed', [
                    'company_id' => $companyId,
                    'q' => $digits,
                    'status' => $response->status(),
                ]);

                return [];
            }

            $userIds = $response->json('user_ids');
            if (! is_array($userIds)) {
                return [];
            }

            return array_values(array_filter(
                array_map(static fn ($id) => (int) $id, $userIds),
                static fn (int $id) => $id > 0
            ));
        } catch (\Throwable $e) {
            Log::warning('users_service.search_mobile_exception', [
                'company_id' => $companyId,
                'q' => $digits,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    public function ensureCompanyMembership(int $userId, int $companyId, ?string $permissionLevel = null): void
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $payload = [
            'user_id' => $userId,
            'company_id' => $companyId,
        ];
        if ($permissionLevel !== null && trim($permissionLevel) !== '') {
            $payload['permission_level'] = trim($permissionLevel);
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->post($baseUrl.'/api/v1/user-companies/ensure', $payload);

        if (! $response->successful()) {
            throw new \RuntimeException("\u{65e0}\u{6cd5}\u{786e}\u{4fdd}\u{7528}\u{6237}\u{4f01}\u{4e1a}\u{6210}\u{5458}\u{5173}\u{7cfb}\uff08HTTP ".$response->status()."\uff09");
        }
    }

    /**
     * @param  list<string>  $mobiles
     * @return array<string, array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}>
     */
    public function lookupByMobiles(array $mobiles, int $companyId): array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $response = Http::timeout($this->importTimeout())
            ->acceptJson()
            ->post($baseUrl.'/api/v1/users/lookup-by-mobiles', [
                'mobiles' => array_values($mobiles),
                'company_id' => $companyId,
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('users lookup failed: HTTP '.$response->status());
        }

        $items = $response->json('items');
        if (! is_array($items)) {
            return [];
        }

        $found = [];
        foreach ($items as $mobile => $profile) {
            if (! is_string($mobile) || ! is_array($profile) || ! isset($profile['id'])) {
                continue;
            }
            $found[$mobile] = [
                'id' => (int) $profile['id'],
                'mobile' => isset($profile['mobile']) ? (string) $profile['mobile'] : null,
                'wechat_bound' => (bool) ($profile['wechat_bound'] ?? false),
                'member_status' => isset($profile['member_status']) ? (string) $profile['member_status'] : null,
            ];
        }

        return $found;
    }

    /**
     * @param  list<array{mobile: string, display_name: string}>  $items
     * @return array<string, array{ok: bool, profile: array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}|null, message: string|null}>
     */
    public function provisionByMobiles(int $companyId, array $items, int $operatorUserId): array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $response = Http::timeout($this->importTimeout())
            ->acceptJson()
            ->post($baseUrl.'/api/v1/users/provision-by-mobiles', [
                'company_id' => $companyId,
                'operator_user_id' => $operatorUserId,
                'items' => array_values($items),
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('users provision failed: HTTP '.$response->status());
        }

        $body = $response->json('items');
        if (! is_array($body)) {
            return [];
        }

        $results = [];
        foreach ($body as $item) {
            if (! is_array($item) || ! isset($item['mobile'])) {
                continue;
            }
            $mobile = (string) $item['mobile'];
            $profile = null;
            if (($item['ok'] ?? false) && is_array($item['profile'] ?? null) && isset($item['profile']['id'])) {
                $profile = [
                    'id' => (int) $item['profile']['id'],
                    'mobile' => isset($item['profile']['mobile']) ? (string) $item['profile']['mobile'] : null,
                    'wechat_bound' => (bool) ($item['profile']['wechat_bound'] ?? false),
                    'member_status' => isset($item['profile']['member_status']) ? (string) $item['profile']['member_status'] : null,
                ];
            }
            $results[$mobile] = [
                'ok' => $profile !== null,
                'profile' => $profile,
                'message' => isset($item['message']) ? (string) $item['message'] : null,
            ];
        }

        return $results;
    }

    /**
     * @param  list<array{user_id: int, permission_level?: string|null}>  $items
     * @return array<int, array{ok: bool, message: string|null}>
     */
    public function ensureCompanyMemberships(int $companyId, array $items): array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $response = Http::timeout($this->importTimeout())
            ->acceptJson()
            ->post($baseUrl.'/api/v1/user-companies/ensure-batch', [
                'company_id' => $companyId,
                'items' => array_values($items),
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException("\u{65e0}\u{6cd5}\u{786e}\u{4fdd}\u{7528}\u{6237}\u{4f01}\u{4e1a}\u{6210}\u{5458}\u{5173}\u{7cfb}\uff08HTTP ".$response->status()."\uff09");
        }

        $body = $response->json('items');
        if (! is_array($body)) {
            return [];
        }

        $results = [];
        foreach ($body as $item) {
            if (! is_array($item) || ! isset($item['user_id'])) {
                continue;
            }
            $userId = (int) $item['user_id'];
            $results[$userId] = [
                'ok' => (bool) ($item['ok'] ?? false),
                'message' => isset($item['message']) ? (string) $item['message'] : null,
            ];
        }

        return $results;
    }

    /**
     * 同步租户 iam_user.permission_level → 用户主库 user_companies.permission_level。
     *
     * @throws OrgMemberConflictException
     */
    public function syncPermissionLevel(int $userId, int $companyId, string $permissionLevel): void
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            throw new \RuntimeException('USERS_SERVICE_URL is not configured');
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->patch($baseUrl.'/api/v1/user-companies/permission-level', [
                'user_id' => $userId,
                'company_id' => $companyId,
                'permission_level' => $permissionLevel,
            ]);

        if ($response->successful()) {
            return;
        }

        $message = $this->extractErrorMessage($response->json(), "\u{540c}\u{6b65}\u{6743}\u{9650}\u{7ea7}\u{522b}\u{5931}\u{8d25}");
        Log::warning('users_service.sync_permission_level_failed', [
            'user_id' => $userId,
            'company_id' => $companyId,
            'permission_level' => $permissionLevel,
            'status' => $response->status(),
            'message' => $message,
        ]);

        throw new OrgMemberConflictException($message);
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}>
     */
    public function batchProfiles(array $userIds, int $companyId): array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '' || $userIds === []) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $userIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $mapped = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $mapped += $this->batchProfilesChunk($chunk, $companyId, $baseUrl);
        }

        return $mapped;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}>
     */
    private function batchProfilesChunk(array $userIds, int $companyId, string $baseUrl): array
    {
        if ($userIds === []) {
            return [];
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get($baseUrl.'/api/v1/users/batch', [
                    'ids' => implode(',', $userIds),
                    'company_id' => $companyId,
                ]);

            if (! $response->successful()) {
                Log::warning('users_service.batch_failed', [
                    'company_id' => $companyId,
                    'status' => $response->status(),
                ]);

                return [];
            }

            $items = $response->json('items');
            if (! is_array($items)) {
                return [];
            }

            $mapped = [];
            foreach ($items as $item) {
                if (! is_array($item) || ! isset($item['id'])) {
                    continue;
                }
                $id = (int) $item['id'];
                $mapped[$id] = [
                    'id' => $id,
                    'mobile' => isset($item['mobile']) ? (string) $item['mobile'] : null,
                    'wechat_bound' => (bool) ($item['wechat_bound'] ?? false),
                    'member_status' => isset($item['member_status']) ? (string) $item['member_status'] : null,
                ];
            }

            return $mapped;
        } catch (\Throwable $e) {
            Log::warning('users_service.batch_exception', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.users.base_url', ''), '/');
    }

    private function timeout(): int
    {
        return max(1, (int) config('services.users.timeout', 10));
    }

    private function importTimeout(): int
    {
        return max(1, (int) config('services.users.import_timeout', 120));
    }

    /**
     * @param  mixed  $body
     */
    /**
     * @return int number of revoked tokens
     */
    public function revokeCompanyTokens(int $companyId): int
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            Log::warning('users_service.missing_base_url_for_revoke_tokens');

            return 0;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->delete($baseUrl.'/api/v1/internal/company-sessions/'.$companyId);

            if ($response->successful()) {
                return (int) ($response->json('revoked_count') ?? 0);
            }

            Log::warning('users_service.revoke_company_tokens_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('users_service.revoke_company_tokens_error', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
        }

        return 0;
    }

    private function extractErrorMessage(mixed $body, string $fallback = "\u{66f4}\u{65b0}\u{624b}\u{673a}\u{53f7}\u{5931}\u{8d25}"): string
    {
        if (! is_array($body)) {
            return $fallback;
        }

        $errors = $body['errors'] ?? null;
        if (is_array($errors)) {
            foreach ($errors as $messages) {
                if (is_array($messages) && isset($messages[0]) && is_string($messages[0])) {
                    return $messages[0];
                }
            }
        }

        if (isset($body['message']) && is_string($body['message']) && $body['message'] !== '') {
            return $body['message'];
        }

        return $fallback;
    }
}
