<?php

namespace App\Domain\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * users-service 调用 company-service：读企业名称、写企业主数据、建库与补偿删除。
 */
final class CompanyServiceClient
{
    /**
     * @param  list<int>  $companyIds
     * @return array<int, string|null>
     */
    public function namesByIds(array $companyIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $companyIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            Log::warning('company_service.missing_base_url_for_lookup');

            return array_fill_keys($ids, null);
        }

        $responses = Http::pool(fn (Pool $pool) => collect($ids)->map(
            fn (int $id) => $pool->as((string) $id)
                ->timeout($this->timeout())
                ->acceptJson()
                ->withHeaders($this->internalTokenHeaders())
                ->get($this->companySummaryUrl($baseUrl, $id))
        )->all());

        $names = [];
        foreach ($ids as $id) {
            $response = $responses[(string) $id] ?? null;
            if ($response === null || ! $response->successful()) {
                if ($response !== null && $response->status() !== 404) {
                    Log::warning('company_service.lookup_failed', [
                        'company_id' => $id,
                        'status' => $response->status(),
                    ]);
                }
                $names[$id] = null;

                continue;
            }

            $payload = $response->json();
            $name = is_array($payload) ? ($payload['name'] ?? null) : null;
            $names[$id] = is_string($name) && $name !== '' ? $name : null;
        }

