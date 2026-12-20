<?php

namespace App\Http\Middleware;

use App\Modules\Core\Services\Features;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * feature:<key>（契约 §0.2）：开关关闭时**写接口** 403 FEATURE_DISABLED {feature}；GET / HEAD 照常放行（读接口不受开关影响，
 * 前端按 menu-context 隐藏入口）。要连读都拦的接口，在控制器里自己调 Features::assert。
 */
class RequireFeature
{
    public function __construct(private readonly Features $features) {}

    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            foreach ($keys as $k) {
                $this->features->assert($k);
            }
        }

        return $next($request);
    }
}
