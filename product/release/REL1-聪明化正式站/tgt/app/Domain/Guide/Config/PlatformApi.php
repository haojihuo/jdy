<?php

namespace App\Domain\Guide\Config;

use App\Domain\PlatformContent\ContentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 以当前登录人的身份回调网关上现有的后台接口：平台守卫、权限点、二次验证、审计全部照走，这里不另开后门。
 * 令牌只在本次请求里用，不落库、不进日志。路径只来自 ConfigActions，不接受模型或前端给的地址。
 */
final class PlatformApi
{
    private function __construct(private readonly string $bearer, private readonly string $verifyToken) {}

    public static function from(Request $request): self
    {
        $auth = (string) $request->headers->get('Authorization', '');

        return new self(str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '', (string) $request->headers->get('X-Ops-Verify-Token', ''));
    }

    /** @return array<string, mixed> 响应里的 data */
    public function read(string $path): array
    {
        $r = $this->send('GET', $path, null);
        if ($r['ok']) {
            return $r['data'];
        }
        if (in_array($r['status'], [401, 403, 428], true)) {
            throw new ContentException(403, 'FORBIDDEN', '你没有查看或修改这一项的权限：'.$r['message']);
        }
        if ($r['status'] === 404) {
            throw new ContentException(404, 'TARGET_NOT_FOUND', '没有找到要改的对象');
        }
        throw new ContentException(503, 'PLATFORM_UNAVAILABLE', '现在读不到平台的真实数据，没有做任何改动，请稍后再试');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, unsure: bool, status: int, code: string, message: string, data: array<string, mixed>}
     *         unsure = 超时或 5xx：可能已经写进去了，调用方只能回读，不能重发
     */
    public function write(string $method, string $path, array $body): array
    {
        return $this->send($method, $path, $body);
    }

    private function send(string $method, string $path, ?array $body): array
    {
        $base = rtrim((string) config('guide.config.gateway_url', ''), '/');
        if ($base === '' || $this->bearer === '') {
            throw new ContentException(503, 'PLATFORM_UNAVAILABLE', '配置助手还没有接好平台接口，没有做任何改动');
        }
        $client = Http::withToken($this->bearer)->acceptJson()->connectTimeout(3)->timeout((int) config('guide.config.timeout', 20));
        if ($this->verifyToken !== '') {
            $client = $client->withHeaders(['X-Ops-Verify-Token' => $this->verifyToken]);
        }
        try {
            $r = $body === null ? $client->get($base.'/api/v1/'.$path) : $client->asJson()->send($method, $base.'/api/v1/'.$path, ['json' => $body]);
        } catch (ConnectionException) {
            Log::warning('guide.config.gateway_timeout', ['method' => $method, 'path' => strtok($path, '?')]);

            return ['ok' => false, 'unsure' => true, 'status' => 0, 'code' => 'TIMEOUT', 'message' => '平台接口没有及时答复', 'data' => []];
        }
        $json = $r->json();
        $json = is_array($json) ? $json : [];
        $data = $json['data'] ?? [];

        return [
            'ok' => $r->successful() && $json !== [],
            'unsure' => $r->serverError() || ($r->successful() && $json === []),
            'status' => $r->status(),
            'code' => mb_substr(is_scalar($json['code'] ?? null) ? (string) $json['code'] : '', 0, 60),
            'message' => mb_substr(is_string($json['message'] ?? null) ? $json['message'] : '接口返回 '.$r->status(), 0, 300),
            'data' => is_array($data) ? $data : [],
        ];
    }
}
