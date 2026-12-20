<?php

namespace App\Modules\Promo\Storage;

use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * 阿里云 OSS（签名 V1，只用 PUT / DELETE / HEAD 和预签名 GET，不引 SDK）。
 * 配置 promo.oss.*：endpoint（https://oss-cn-xxx.aliyuncs.com）、bucket、access_key_id、access_key_secret、prefix。
 * 未用真实 OSS 调通（见 product/promo-handoff/PV.md），签名算法按官方文档实现并有单测。
 */
final class OssPromoStorage implements PromoStorage
{
    /** @param array{endpoint:string,bucket:string,access_key_id:string,access_key_secret:string,prefix:string} $cfg */
    public function __construct(private readonly array $cfg) {}

    public function put(string $key, string $localFile, string $mime): void
    {
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $obj = $this->object($key);
        $res = Http::timeout(600)->withHeaders([
            'Date' => $date,
            'Content-Type' => $mime,
            'Authorization' => $this->authHeader('PUT', '', $mime, $date, $obj),
        ])->withBody(fopen($localFile, 'r'), $mime)->put($this->objectUrl($obj));
        if (! $res->successful()) {
            throw new \RuntimeException('OSS 上传失败（HTTP '.$res->status().'）');
        }
        @unlink($localFile);
    }

    public function delete(string $key): void
    {
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $obj = $this->object($key);
        Http::timeout(30)->withHeaders(['Date' => $date, 'Authorization' => $this->authHeader('DELETE', '', '', $date, $obj)])->delete($this->objectUrl($obj));
    }

    public function exists(string $key): bool
    {
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $obj = $this->object($key);

        return Http::timeout(15)->withHeaders(['Date' => $date, 'Authorization' => $this->authHeader('HEAD', '', '', $date, $obj)])->head($this->objectUrl($obj))->successful();
    }

    public function respond(string $key, string $downloadName, string $mime, bool $inline = false): Response
    {
        return new RedirectResponse($this->presign($key, 300, $downloadName, $inline), 302, ['Cache-Control' => 'private, no-store']);
    }

    /** 预签名 GET（V1：Signature = base64(hmac-sha1(secret, "GET\n\n\n<Expires>\n/<bucket>/<object>?<子资源>"))） */
    public function presign(string $key, int $ttl, string $downloadName, bool $inline = false, ?int $now = null): string
    {
        $expires = ($now ?? time()) + $ttl;
        $obj = $this->object($key);
        $disp = ($inline ? 'inline' : 'attachment').'; filename="promo.mp4"; filename*=UTF-8\'\''.rawurlencode($downloadName);
        $sub = 'response-content-disposition='.$disp;
        $sig = base64_encode(hash_hmac('sha1', "GET\n\n\n".$expires."\n/".$this->cfg['bucket'].'/'.$obj.'?'.$sub, $this->cfg['access_key_secret'], true));

        return $this->objectUrl($obj).'?'.http_build_query([
            'OSSAccessKeyId' => $this->cfg['access_key_id'], 'Expires' => $expires, 'Signature' => $sig, 'response-content-disposition' => $disp,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function authHeader(string $verb, string $md5, string $type, string $date, string $obj): string
    {
        $str = $verb."\n".$md5."\n".$type."\n".$date."\n/".$this->cfg['bucket'].'/'.$obj;

        return 'OSS '.$this->cfg['access_key_id'].':'.base64_encode(hash_hmac('sha1', $str, $this->cfg['access_key_secret'], true));
    }

    private function object(string $key): string
    {
        if (! preg_match('#^[a-z0-9][a-z0-9/_.-]{0,200}$#', $key) || str_contains($key, '..')) {
            throw new \InvalidArgumentException('非法存储键');
        }

        return ($this->cfg['prefix'] !== '' ? $this->cfg['prefix'].'/' : '').$key;
    }

    private function objectUrl(string $obj): string
    {
        $p = parse_url($this->cfg['endpoint']);

        return ($p['scheme'] ?? 'https').'://'.$this->cfg['bucket'].'.'.($p['host'] ?? '').'/'.implode('/', array_map('rawurlencode', explode('/', $obj)));
    }
}
