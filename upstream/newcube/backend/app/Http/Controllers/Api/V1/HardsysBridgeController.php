<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * 写死系统控制面透传（overlay 新增文件）：/api/v1/hardsys/* → hardsys console /api/v1/hardsys/*。
 *
 * 网关只做：鉴权（上游中间件）、把企业 / 用户上下文放进请求头、带上桥接口令、搬字节。
 * 谁能新建 / 部署、谁能看哪个系统，全在控制面里判定（企业超管 / 管理员 + 可见性规则）。
 */
class HardsysBridgeController extends Controller
{
    private const DEFAULT_TIMEOUT = 30;

    /** 只限「连上」这一步（框架默认 10 秒）；连上以后要跑多久还是看下面各自的时限 */
    private const CONNECT_TIMEOUT = 2;

    /** 部署要等沙箱 healthz；读图也要跑一次大模型 —— 最长 2 分钟多一点 */
    private const DEPLOY_TIMEOUT = 150;

    /** PUT 计划书 Markdown → AI 回填 JSON + 报冲突：真实篇幅实测 2~5 分钟；控制面 php-fpm / nginx 上限 600 s，这里略小一点 */
    private const PLAN_SYNC_TIMEOUT = 570;

    private function timeoutFor(string $path, string $method): int
    {
        if ($method === 'PUT' && preg_match('#/plans/\d+$#', $path)) {
            return self::PLAN_SYNC_TIMEOUT;
        }
        if (str_ends_with($path, '/deploy') || str_ends_with($path, '/undeploy')
            || str_ends_with($path, '/uploads')                   // POST 图片 → 多模态读图
            || str_ends_with($path, '/pm/prototype') || str_contains($path, '/prototypes/')) {   // 第 3 批：原型（投递 / 截图 png / 入场码）
            return self::DEPLOY_TIMEOUT;
        }

        return self::DEFAULT_TIMEOUT;
    }

    /** 返回类型是 Symfony Response：正常透传回 Response，控制面不可达时回 JsonResponse（两者都是它的子类） */
    public function proxy(Request $request, ?string $path = null): SymfonyResponse
    {
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = rtrim((string) config('atomic.hardsys_url'), '/').'/api/v1/hardsys'.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $method = strtoupper($request->method());
        // 没装写死系统的环境（正式多机，HS_MENU_INJECT=false）：页面每次打开仍会来问菜单，直接回空清单，不去连一个不存在的服务
        if ($method === 'GET' && $path === '/menu' && ! (bool) config('atomic.hardsys_menu_inject', true)) {
            return response()->json(['items' => [], 'can_manage' => false]);
        }

        $client = Http::withHeaders($this->headers($request))
            ->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout($this->timeoutFor($path, $method));

        try {
            $response = match ($method) {
                'GET' => $client->get($url),
                'DELETE' => $client->delete($url),
                'POST' => $client->asJson()->post($url, $request->all()),
                'PUT' => $client->asJson()->put($url, $request->all()),
                'PATCH' => $client->asJson()->patch($url, $request->all()),
                default => $client->send($method, $url),
            };
        } catch (ConnectionException) {
            return response()->json(['code' => 'HS_CONSOLE_UNREACHABLE', 'message' => '写死系统控制面不可达。'], 502);
        }

        // 二进制（原型截图 png）与 JSON 一样原样搬字节；Content-Type / Cache-Control 跟着上游走
        $out = response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');
        if ($response->header('Cache-Control') !== '') {
            $out->header('Cache-Control', $response->header('Cache-Control'));
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function contextHeaders(Request $request): array
    {
        $headers = ['Accept' => 'application/json'];
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId > 0) {
            $headers['X-Company-Id'] = (string) $companyId;
        }
        if ($userId > 0) {
            $headers['X-User-Id'] = (string) $userId;
        }
        $username = $request->attributes->get('username');
        if (is_string($username) && $username !== '') {
            $headers['X-User-Name'] = rawurlencode($username);
        }
        $token = (string) config('atomic.hardsys_bridge_token');
        if ($token !== '') {
            $headers['X-HS-Bridge-Token'] = $token;
        }

        return $headers;
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $headers = self::contextHeaders($request);
        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

        return $headers;
    }
}