        return $names;
    }

    /**
     * @param  list<int>  $companyIds
     * @return array<int, array{name: string|null, status: string}>
     */
    public function infoByIds(array $companyIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $companyIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            Log::warning('company_service.missing_base_url_for_info_lookup');

            return array_fill_keys($ids, ['name' => null, 'status' => 'active']);
        }

        $responses = Http::pool(fn (Pool $pool) => collect($ids)->map(
            fn (int $id) => $pool->as((string) $id)
                ->timeout($this->timeout())
                ->acceptJson()
                ->withHeaders($this->internalTokenHeaders())
                ->get($this->companySummaryUrl($baseUrl, $id))
        )->all());

        $infos = [];
        foreach ($ids as $id) {
            $response = $responses[(string) $id] ?? null;
            if ($response instanceof Response && $response->status() === 404) {
                $infos[$id] = ['name' => null, 'status' => 'missing'];

                continue;
            }
            if (! $response instanceof Response || ! $response->successful()) {
                $infos[$id] = ['name' => null, 'status' => 'active'];

                continue;
            }

            $payload = $response->json();
            if (! is_array($payload)) {
                $infos[$id] = ['name' => null, 'status' => 'active'];

                continue;
            }

            $name = $payload['name'] ?? null;
            $status = $payload['status'] ?? 'active';
            $infos[$id] = [
                'name' => is_string($name) && $name !== '' ? $name : null,
                'status' => is_string($status) ? $status : 'active',
            ];
        }

        return $infos;
    }

    /**
     * Distinguish a deleted company from a company-service outage.
     * missing is only HTTP 404. Timeouts and other errors stay unknown so login is not blocked.
     *
     * @return array{state: 'found'|'missing'|'unknown', company: array<string, mixed>|null}
     */
    public function lookupCompany(int $companyId): array
    {
        if ($companyId <= 0) {
            return ['state' => 'unknown', 'company' => null];
        }

        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            return ['state' => 'unknown', 'company' => null];
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->withHeaders($this->internalTokenHeaders())
                ->get($this->companySummaryUrl($baseUrl, $companyId));
        } catch (ConnectionException $e) {
            Log::warning('company_service.get_by_id_failed', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return ['state' => 'unknown', 'company' => null];
        }

        if ($response->status() === 404) {
            return ['state' => 'missing', 'company' => null];
        }

        if (! $response->successful()) {
            Log::warning('company_service.get_by_id_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            return ['state' => 'unknown', 'company' => null];
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return ['state' => 'unknown', 'company' => null];
        }

        return ['state' => 'found', 'company' => $payload];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCompanyById(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }

        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            return null;
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->withHeaders($this->internalTokenHeaders())
            ->get($this->companySummaryUrl($baseUrl, $companyId));

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            Log::warning('company_service.get_by_id_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : null;
    }

    /**
     * Load enterprise OA credentials from company-service internal API.
     *
     * @throws CompanyWechatConfigException
     */
    public function wechatConfigByCompanyId(int $companyId): CompanyWechatConfig
    {
        if ($companyId <= 0) {
            throw CompanyWechatConfigException::companyNotFound($companyId);
        }

        try {
            $baseUrl = $this->requireBaseUrl();
        } catch (RuntimeException) {
            throw CompanyWechatConfigException::serviceUnavailable();
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId])
            ->get($baseUrl.'/api/v1/internal/weixin-credentials');

        if ($response->status() === 404) {
            throw CompanyWechatConfigException::companyNotFound($companyId);
        }

        if (! $response->successful()) {
            Log::warning('company_service.weixin_credentials_lookup_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            throw CompanyWechatConfigException::serviceUnavailable();
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw CompanyWechatConfigException::serviceUnavailable();
        }

        $appId = $payload['appid'] ?? null;
        $secret = $payload['appsecret'] ?? null;
        $token = $payload['token'] ?? null;

        if (! is_string($appId) || $appId === '' || ! is_string($secret) || $secret === '') {
            throw CompanyWechatConfigException::notConfigured($companyId);
        }

        return new CompanyWechatConfig(
            $companyId,
            $appId,
            $secret,
            is_string($token) && $token !== '' ? $token : null,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createCompany(array $payload): array
    {
        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->post($this->requireBaseUrl().'/api/v1/companies', $payload);

        if ($response->status() === 422) {
            $errors = $response->json('errors');
            if (is_array($errors)) {
                throw ValidationException::withMessages($errors);
            }
        }

        if (! $response->successful()) {
            throw new RuntimeException("\u{521b}\u{5efa}\u{4f01}\u{4e1a}\u{5931}\u{8d25}\uff08HTTP ".$response->status()."\uff09");
        }

        $body = $response->json();
        if (! is_array($body) || ! isset($body['id'])) {
            throw new RuntimeException("\u{521b}\u{5efa}\u{4f01}\u{4e1a}\u{8fd4}\u{56de}\u{6570}\u{636e}\u{5f02}\u{5e38}");
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    public function provisionCompany(int $companyId): array
    {
        $response = Http::timeout($this->provisionTimeout())
            ->acceptJson()
            ->post($this->requireBaseUrl().'/api/v1/companies/'.$companyId.'/provision-db');

        $body = $response->json();
        if (! is_array($body)) {
            Log::warning('company_service.provision_invalid_payload', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            return [
                'company_id' => $companyId,
                'status' => 'failed',
                'message' => "\u{4f01}\u{4e1a}\u{5f00}\u{901a}\u{8fd4}\u{56de}\u{5f02}\u{5e38}",
            ];
        }

        if (! isset($body['status']) && $response->successful()) {
            $body['status'] = 'ready';
        }

        return $body;
    }

    public function deleteCompany(int $companyId): void
    {
        try {
            Http::timeout($this->timeout())
                ->acceptJson()
                ->withHeaders($this->internalTokenHeaders())
                ->delete($this->requireBaseUrl().'/api/v1/internal/companies/'.$companyId);
        } catch (\Throwable $e) {
            Log::warning('company_service.compensating_delete_failed', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 读取租户内平台用户的组织档案（display_name、permission_level、avatar_file_id）。
     *
     * @return array{user_id: int, display_name: string, permission_level: string, avatar_file_id: int|null}|null
     */
    public function orgPlatformUserProfile(int $companyId, int $platformUserId): ?array
    {
        if ($companyId <= 0 || $platformUserId <= 0) {
            return null;
        }

        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            Log::warning('company_service.missing_base_url_for_org_profile');

            return null;
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId])
            ->get($baseUrl.'/api/v1/org/internal/platform-users/'.$platformUserId.'/profile');

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            Log::warning('company_service.org_profile_lookup_failed', [
                'company_id' => $companyId,
                'user_id' => $platformUserId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->json();
        if (! is_array($body) || ! isset($body['user_id'])) {
            return null;
        }

        return [
            'user_id' => (int) $body['user_id'],
            'display_name' => isset($body['display_name']) ? (string) $body['display_name'] : '',
            'permission_level' => isset($body['permission_level']) ? (string) $body['permission_level'] : '',
            'avatar_file_id' => isset($body['avatar_file_id']) ? (int) $body['avatar_file_id'] : null,
        ];
    }

    /**
     * Look up a bound member by OA openid in the tenant's weixin_member_bind table.
     *
     * @return array{user_id: int, iam_user_id: int, openid: string, unionid: string|null, member_name: string|null}|null
     */
    public function findMemberBindByOpenid(int $companyId, string $openid): ?array
    {
        if ($companyId <= 0 || $openid === '') {
            return null;
        }

        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            Log::warning('company_service.missing_base_url_for_member_bind_lookup');

            return null;
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId])
            ->get($baseUrl.'/api/v1/internal/weixin-member-bind/find-by-openid', [
                'openid' => $openid,
            ]);

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            Log::warning('company_service.member_bind_lookup_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->json();
        if (! is_array($body) || ! isset($body['user_id'])) {
            return null;
        }

        return [
            'user_id' => (int) $body['user_id'],
            'iam_user_id' => (int) ($body['iam_user_id'] ?? 0),
            'openid' => (string) ($body['openid'] ?? ''),
            'unionid' => isset($body['unionid']) ? (string) $body['unionid'] : null,
            'member_name' => isset($body['member_name']) ? (string) $body['member_name'] : null,
        ];
    }

    /**
     * Bind OA openid to a platform user in the tenant's weixin_member_bind table.
     *
     * @return array<string, mixed>|null  the bind record on success, null on failure
     *
     * @throws ValidationException
     */
    public function createMemberBind(int $companyId, int $userId, string $openid, ?string $unionid): ?array
    {
        $baseUrl = $this->configuredBaseUrl();
        if ($baseUrl === '') {
            Log::warning('company_service.missing_base_url_for_member_bind');

            return null;
        }

        $payload = [
            'user_id' => $userId,
            'openid' => $openid,
        ];
        if ($unionid !== null && $unionid !== '') {
            $payload['unionid'] = $unionid;
        }

        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId])
            ->post($baseUrl.'/api/v1/internal/weixin-member-bind/bind', $payload);

        if ($response->status() === 422) {
            $errors = $response->json('errors');
            if (is_array($errors)) {
                throw ValidationException::withMessages($errors);
            }
            $message = $response->json('message') ?? "\u{7ed1}\u{5b9a}\u{5931}\u{8d25}";
            throw ValidationException::withMessages(['openid' => [(string) $message]]);
        }

        if (! $response->successful()) {
            Log::warning('company_service.member_bind_failed', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'status' => $response->status(),
            ]);

            return null;
        }

        return $response->json();
    }

    private function companySummaryUrl(string $baseUrl, int $id): string
    {
        return $baseUrl.'/api/v1/internal/companies/'.$id.'/summary';
    }

    /**
     * @return array<string, string>
     */
    private function internalTokenHeaders(): array
    {
        return [
            'X-Internal-Service-Token' => (string) config('services.internal.token', ''),
        ];
    }

    private function configuredBaseUrl(): string
    {
        return rtrim((string) config('services.company.url'), '/');
    }

    private function requireBaseUrl(): string
    {
        $url = $this->configuredBaseUrl();
        if ($url === '') {
            throw new RuntimeException("\u{4f01}\u{4e1a}\u{670d}\u{52a1}\u{5730}\u{5740}\u{672a}\u{914d}\u{7f6e}");
        }

        return $url;
    }

    private function timeout(): int
    {
        return max(1, (int) config('services.company.timeout', 5));
    }

    private function provisionTimeout(): int
    {
        return max(1, (int) config('services.company.provision_timeout', 30));
    }
}
