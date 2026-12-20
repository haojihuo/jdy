<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2FileAccess;
use App\Support\Jdy2\Jdy2FileLink;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 附件地址进出网关（S06-1 / S06-10，overlay 新增文件，由 Jdy2FileAccessServiceProvider 放在 api 组最外层）。
 *
 *   出：成功响应里的附件地址换成几小时有效的签名地址，并记下「这个人看到过哪些文件」（Jdy2FileAccess）。
 *       放在最外层，是为了在所有脱敏、去隐藏字段、审批过滤之后才签：被去掉的字段里的地址不会被签出来。
 *   进：保存的内容里带着签名的地址还原成干净地址再往下传，库里永远不存会过期的地址。
 */
class Jdy2FileLinkFilter
{
    public const ATTR_REFS = 'jdy2_file_refs';

    /** 这些接口的服务端要按地址去取文件，签名得留着；它们也不把地址存成业务数据 */
    private const KEEP_SIGNATURE = '#^(print-templates/\d+/export(-batch)?|weboffice|ai-generator|ai-insight|ai-tools)(/|$)#';

    /** 打印导出的内容是客户端传什么就渲染什么，不能替它签，否则等于随便写个地址就能换到签名；临时地址自己定有效期，不改 */
    private const NO_SIGN = '#^(print-templates/\d+/export(-batch)?|oss/files/\d+/temporary-url)$#';

    public function handle(Request $request, Closure $next): Response
    {
        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $next($request);
        }
        if (in_array($request->getRealMethod(), ['POST', 'PUT', 'PATCH'], true) && preg_match(self::KEEP_SIGNATURE, $path) !== 1) {
            $this->stripRequest($request);
        }

        $response = $next($request);

        if (! $response->isSuccessful() || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse
            || preg_match(self::NO_SIGN, $path) === 1 || $request->attributes->get(Jdy2SupportViewGuard::ATTR) !== null) {
            return $response;
        }
        $type = strtolower((string) $response->headers->get('Content-Type', ''));
        $json = str_contains($type, 'json');
        if ($type !== '' && ! $json && ! str_starts_with($type, 'text/html')) {
            return $response;
        }
        $content = $response->getContent();
        if (! is_string($content) || $content === '') {
            return $response;
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);

        $seen = [];
        $signed = Jdy2FileLink::signText($content, $seen);
        if ($signed !== $content) {
            $response->setContent($signed);
            $response->headers->remove('Content-Length');
            $response->headers->remove('ETag');
        }
        if ($seen !== [] && $userId > 0) {
            Jdy2FileAccess::rememberPaths($companyId, $userId, $seen);
        }
        // 编号只从「读」的响应里记：写接口会把提交的内容原样带回来
        $family = $json && $request->isMethod('GET') && $userId > 0 ? Jdy2FileAccess::family($path) : [];
        if ($family !== []) {
            Jdy2FileAccess::rememberIds($companyId, $userId, Jdy2FileAccess::ids(json_decode($content, true)), $family);
        }

        return $response;
    }

    private function stripRequest(Request $request): void
    {
        $found = [];
        $isJson = $request->isJson();
        if ($isJson) {
            $raw = (string) $request->getContent();
            if (! Jdy2FileLink::mentions($raw)) {
                return;
            }
            $clean = Jdy2FileLink::stripText($raw, $found);
            if ($clean !== $raw) {
                (function (string $c): void {
                    $this->content = $c;
                })->call($request, $clean);
            }
        }
        $bag = $isJson ? $request->json() : $request->request;
        $all = $bag->all();
        $changed = false;
        array_walk_recursive($all, static function (&$v) use (&$found, &$changed): void {
            if (is_string($v) && Jdy2FileLink::mentions($v)) {
                $c = Jdy2FileLink::stripText($v, $found);
                $changed = $changed || $c !== $v;
                $v = $c;
            }
        });
        if ($changed) {
            $bag->replace($all);
            if ($isJson && $request->request !== $bag) {
                $request->request->replace($all);
            }
        }
        if ($found !== []) {
            $request->attributes->set(self::ATTR_REFS, $found);
        }
    }
}
