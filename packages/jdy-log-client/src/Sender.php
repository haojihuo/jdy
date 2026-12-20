<?php

namespace Jdy2\LogClient;

use Illuminate\Support\Facades\Http;
use Throwable;

/** 一次 POST /api/v1/internal/log/ingest。口令只进请求头，不进日志。 */
class Sender
{
    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{ok: bool, rejected: list<array{index: int, reason: string}>, error: ?string}
     */
    public function send(array $records): array
    {
        $token = (string) config('jdy_log.token', '');
        if ($token === '') {
            return ['ok' => false, 'rejected' => [], 'error' => 'token_not_configured'];
        }
        try {
            $res = Http::timeout(max(1, (int) config('jdy_log.timeout', 5)))
                ->connectTimeout(2)
                ->acceptJson()
                ->withHeaders(['X-Log-Internal-Token' => $token, 'X-Service-Name' => LogClient::serviceName()])
                ->post((string) config('jdy_log.url', 'http://127.0.0.1:9231').'/api/v1/internal/log/ingest', ['records' => array_values($records)]);
        } catch (Throwable $e) {
            return ['ok' => false, 'rejected' => [], 'error' => 'connect: '.(new \ReflectionClass($e))->getShortName()];
        }
        if ($res->status() === 200 && $res->json('code') === 'OK') {
            $rejected = $res->json('data.rejected');

            return ['ok' => true, 'rejected' => is_array($rejected) ? array_values($rejected) : [], 'error' => null];
        }

        return ['ok' => false, 'rejected' => [], 'error' => 'http '.$res->status().' '.mb_substr((string) $res->json('code', ''), 0, 48)];
    }
}
