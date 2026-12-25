/**
 * 分文件补丁 · 微信接口连不上时给大白话提示（2026-12-25）
 *   backend/app/Http/Controllers/Api/V1/WeixinEngineController.php   9 处
 * 原因：方法声明只返回 Illuminate\Http\Response，里面却返回 response()->json()（JsonResponse），类型对不上，用户看到 500「Server Error」；
 * 上游连不上、超时也没有接住，同样是 500。callback、domainVerifyFile 是微信服务器来调的，没有人看提示，只放宽 callback 的类型。跑几遍结果一样。
 */
const CTRL = 'backend/app/Http/Controllers/Api/V1/WeixinEngineController.php';
const R = '\\Illuminate\\Http\\Response';
const RJ = `${R}|\\Illuminate\\Http\\JsonResponse`;
const DOWN = `        } catch (\\Illuminate\\Http\\Client\\ConnectionException $e) {
            report($e);

            return response()->json(['code' => 'WEIXIN_SERVICE_UNREACHABLE', 'message' => '微信服务暂时连不上，请稍后再试。'], 502);
        }
        if ($plain = \\App\\Support\\Jdy2\\PlainUpstreamError::of($response, 'WEIXIN_SERVICE_ERROR', '微信服务出了点问题，请稍后再试。')) {
            return $plain;
        }
`;
const u = (s) => [...s].map((c) => (c.charCodeAt(0) > 127 ? `\\u{${c.charCodeAt(0).toString(16)}}` : c)).join('');
const MATCH = `        $response = match ($method) {
            'GET' => $client->get($url),
            'DELETE' => $client->delete($url),
            'POST' => $client->asJson()->post($url, $request->all()),
            'PUT' => $client->asJson()->put($url, $request->all()),
            'PATCH' => $client->asJson()->patch($url, $request->all()),
            default => $client->send($method, $url),
        };
`;
const BIND = `        $response = Http::acceptJson()
            ->timeout((int) config('atomic.company_timeout', 15))
            ->asJson()
            ->post($url, $request->all());
`;
const indent = (s) => s.replace(/^(?=.)/gm, '    ');
const guard = (s) => `        try {\n${indent(s)}${DOWN}`;

const EDITS = [
  ...['proxy(Request $request, ?string $path = null)', 'memberBindConfirm(Request $request)', 'callback(Request $request)'].map((f) => [`${f}: ${R}\n`, `${f}: ${RJ}\n`, 1]),
  [MATCH, guard(MATCH), 1],
  [BIND, guard(BIND), 1],
  [`                'message' => "${u('微信接口仅在远程模式下可用')}",`, "                'message' => '微信功能现在用不了，请联系平台客服。',", 2],
  ...['/api/v1/weixin/callback', '/api/v1/weixin/member-bind/confirm', '/api/v1/weixin/domain-verify/file/{filename}'].map((p) => [`['message' => "${u('请使用公开接口')} ${p}"]`, `['message' => '这个地址不存在']`, 1]),
];

export default function weixinPlainErrors({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const [search, replacement, expect] of EDITS) patchReplaceAll({ file: path.join(newcube, CTRL), marker: replacement, search, replacement, expect });
}
