<?php

namespace App\SiteDomain\Cdn;

use App\SiteDomain\Support\Redact;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * 007CDN 用户 API 的 HTTP 层：主机白名单、只 https、不跟随跳转、20 秒超时、成功 = HTTP 2xx 且 code===0。
 * 只有 GET 会自动重试；写请求超时 / 5xx 标记 uncertain，由上层先查再决定。
 */
class Cdn007Client
{
    /** 只认这里的主机，平台页不能填 */
    public const HOSTS = ['user007cdn.007cdn.cn'];

    private const PREFIX = '/api/v1';

    private readonly string $base;

    public function __construct(#[SensitiveParameter] private readonly string $keyId, #[SensitiveParameter] private readonly string $secret, ?string $host = null)
    {
        $this->base = self::baseUrl($host ?? self::HOSTS[0]);
        if ($keyId === '' || $secret === '') {
            throw new CdnError('CDN_NO_CREDENTIALS', '还没有填写 CDN 密钥', true);
        }
        if (preg_match('/^[\x21-\x7E]{4,256}$/D', $keyId) !== 1 || preg_match('/^[\x21-\x7E]{4,512}$/D', $secret) !== 1) {
            throw new CdnError('CDN_NO_CREDENTIALS', 'CDN 密钥格式不对', true);
        }
    }

    public static function baseUrl(string $host): string
    {
        $test = (string) config('site_domain.cdn_test_base', '');
        if ($test !== '' && app()->environment('testing') && preg_match('#^http://127\.0\.0\.1:\d{2,5}$#D', $test) === 1) {
            return $test.self::PREFIX;
        }
        if (! in_array($host, self::HOSTS, true)) {
            throw new CdnError('CDN_HOST_FORBIDDEN', 'CDN 接口主机不在允许清单里');
        }

        return 'https://'.$host.self::PREFIX;
    }

    /** @return array{data: mixed, meta: mixed} */
    public function get(string $path, array $query = []): array
    {
        for ($i = 0; ; $i++) {
            try {
                return $this->send('GET', $path, $query, null);
            } catch (CdnError $e) {
                if ($i >= 2 || ! in_array($e->errorCode, ['CDN_UNAVAILABLE', 'CDN_TIMEOUT'], true)) {
                    throw $e;
                }
                usleep(app()->environment('testing') ? 1000 : 400000 * ($i + 1));
            }
        }
    }

    /** @return array{data: mixed, meta: mixed} */
    public function write(string $method, string $path, ?array $body = null): array
    {
        return $this->send($method, $path, [], $body);
    }

    /** @return array{data: mixed, meta: mixed} */
    private function send(string $method, string $path, array $query, ?array $body): array
    {
        CdnPaths::assert($method, $path);
        $write = $method !== 'GET' && ! str_ends_with($path, '/check-dns');
        $where = $method.' '.preg_replace('#/(servers|domains|headers|origins)/[A-Za-z0-9_-]+|/(certificates)/(?!letsencrypt)[A-Za-z0-9_-]+#', '/$1$2/{id}', $path);
        $t = max(1, (int) config('site_domain.cdn_timeout', 20));
        try {
            $req = Http::withHeaders(['X-Access-Key-ID' => $this->keyId, 'X-Access-Key-Secret' => $this->secret])
                ->acceptJson()->timeout($t)->connectTimeout(min(5, $t))->withoutRedirecting();
            $res = match (true) {
                $method === 'GET' => $req->get($this->base.$path, $query),
                $body === null => $req->send($method, $this->base.$path),
                default => $req->send($method, $this->base.$path, ['json' => $body]),
            };
        } catch (ConnectionException) {
            Log::warning('site.cdn.timeout', ['api' => $where]);
            throw new CdnError('CDN_TIMEOUT', 'CDN 接口连不上或超时（'.$where.'）', true, 0, 0, $write);
        }
        $status = $res->status();
        $json = strlen($res->body()) <= 8 * 1024 * 1024 ? $res->json() : null;
        $code = is_array($json) && is_int($json['code'] ?? null) ? $json['code'] : null;
        if ($res->successful() && $code === 0) {
            return ['data' => $json['data'] ?? null, 'meta' => $json['meta'] ?? null];
        }
        $rid = (string) $res->header('X-Request-ID');
        $rid = preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $rid) === 1 ? $rid : '';
        $msg = is_array($json) && is_string($json['message'] ?? null) ? mb_substr(Redact::text($json['message'], [$this->keyId, $this->secret]), 0, 200) : '';
        Log::warning('site.cdn.failed', ['api' => $where, 'status' => $status, 'code' => $code, 'request_id' => $rid, 'message' => $msg]);
        // HTTP 200 里也可能带业务码 4xx（文档：证书仍被绑定返回业务码 409）
        $s = $res->successful() && $code !== null && $code >= 400 && $code < 600 ? $code : $status;
        $tail = '（'.$where.' HTTP '.$status.($code !== null ? ' code '.$code : '').($rid !== '' ? ' '.$rid : '').'）'.($msg !== '' ? '：'.$msg : '');
        $up = (int) $code;
        throw match (true) {
            $s === 401 => new CdnError('CDN_KEY_INVALID', 'CDN 密钥无效或已过期'.$tail, true, 401, 0, false, $up),
            $s === 403 => new CdnError('CDN_FORBIDDEN', 'CDN 拒绝：来源 IP、权限或套餐权益不够'.$tail, true, 403, 0, false, $up),
            $s === 404 => new CdnError('CDN_NOT_FOUND', 'CDN 上没有这个资源'.$tail, false, 404, 0, false, $up),
            $s === 409 => new CdnError('CDN_CONFLICT', 'CDN 状态冲突'.$tail, true, 409, 0, false, $up),
            $s === 429 => new CdnError('CDN_RATE_LIMITED', 'CDN 限流'.$tail, true, 429, self::retryAfter((string) $res->header('Retry-After')), false, $up),
            $s >= 500 => new CdnError('CDN_UNAVAILABLE', 'CDN 服务出错'.$tail, true, $s, 0, $write, $up),
            $status >= 300 && $status < 400 => new CdnError('CDN_REDIRECT', 'CDN 接口返回了跳转，已拒绝'.$tail, false, $status),
            $res->successful() && $code === null => new CdnError('CDN_SCHEMA', 'CDN 返回的内容看不懂'.$tail, true, $status, 0, $write),
            default => new CdnError('CDN_REJECTED', 'CDN 没有接受请求'.$tail, false, $s, 0, false, $up),
        };
    }

    private static function retryAfter(string $v): int
    {
        if (ctype_digit($v)) {
            return max(1, min(3600, (int) $v));
        }
        $ts = $v !== '' ? strtotime($v) : false;

        return $ts === false ? 60 : max(1, min(3600, $ts - time()));
    }
}
