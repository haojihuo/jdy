<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 6 节）：公众号绑定向导的网关入口 → company-service /api/v1/weixin/*。
 *
 * 为什么不用上游 WeixinEngineController::proxy：
 *  - 它把请求转成 JSON，上传的域名校验文件会丢；
 *  - 它只等 15 秒。一次发布菜单最多要和微信来回 3 次，微信慢的时候会先超时成 500，用户以为失败，其实已经发出去了。
 * 企业号和操作人只来自登录令牌；公开的三个接口不带任何身份头，客户端自己写的 X-Company-Id 不会被转发。
 */
class Jdy2WeixinBindController extends Controller
{
    use ForwardsServiceAuthorization;

    /** 比向导最慢的一次操作长（等锁 5 秒 + 微信 5 次 × 5 秒），比前端的 40 秒短 */
    private const TIMEOUT = 35;

    public function manage(Request $request, string $path = ''): Response
    {
        $ctx = $this->authContext($request);
        if ($ctx['company_id'] <= 0 || $ctx['user_id'] <= 0) {
            return $this->fail('UNAUTHENTICATED', '登录状态失效了。', '请重新登录后再试。', 401);
        }
        $body = $request->except(['file', 'company_id']);
        $file = $path === 'domain-file' ? $request->file('file') : null;
        if ($file instanceof UploadedFile) {
            // 多读一个字节就够后面判断「超过 1KB」。非文本内容换成空，免得 JSON 编码出错；后面会按「内容不对」拒绝
            $content = $file->isValid() ? (string) file_get_contents($file->getRealPath(), false, null, 0, 1025) : '';
            $body = ['filename' => $file->getClientOriginalName(), 'content' => mb_check_encoding($content, 'UTF-8') ? $content : ''];
        }

        return $this->send($request->method(), '/weixin/bind'.($path === '' ? '' : '/'.$path), $body,
            array_merge($this->authorizationHeaders($request), $this->tenantContextHeaders($request)));
    }

    public function h5Entry(Request $request): Response
    {
        $cid = $request->query('cid');

        return $this->send('GET', '/weixin/h5-entry', ['cid' => is_string($cid) ? $cid : '']);
    }

    public function testEntry(Request $request): Response
    {
        $ticket = $request->query('ticket');

        return $this->send('GET', '/weixin/bind/test-entry', ['ticket' => is_string($ticket) ? $ticket : '']);
    }

    public function testConfirm(Request $request): Response
    {
        return $this->send('POST', '/weixin/bind/test-confirm', $request->only(['ticket', 'code']));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $path, array $data, array $headers = []): Response
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        try {
            $http = Http::withHeaders($headers)->acceptJson()->timeout(self::TIMEOUT);
            $r = strtoupper($method) === 'GET'
                ? $http->get($base.'/api/v1'.$path, $data)
                : $http->asJson()->send(strtoupper($method), $base.'/api/v1'.$path, ['json' => $data === [] ? (object) [] : $data]);
        } catch (Throwable $e) {
            // 不记异常原文：里面有完整网址，可能带着票据
            Log::warning('jdy2.weixin_bind.company_unavailable', ['error' => $e::class]);

            return $this->fail('SERVICE_UNAVAILABLE', '系统暂时没有响应。', '等一分钟，刷新页面看一下结果，再继续。已经完成的步骤都会保留。', 503);
        }

        return $this->passThrough($r);
    }

    private function passThrough(ClientResponse $r): Response
    {
        return response($r->body(), $r->status())
            ->header('Content-Type', $r->header('Content-Type') ?: 'application/json')
            ->header('Cache-Control', 'no-store');
    }

    private function fail(string $code, string $message, string $action, int $status): Response
    {
        return response((string) json_encode(compact('code', 'message', 'action'), JSON_UNESCAPED_UNICODE), $status)
            ->header('Content-Type', 'application/json');
    }
}
