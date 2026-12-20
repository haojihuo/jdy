<?php

namespace App\Domain\Companies;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Re-checks the caller Bearer token with users-service.
 * Client user ids and roles are never read here.
 */
final class UsersBearerClient
{
    public function assertCurrentUser(string $authorization): int
    {
        $payload = $this->get($authorization, '/api/v1/auth/me');
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            throw UsersAuthException::unavailable();
        }

        return $userId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function memberships(string $authorization): array
    {
        $payload = $this->get($authorization, '/api/v1/auth/memberships');
        $rows = $payload['memberships'] ?? null;
        if (! is_array($rows)) {
            throw UsersAuthException::unavailable();
        }

        $memberships = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $memberships[] = $row;
            }
        }

        return $memberships;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $authorization, string $path): array
    {
        $baseUrl = rtrim((string) config('services.users.base_url', ''), '/');
        if ($baseUrl === '') {
            throw UsersAuthException::unavailable();
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->withHeaders([
                    'Authorization' => $authorization,
                ])
                ->get($baseUrl.$path);
        } catch (ConnectionException) {
            throw UsersAuthException::unavailable();
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw UsersAuthException::unauthenticated();
        }

        if (! $response->successful()) {
            throw UsersAuthException::unavailable();
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw UsersAuthException::unavailable();
        }

        return $payload;
    }

    private function timeout(): int
    {
        return max(1, (int) config('services.users.timeout', 10));
    }
}
