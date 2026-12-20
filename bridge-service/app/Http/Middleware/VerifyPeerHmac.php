<?php

namespace App\Http\Middleware;

use App\Bridge\BridgeException;
use App\Bridge\PeerHmac;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * /bridge/v1/*：普惠智巡 → 津点云 的 HMAC-SHA256 请求签名校验。失败 401（对方会标 DEAD，不重试）。
 */
class VerifyPeerHmac
{
    public function __construct(private readonly PeerHmac $hmac) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $ctx = $this->hmac->verify($request);
        } catch (BridgeException $e) {
            Log::warning('bridge.hmac_rejected', [
                'code' => $e->errorCode,
                'path' => $this->hmac->publicPath($request),
                'ip' => $request->ip(),
            ]);

            return response()->json($e->toArray(), $e->status);
        }
        $request->attributes->set('peer_system', $ctx['system']);

        return $next($request);
    }
}
