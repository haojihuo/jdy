<?php

namespace App\Ops;

use App\Sources\SourceRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 通知客户（Y2：站内信即可）。收件人 = 企业超管：users customer-stats 的 owner_user_id（实时），取不到用快照 raw 兜底。
 * 通道 = crontab 单人站内信 web/jdy2_partner_notify.php（同 market / partner；X-Internal-Service-Token，幂等键 cs-ops-notify-<单号>）。
 * 地址 / 口令没配 → skipped（不算失败）；发不出去 → failed，custops:ops-notify 每分钟按 1/5/15/60 分钟退避重试，最多 max_tries 次。
 */
final class OpsNotifier
{
    public function __construct(private readonly SourceRegistry $sources)
    {
    }

    public function configured(): bool
    {
        return (string) config('custops_ops.notify.inbox_url', '') !== '' && (string) config('custops_ops.notify.token', '') !== '';
    }

    /** 企业超管 user_id；取不到 null */
    public function ownerOf(int $companyId): ?int
    {
        foreach (['users', 'company'] as $svc) {
            if (! $this->sources->configured($svc)) {
                continue;
            }
            try {
                $res = Http::timeout(3)->connectTimeout(1)->acceptJson()->withHeaders($this->sources->headers($svc))
                    ->get($this->sources->url($svc), ['company_ids' => (string) $companyId]);
                $uid = (int) $res->json('data.companies.'.$companyId.'.owner_user_id', 0);
                if ($res->successful() && $uid > 0) {
                    return $uid;
                }
            } catch (Throwable) {
                // 换下一个源
            }
        }
        $raw = json_decode((string) DB::table('cs_customer_snapshot')->where('company_id', $companyId)->value('raw'), true);
        foreach (['users', 'company'] as $svc) {
            $uid = (int) ($raw[$svc]['owner_user_id'] ?? 0);
            if ($uid > 0) {
                return $uid;
            }
        }

        return null;
    }

    /**
     * 发一条站内信。
     *
     * @return array{status: string, error: string|null} status: sent / failed / skipped
     */
    public function send(int $companyId, string $title, string $content, string $link, string $idemKey, string $level = 'important'): array
    {
        if (! $this->configured()) {
            return ['status' => 'skipped', 'error' => 'NOTIFY_NOT_CONFIGURED'];
        }
        $owner = $this->ownerOf($companyId);
        if ($owner === null) {
            return ['status' => 'failed', 'error' => 'OWNER_NOT_FOUND'];
        }
        try {
            $res = Http::timeout(5)->connectTimeout(2)->acceptJson()->withHeaders([
                'X-Internal-Service-Token' => (string) config('custops_ops.notify.token'), 'X-Service-Name' => 'custops-service',
            ])->post((string) config('custops_ops.notify.inbox_url'), [
                'company_id' => $companyId, 'user_id' => $owner, 'title' => mb_substr($title, 0, 100), 'content' => mb_substr($content, 0, 2000),
                'link' => $link, 'level' => $level, 'idempotency_key' => $idemKey,
            ]);
            if ($res->successful() && $res->json('ok') === true) {
                return ['status' => 'sent', 'error' => null];
            }

            return ['status' => 'failed', 'error' => 'HTTP_'.$res->status().(is_string($res->json('error')) ? ':'.mb_substr($res->json('error'), 0, 40) : '')];
        } catch (Throwable $e) {
            Log::warning('custops.ops.notify_failed', ['company_id' => $companyId, 'error' => class_basename($e)]);

            return ['status' => 'failed', 'error' => 'UNREACHABLE'];
        }
    }
}
