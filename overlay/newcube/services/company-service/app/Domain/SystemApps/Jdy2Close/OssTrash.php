<?php

namespace App\Domain\SystemApps\Jdy2Close;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** 告诉附件服务「这个系统删了 / 找回了」，它据此不算 / 重新算占用；顺便拿回附件数量（契约 product/60 §2.3）。 */
class OssTrash
{
    /** @return array{file_count: int, file_bytes: int}|null 没说成返回 null，由目录补发 */
    public function mark(int $companyId, int $systemId, bool $gone): ?array
    {
        $r = $this->call('post', ['company_id' => $companyId, 'system_id' => $systemId, 'gone' => $gone]);

        return isset($r['file_count'], $r['file_bytes']) ? ['file_count' => (int) $r['file_count'], 'file_bytes' => (int) $r['file_bytes']] : null;
    }

    /** @return array{used_bytes: int, system_bytes: int}|null */
    public function usage(int $companyId, int $systemId): ?array
    {
        $r = $this->call('get', ['company_id' => $companyId, 'system_id' => $systemId]);

        return isset($r['used_bytes'], $r['file_bytes']) ? ['used_bytes' => (int) $r['used_bytes'], 'system_bytes' => (int) $r['file_bytes']] : null;
    }

    /** @param array<string, mixed> $data @return array<string, mixed>|null */
    private function call(string $method, array $data): ?array
    {
        try {
            $r = Http::timeout(8)->connectTimeout(2)->acceptJson()->withHeaders(['X-Internal-Service-Token' => (string) config('services.internal.token', '')])
                ->{$method}(config('jdy2_system_close.oss_url').'/api/v1/internal/jdy2/oss/trashed-systems', $data);
            if ($r->successful() && is_array($r->json())) {
                return $r->json();
            }
            Log::warning('jdy2.system_close.oss_failed', ['company_id' => $data['company_id'], 'system_id' => $data['system_id'], 'status' => $r->status()]);
        } catch (Throwable $e) {
            Log::warning('jdy2.system_close.oss_failed', ['company_id' => $data['company_id'], 'system_id' => $data['system_id'], 'error' => class_basename($e)]);
        }

        return null;
    }
}
