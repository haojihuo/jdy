<?php

namespace App\Http\Middleware;

use App\Billing\QuotaClient;
use App\Billing\QuotaDenied;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业 AI 额度闸门（挂在 hs.admin 之后，只对会调模型的写操作生效；GET 一律放行）。
 * 规则在 ai-service（套餐额度 / 本月已用），这里只在动作开始前问一次：
 *   pm/start               → 起步余额 ≥ min_points.pm
 *   pm/prototype、revise   → 起步余额 ≥ min_points.proto
 *   pipeline/start         → 起步余额 ≥ min_points.pipeline（第 4 批）
 *   pm/answer|message|defaults|resume|plan、plans/{id}（手改回填）→ 只要还有余额
 *   uploads（图片转文字）、pm/report/select → 只要还有余额
 * 进行中的任务不中断（原则：不半途而废）。
 *
 * 匹配用的是命中路由的 URI 模板（如 v1/hardsys/systems/{id}/pm/start），不是原始请求路径：
 * 路由匹配按解码后的路径做，$request->path() 却是没解码的，/pm/st%61rt 能命中路由但对不上下面的正则（审计 Z-050，与 ai-service 同一类问题）。
 * 这里只是「动作开始前」的闸；模型出口 LlmGateway 还有一道兜底（见 QuotaClient::guardCall）。
 */
class QuotaGate
{
    /** @var list<array{0:string,1:string}> 路径正则 → min_points 键（'' = 只要有余额） */
    private const COSTLY = [
        ['#/pm/start$#', 'pm'],
        ['#/pm/prototype$#', 'proto'],
        ['#/prototypes/[^/]+/revise$#', 'proto'],
        ['#/pipeline/start$#', 'pipeline'],
        ['#/pipeline/[^/]+/(rerun|publish)$#', ''],
        ['#/pm/(answer|message|defaults|resume|plan)$#', ''],
        ['#/pm/report/select$#', ''],
        ['#/plans/[^/]+$#', ''],
        ['#/uploads$#', ''],
    ];

    public function __construct(private readonly QuotaClient $quota) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true) || ! $this->quota->enforced()) {
            return $next($request);
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $next($request);
        }
        // 优先用路由模板；拿不到路由（理论上不会）时退回解码后的路径
        $route = $request->route();
        $uri = is_object($route) && method_exists($route, 'uri') ? (string) $route->uri() : $request->decodedPath();
        $path = '/'.trim($uri, '/');
        foreach (self::COSTLY as [$pattern, $action]) {
            if (preg_match($pattern, $path) === 1) {
                try {
                    $this->quota->assertAvailable($companyId, $action);
                } catch (QuotaDenied $e) {
                    return response()->json($e->toResponse(), $e->status);
                }
                break;
            }
        }

        return $next($request);
    }
}
