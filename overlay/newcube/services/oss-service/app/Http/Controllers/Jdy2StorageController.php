<?php

namespace App\Http\Controllers;

use App\Models\OssFile;
use App\Support\Jdy2FileLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /storage/{path}（overlay 新增文件）：附件地址的唯一出口（S06-1 / S06-10）。
 * 以前 nginx 直接把目录当静态文件出，不登录、不过期、移进回收站也照样能打开。现在：
 *
 *   公开素材（图标、头像、商品图……）      不要签名，浏览器和 CDN 可以缓存
 *   带有效签名的                            放行，只许浏览器自己缓存，不超过签名剩余时间
 *   没签名 / 过期 / 伪造                    OSS_LINK_MODE=log 记日志照样给，enforce 回 403
 *   移进回收站的                            404
 *   合同、凭证、回单、签名                  从来没有给过永久地址，没有有效签名一律 403，和开关无关
 *   库里没有记录的老文件                    有签名或 log 档照给并记日志；enforce 档没签名 403
 *
 * 文件内容由 nginx 发（X-Accel-Redirect），PHP 只做判断。站点配置没更新时 PHP 自己发，一样能用。
 */
class Jdy2StorageController extends Controller
{
    /** 可以在页面里直接显示的类型；其余一律按附件下载（svg / html 会在主站同源里执行脚本） */
    private const INLINE = [
        'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'bmp' => 'image/bmp', 'webp' => 'image/webp',
        'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
    ];

    private const PRIVATE_DOMAINS = ['approval-signature', 'company-contract', 'company-contract-voucher', 'billing-receipt'];

    public function show(Request $request, string $path): Response
    {
        if (strlen($path) > 1000 || preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*(?:\.[A-Za-z0-9]{1,10})?$#', $path) !== 1) {
            return $this->fail(404, '文件不存在');
        }
        if (preg_match('/\.(?:php\d?|phtml|phar|pht|inc)$/i', $path) === 1) {
            return $this->fail(404, '文件不存在'); // 上传时就拒收，库里不会有；盘上有也不给
        }
        $file = OssFile::query()->withTrashed()->where('object_key', $path)->first(['id', 'enterprise_id', 'biz_domain', 'driver', 'bucket', 'deleted_at']);
        $domain = $file !== null ? (string) $file->biz_domain : (string) Jdy2FileLink::domain($path);
        if ($file !== null && ($file->deleted_at !== null || $file->driver === 'object')) {
            return $this->fail(404, '文件不存在或已删除');
        }

        $public = in_array($domain, (array) config('jdy2_oss.public_domains', []), true);
        $maxAge = 604800;
        if (! $public) {
            $left = Jdy2FileLink::remaining($path, is_string($t = $request->query('jt')) ? $t : '');
            $private = in_array($domain, self::PRIVATE_DOMAINS, true);
            if ($left === null) {
                $enforce = (string) config('jdy2_oss.link_mode', 'log') === 'enforce' || $private;
                Log::warning('jdy2.oss_link.unsigned', [
                    'file_id' => $file?->id, 'enterprise_id' => $file?->enterprise_id, 'biz_domain' => $domain, 'known' => $file !== null,
                    'had_token' => $request->query('jt') !== null, 'referer' => substr((string) parse_url((string) $request->headers->get('Referer', ''), PHP_URL_PATH), 0, 120),
                    'agent' => substr((string) $request->userAgent(), 0, 80), 'denied' => $enforce,
                ]);
                if ($enforce) {
                    return $this->fail(403, '链接已过期，请回到原来的页面刷新后再打开');
                }
                $left = 60; // 切到 enforce 时不能还有人拿着缓存打开
            }
            $maxAge = $private ? 0 : min($left, 3600);
        }

        $disk = $file !== null && is_string($file->bucket) && $file->bucket !== '' ? $file->bucket : 'public';
        if (! in_array($disk, ['public', 'local'], true) || ! Storage::disk($disk)->exists($path)) {
            return $this->fail(404, '文件不存在');
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $headers = [
            'Content-Type' => self::INLINE[$ext] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $public ? 'public, max-age='.$maxAge : ($maxAge > 0 ? 'private, max-age='.$maxAge : 'private, no-store'),
        ];
        if (! isset(self::INLINE[$ext])) {
            $headers['Content-Disposition'] = 'attachment';
        }
        if ((string) $request->server('JDY2_ACCEL', '') === '1') {
            return response('', 200, $headers + ['X-Accel-Redirect' => '/_jdy2_files/'.$disk.'/'.$path]);
        }
        $response = new BinaryFileResponse(Storage::disk($disk)->path($path), 200, $headers, $public);
        $response->headers->set('Cache-Control', $headers['Cache-Control']);

        return $response;
    }

    private function fail(int $status, string $message): Response
    {
        $html = '<!DOCTYPE html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$message
            .'</title><body style="font:16px/1.6 system-ui,sans-serif;padding:15vh 24px;text-align:center;color:#333"><p>'.$message.'</p></body></html>';

        return response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
