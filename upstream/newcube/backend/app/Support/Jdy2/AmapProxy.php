<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/**
 * 代发高德请求（overlay 新增文件）。高德官方做法：安全密钥放服务端，由代理补上 jscode
 * （lbs.amap.com/api/javascript-api-v2/guide/abc/jscode）。上游域名写死，路径和参数按 config/jdy2_amap.php 的名单。
 *
 * 高德脚本用 <script> 发请求，带不了 Authorization，所以登录后先发一张短期通行 Cookie（加密、HttpOnly、SameSite=Strict、
 * 只在转发路径下带），转发时认它。
 */
final class AmapProxy
{
    private const UPSTREAM = 'https://restapi.amap.com/';

    public const COOKIE = 'jdy2_amap_pass';

    public const COOKIE_PATH = '/api/v1/amap';

    public static function ticket(Request $request, int $companyId, int $userId): Cookie
    {
        $ttl = max(60, (int) config('jdy2_amap.ticket_ttl', 900));
        $value = Crypt::encryptString(json_encode(['p' => 'amap', 'c' => $companyId, 'u' => $userId, 'e' => time() + $ttl]));

        return Cookie::create(self::COOKIE, $value, time() + $ttl, self::COOKIE_PATH, null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT);
    }

    /** @return array{c: int, u: int}|null */
    public static function identity(Request $request): ?array
    {
        $raw = $request->cookies->get(self::COOKIE);
        if (! is_string($raw) || $raw === '' || strlen($raw) > 2048) {
            return null;
        }
        try {
            $t = json_decode(Crypt::decryptString($raw), true);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($t) || ($t['p'] ?? '') !== 'amap' || (int) ($t['e'] ?? 0) < time()) {
            return null;
        }
        $c = (int) ($t['c'] ?? 0);
        $u = (int) ($t['u'] ?? 0);

        return $c > 0 && $u > 0 ? ['c' => $c, 'u' => $u] : null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array{key: string, code: string}  $pair
     * @return array<string, mixed>|null 高德返回的内容；连不上、不是 JSON、太大都是 null
     */
    public static function call(string $path, array $query, array $pair, string $origin): ?array
    {
        $params = [];
        foreach ((array) (config('jdy2_amap.allow')[$path] ?? []) as $name) {
            $v = $query[$name] ?? null;
            if (is_string($v) && $v !== '' && strlen($v) <= 1000) {
                $params[$name] = $v;
            }
        }
        $params['output'] = 'JSON';
        $params['key'] = $pair['key'];
        $params['jscode'] = $pair['code'];
        try {
            // 高德按来源网址核对域名白名单；只带网站地址，不带具体页面
            $r = Http::timeout(max(1, (int) config('jdy2_amap.timeout', 8)))->connectTimeout(4)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['Referer' => rtrim($origin, '/').'/'])
                ->get(self::UPSTREAM.$path, $params);
            $body = $r->body();
        } catch (Throwable $e) {
            // 异常文字里有完整网址（带安全密钥），只记类型
            Log::warning('jdy2_amap.upstream_failed', ['path' => $path, 'type' => $e::class]);

            return null;
        }
        $json = $r->status() === 200 && strlen($body) <= (int) config('jdy2_amap.max_bytes', 524288) && ! str_contains($body, $pair['code'])
            ? json_decode($body, true) : null;
        if (! is_array($json)) {
            Log::warning('jdy2_amap.upstream_bad_answer', ['path' => $path, 'status' => $r->status()]);

            return null;
        }
        if (($json['status'] ?? '1') !== '1') {
            Log::warning('jdy2_amap.upstream_refused', ['path' => $path, 'infocode' => substr(preg_replace('/\D/', '', (string) ($json['infocode'] ?? '')), 0, 8)]);
        }

        return $json;
    }

    /** 高德的错误码换成用户看得懂的话（lbs.amap.com/api/webservice/guide/tools/info） */
    public static function explain(string $infocode): string
    {
        return match ($infocode) {
            '10001', '10013' => 'Key 不对，或者已经被删除、过期，请到高德后台核对',
            '10006' => '域名没放行：请到高德后台，把本站域名加进这个 Key 的域名白名单',
            '10007' => '这个 Key 开了数字签名，请在高德后台把它关掉',
            '10008' => '安全密钥和 Key 对不上，请确认两个是同一行复制来的',
            '10009' => 'Key 的类型不对，请新建一个「Web端(JS API)」类型的 Key',
            '10003', '10044' => '今天的高德用量已经用完，明天恢复，或到高德后台购买',
            '10002', '10012', '10041' => '这个 Key 没有「地理编码」的使用权限，请到高德后台核对',
            '10004', '10014', '10015', '10016', '10019', '10020', '10021', '10029' => '高德现在太忙，请过一分钟再试',
            '10026' => '高德账号被封禁，请联系高德客服',
            default => '高德没有通过'.($infocode !== '' ? '（错误码 '.$infocode.'）' : '').'，请到高德后台核对',
        };
    }
}
