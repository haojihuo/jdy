<?php

namespace App\Billing;

use App\Support\Billing\BillingDenied;
use App\Support\Billing\DelegateAttribution;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * billing-service 的「按动作扣点」接口（/api/v1/internal/billing/points/*，见 billing-service PointsInternalController）。
 * 请求头和 BillingClient 一样（内部口令 + 企业 + 用户 + 服务名），委托会话带 X-Delegate-Id（billing 改记到付款企业）。
 *
 * 返回：成功 = data 数组；billing 拒绝（402 点数不够等）抛 BillingDenied（原样透给前端）；billing 不通 = null。
 */
class PointsClient
{
    private const PREFIX = '/api/v1/internal/billing/points';

    public function enabled(): bool
    {
        return (bool) config('points.enabled') && (bool) config('billing.enabled')
            && (string) config('billing.url') !== '' && (string) config('billing.token') !== '';
    }

    /** @param array<string, mixed> $body @return array<string, mixed>|null */
    public function hold(int $companyId, int $userId, array $body): ?array
    {
        return $this->send('POST', '/hold', $body, $companyId, $userId, true);
    }

    /** @param array<string, mixed> $body @return array<string, mixed>|null */
    public function settle(int $companyId, int $userId, int $holdId, array $body = []): ?array
    {
        return $this->send('POST', '/settle', ['hold_id' => $holdId] + $body, $companyId, $userId);
    }

    /** @return array<string, mixed>|null */
    public function cancel(int $companyId, int $userId, int $holdId): ?array
    {
        return $this->send('POST', '/cancel', ['hold_id' => $holdId], $companyId, $userId);
    }

    /** @return array<string, mixed>|null */
    public function quote(int $companyId, string $action, float $units): ?array
    {
        return $this->send('POST', '/quote', ['action' => $action, 'units' => $units], $companyId, 0);
    }

    /** 当前价目表（缓存 60 秒）@return array<string, array<string, mixed>> action → 价 */
    public function prices(): array
    {
        return Cache::remember('points:prices', 60, function (): array {
            $r = $this->send('GET', '/prices', [], 0, 0);
            $out = [];
            foreach ((array) ($r['prices'] ?? []) as $p) {
                if (is_array($p) && isset($p['action'])) {
                    $out[(string) $p['action']] = $p;
                }
            }

            return $out;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     *
     * @throws BillingDenied
     */
    private function send(string $method, string $path, array $body, int $companyId, int $userId, bool $delegate = false): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $headers = [
            'X-Billing-Internal-Token' => (string) config('billing.token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) max(0, $userId),
            'X-Service-Name' => (string) config('billing.service', 'ai-service'),
        ];
        if ($delegate && ($d = DelegateAttribution::current()) !== null) {
            $headers['X-Delegate-Id'] = (string) $d['delegate_id'];
            if ($d['payer_company_id'] > 0) {
                $body['payer_company_id'] = $d['payer_company_id'];
            }
        }
        try {
            $timeout = max(1, (int) config('billing.timeout', 3));
            $req = Http::timeout($timeout)->connectTimeout(min(2, $timeout))->acceptJson()->withHeaders($headers);
            $url = rtrim((string) config('billing.url'), '/').self::PREFIX.$path;
            $resp = $method === 'GET' ? $req->get($url) : $req->post($url, $body);
        } catch (Throwable $e) {
            Log::warning('ai.points.billing_unreachable', ['path' => $path, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        $json = $resp->json();
        $json = is_array($json) ? $json : [];
        if ($resp->successful()) {
            return is_array($json['data'] ?? null) ? $json['data'] : [];
        }
        if (in_array($resp->status(), [402, 403, 409], true) && isset($json['code'])) {
            throw new BillingDenied($resp->status(), $json);
        }
        Log::warning('ai.points.billing_bad_response', ['path' => $path, 'status' => $resp->status(), 'code' => $json['code'] ?? null]);

        return null;
    }
}
