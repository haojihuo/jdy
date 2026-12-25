<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * AI 微服务透传（overlay 新增文件）：/api/v1/ai-generator/* → ai-service /api/v1/ai/*。
 *
 * 网关在这里只做三件事：鉴权（上游中间件）、把企业/用户上下文放进请求头、搬字节。
 * 发布/同步/权限/专家库全部在 ai-service 内完成；网关不持有任何 AI 业务逻辑。
 *
 * 只转发白名单请求头；客户端自带的 X-Platform-Company / X-Ai-Internal-Token 一律丢弃，
 * 这两个头分别是 ai-service 内部的「平台超管」标记与「内部回环」凭证。
 *
 * 审计修复（2026-12）：
 *  - Z-023：解码一次后仍带 %，或带 ..、反斜杠的路径直接 400。路由层只解码一次，二次编码的路径拼到下游 URL 上会被再解一次，
 *    ai-service 按路径做的内部口令 / 管理员 / 额度判定就对不上了；internal 段不允许从网关进。
 *  - Z-047：SSE 按用户限并发（缓存里占槽位，带心跳，进程异常退出后 1 分钟内自愈），单条流有最长时长。
 *  - Z-122：慢接口超时改成「方法 + 路径」白名单，不再是路径里含某个词就给 300 秒。
 *  - X-Gateway-Internal-Token 由 Jdy2GatewayGuardServiceProvider 的全局出站中间件统一加（Z-090），这里不重复写。
 */
class AiBridgeController extends Controller
{
    private const GENERATE_TIMEOUT = 300;

    private const DEFAULT_TIMEOUT = 60;

    /** SSE：上游尾随循环最长 25 分钟，这里给到 26 分钟让上游先收尾（可用 JDY2_GW_AI_SSE_MAX_SECONDS 调小） */
    private const STREAM_TIMEOUT = 26 * 60;

    /** SSE 槽位的心跳：槽位键 60 秒过期，流活着的时候每 20 秒续一次 */
    private const SLOT_TTL = 60;

    private const SLOT_REFRESH = 20;

    /**
     * 会同步调模型、确实可能跑几分钟的写接口（相对 /api/v1/ai 的路径，只对非 GET 生效）。
     * 新增慢接口要在这里登记；没登记的一律 60 秒。
     */
    private const SLOW_WRITE_PATTERNS = [
        '#^/sessions/[^/]+/(clarify|outline|fields|relations|artifacts|precheck|modify|chat|publish|sync|import|demo-data)(/[^/]+){0,2}$#',
        '#^/sessions/[^/]+/pipeline/(advance|start|autofix|fill-missing)$#',
        '#^/sessions/[^/]+/proposals/[^/]+/(answer|refine|accept|resolve)$#',
        '#^/sessions/[^/]+/(import-runs|sync-runs|demo-runs)(/[^/]+){0,2}$#',
        // AI 工作台的确认卡：一次最多动 50 条业务数据，逐条写，可能超过一分钟
        '#^/sessions/[^/]+/actions/[^/]+/confirm$#',
        '#^/experts/[^/]+/knowledge(/[^/]+(/compile)?)?$#',
        '#^/insight/sessions/[^/]+/chat$#',
        '#^/insight/systems/[^/]+/semantics/refresh$#',
        '#^/insight/reports(/[^/]+/regenerate)?$#',
        // 扩展中心的说话生成：建会话、说一句、试一次都可能同步等模型或证照识别
        '#^/tools/build-sessions(/[^/]+/(messages|trial))?$#',
        // 平台教程问答（product/guide）：非流式提问、重建资料库、改资料后重算检索数据
        // 平台 AI 配置助手：执行时要回调平台接口再回读核对
        '#^/platform-content/guide/(cards/[0-9]+/approve|config/changes/[0-9]+/approve|sessions/[0-9]+/attachments)$#',
        '#^/platform-content/guide/(sessions/[0-9]+/ask|rebuild|entries(/[0-9]+(/(status|pending|revisions/[0-9]+/restore))?)?)$#',
    ];

    /** 少数读接口也慢（导出报告要现场渲染 docx；导入预览要读一遍平台上的系统） */
    private const SLOW_READ_PATTERNS = [
        '#^/insight/reports/[^/]+/export$#',
        '#^/sessions/[^/]+/import$#',
    ];

    public function proxy(Request $request, ?string $path = null): Response|JsonResponse
    {
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        if ($this->pathRejected($request, $path)) {
            return response()->json(['code' => 'BAD_PATH', 'message' => '页面地址不对，请刷新后再试。'], 400);
        }
        $url = $this->upstream($request, $path);
        $method = strtoupper($request->method());

        $client = Http::withHeaders($this->headers($request))
            ->acceptJson()
            ->timeout($this->resolveTimeout($path, $method));

        try {
            $response = match ($method) {
                'GET' => $client->get($url),
                'DELETE' => $client->delete($url),
                'POST' => $client->asJson()->post($url, $request->all()),
                'PUT' => $client->asJson()->put($url, $request->all()),
                'PATCH' => $client->asJson()->patch($url, $request->all()),
                default => $client->send($method, $url),
            };
        } catch (ConnectionException $e) {
            return $this->noAnswer($e, $method, $path, 'AI 现在连不上，请稍后再试。');
        }

        $out = response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');

        // 文件下载（AI 报告导出 .docx）要把文件名带回去；报告指纹给 WebOffice 在线编辑判断源文件是否变化
        foreach (['Content-Disposition', 'X-Report-Fingerprint'] as $name) {
            $value = $response->header($name);
            if (is_string($value) && $value !== '') {
                $out->header($name, $value);
            }
        }

        return $out;
    }

    public function streamPipeline(Request $request, int $session): StreamedResponse|Response|JsonResponse
    {
        return $this->streamEvents($request, "/sessions/{$session}/pipeline/stream", 'POST');
    }

    public function streamTurnEvents(Request $request, int $session): StreamedResponse|Response|JsonResponse
    {
        return $this->streamEvents($request, "/sessions/{$session}/events/stream", 'GET');
    }

    /** AI 问数：带 JSON 请求体（question）的 SSE */
    public function streamInsightChat(Request $request, int $session): StreamedResponse|Response|JsonResponse
    {
        return $this->streamEvents($request, "/insight/sessions/{$session}/chat/stream", 'POST', $request->all());
    }

    /** 平台教程问答：带 JSON 请求体（question）的 SSE；平台管理员判定由 Jdy2PlatformRouteGuard（platform-content 前缀）与 ai-service 各做一次 */
    public function streamGuideAsk(Request $request, int $session): StreamedResponse|Response|JsonResponse
    {
        return $this->streamEvents($request, "/platform-content/guide/sessions/{$session}/ask/stream", 'POST', $request->only(['question', 'mode', 'attachment_ids']));
    }

    /**
     * @param  array<string, mixed>|null  $payload  POST 时的 JSON 请求体
     */
    private function streamEvents(Request $request, string $path, string $method, ?array $payload = null): StreamedResponse|Response|JsonResponse
    {
        $url = $this->upstream($request, $path);
        $maxSeconds = max(30, (int) config('jdy2_guard.ai_sse_max_seconds', self::STREAM_TIMEOUT));

        // 每条流同时占一个网关进程和一个 ai 进程；不限的话一个账号开几十个标签页就能把网关池占满
        $slot = $this->acquireStreamSlot((int) $request->attributes->get('user_id', 0));
        if ($slot === false) {
            return response()->json([
                'code' => 'AI_STREAM_LIMIT',
                'message' => '同时打开的 AI 页面太多，请关掉其他标签页再试。',
            ], 429)->header('Retry-After', '10');
        }

        $started = microtime(true);
        try {
            $client = Http::withHeaders($this->headers($request) + ['Accept-Encoding' => 'identity'])
                ->withOptions(['stream' => true, 'decode_content' => false])
                ->timeout($maxSeconds);

            $upstream = $method === 'GET'
                ? $client->get($url)
                : ($payload === null ? $client->post($url) : $client->asJson()->post($url, $payload));
        } catch (ConnectionException|RequestException $e) { // 流式请求等不到回话时，抛的是后一种
            $this->releaseStreamSlot($slot);

            return $this->noAnswer($e, $method, $path, 'AI 现在连不上，这次没有开始，请稍后再试。', microtime(true) - $started);
        }

        if ($upstream->failed()) {
            $this->releaseStreamSlot($slot);

            return response($upstream->body(), $upstream->status())
                ->header('Content-Type', $upstream->header('Content-Type') ?: 'application/json');
        }

        $body = $upstream->toPsrResponse()->getBody();

        ignore_user_abort(false);
        @set_time_limit(0);

        $response = new StreamedResponse(function () use ($body, $slot, $maxSeconds): void {
            $deadline = time() + $maxSeconds;
            $nextRefresh = time() + self::SLOT_REFRESH;
            try {
                if ($body->getMetadata('stream_type') === null) {
                    while (! $body->eof() && time() < $deadline) {
                        $chunk = $body->read(512);
                        if ($chunk !== '') {
                            echo $chunk;
                            @ob_flush();
                            flush();
                        }
                        if (time() >= $nextRefresh) {
                            $this->refreshStreamSlot($slot);
                            $nextRefresh = time() + self::SLOT_REFRESH;
                        }
                    }

                    return;
                }

                $resource = $body->detach();
                if (! is_resource($resource)) {
                    return;
                }

                stream_set_blocking($resource, false);

                // 到点由网关收尾（不再往下读），前端按事件游标重连即可接上
                while (! feof($resource) && time() < $deadline) {
                    if (connection_aborted() !== 0) {
                        break;
                    }
                    if (time() >= $nextRefresh) {
                        $this->refreshStreamSlot($slot);
                        $nextRefresh = time() + self::SLOT_REFRESH;
                    }

                    $chunk = @fread($resource, 16384);
                    if (! is_string($chunk) || $chunk === '') {
                        usleep(80_000);

                        continue;
                    }

                    echo $chunk;
                    @ob_flush();
                    flush();
                }

                @fclose($resource);
            } finally {
                $this->releaseStreamSlot($slot);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /**
     * 没等到 ai-service 的回话。
     * 根本没连上，或者只是读：回 502，页面自动再试没有副作用。
     * 写入类已经发出去、只是没等到结果（分不清时也算）：那边可能已经办成，回 500。
     * 电脑端 cube-ai/ui/transport.ts 见到 502/503/504 会自动重发，这里不能让它重发。
     * 说话生成（/tools/build-sessions）例外，回 504 不带代号：那个页面不会自动重发，
     * 而是先去看会话有没有往前走；用户点再试时带同一个编号，不会做两遍。
     */
    private function noAnswer(\Throwable $e, string $method, string $path, string $down, float $waited = 0): JsonResponse
    {
        if (in_array($method, ['GET', 'HEAD'], true) || $this->neverSent($e, $waited)) {
            return response()->json(['code' => 'AI_SERVICE_UNREACHABLE', 'message' => $down], 502);
        }
        $message = '等了很久没有收到结果，不确定办成没有。请先刷新看一下，再决定要不要重做。';

        return preg_match('#^/tools/build-sessions(/|$)#', $path) === 1
            ? response()->json(['message' => $message], 504)
            : response()->json(['code' => 'AI_SERVICE_TIMEOUT', 'message' => $message], 500);
    }

    /**
     * 域名解析不了（6）、端口连不上（7）才算没发出去。
     * 流式请求不走 curl，没有错误号，而且连不上和等超时的原话一模一样（都是 Connection refused），原话不能信：
     * 一秒内就失败、现在去连那个端口也确实连不上，才算没发出去；别的都当作可能发出去了。
     */
    private function neverSent(\Throwable $e, float $waited): bool
    {
        $from = $e instanceof ConnectionException ? $e->getPrevious() : $e;
        $errno = $from instanceof ConnectException ? ($from->getHandlerContext()['errno'] ?? null) : null;
        if ($errno !== null) {
            return in_array((int) $errno, [6, 7], true);
        }
        if (! $from instanceof ConnectException || $waited >= 1) {
            return false;
        }
        $at = parse_url((string) config('atomic.ai_url'));
        $port = $at['port'] ?? (($at['scheme'] ?? '') === 'https' ? 443 : 80);
        $try = @fsockopen((string) ($at['host'] ?? ''), (int) $port, $no, $why, 0.5);
        if (is_resource($try)) {
            fclose($try);

            return false;
        }

        return true;
    }

    private function upstream(Request $request, string $path): string
    {
        $url = rtrim((string) config('atomic.ai_url'), '/').'/api/v1/ai'.$path;
        $qs = $request->getQueryString();

        return is_string($qs) && $qs !== '' ? $url.'?'.$qs : $url;
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $headers = ['Accept' => 'application/json'];

        $authorization = $request->header('Authorization', '');
        if ($authorization !== '' && str_starts_with($authorization, 'Bearer ')) {
            $headers['Authorization'] = $authorization;
        }

        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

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

        $systemId = (int) $request->headers->get('X-System-Id', 0);
        if ($systemId > 0) {
            $headers['X-System-Id'] = (string) $systemId;
        }

        // 平台 AI 配置助手（product/34）：同意和审核要本人二次验证。只转网关自己验过的（OpsStepUp：签名、时效、本人），浏览器带的同名头不透传
        $staffId = (int) $request->attributes->get('jdy2_ops_verified', 0);
        if ($staffId > 0 && preg_match('#/platform-content/guide/(cards|config)/#', '/'.$request->path()) === 1) {
            $headers['X-Ops-Verified'] = (string) $staffId;
            $headers['X-Ops-Verify-Token'] = trim((string) $request->headers->get((string) config('jdy2_ops.verify_header', 'X-Ops-Verify-Token'), ''));
        }

        return $headers;
    }

    private function resolveTimeout(string $path, string $method): int
    {
        $default = (int) config('jdy2_guard.ai_default_timeout', self::DEFAULT_TIMEOUT);
        $slow = (int) config('jdy2_guard.ai_slow_timeout', self::GENERATE_TIMEOUT);

        $patterns = in_array($method, ['GET', 'HEAD', 'DELETE'], true) ? self::SLOW_READ_PATTERNS : self::SLOW_WRITE_PATTERNS;
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return max($default, $slow);
            }
        }

        return $default;
    }

    /**
     * 路径是否要直接拒绝：解码一次之后还有 %（二次编码或刻意构造，拼到下游 URL 上会被再解一次）、
     * 目录回溯、反斜杠，或者想走 ai-service 的 internal 路由（那是服务间用的，凭内部口令，不经网关）。
     */
    private function pathRejected(Request $request, string $path): bool
    {
        // $path 是路由层解码一次之后的值：正常的中文段（表单 key 等）到这里已经没有 % 了，还带 % 的只能是二次编码
        if (str_contains($path, '%')) {
            return true;
        }
        // ? 和 # 解码后出现在路径里，拼 URL 时会把后半截变成查询串 / 片段
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0") || str_contains($path, '?') || str_contains($path, '#')) {
            return true;
        }
        foreach (explode('/', strtolower($path)) as $segment) {
            if ($segment === 'internal') {
                return true;
            }
        }

        return false;
    }

    /**
     * 给这条流占一个槽位。返回槽位的缓存键；null = 不限 / 缓存不可用（放行）；false = 已到上限。
     */
    private function acquireStreamSlot(int $userId): string|false|null
    {
        $max = (int) config('jdy2_guard.ai_sse_max_per_user', 4);
        if ($max <= 0 || $userId <= 0) {
            return null;
        }
        try {
            for ($i = 0; $i < $max; $i++) {
                $key = 'jdy2:ai_sse:'.$userId.':'.$i;
                if (Cache::add($key, time(), self::SLOT_TTL)) {
                    return $key;
                }
            }
        } catch (\Throwable $e) {
            // 限并发是保护措施，缓存坏了不能让 AI 整体不可用
            Log::warning('ai_bridge.stream_slot_unavailable', ['error' => $e->getMessage()]);

            return null;
        }
        Log::warning('ai_bridge.stream_limit_reached', ['user_id' => $userId, 'max' => $max]);

        return false;
    }

    private function refreshStreamSlot(string|false|null $slot): void
    {
        if (! is_string($slot)) {
            return;
        }
        try {
            Cache::put($slot, time(), self::SLOT_TTL);
        } catch (\Throwable) {
        }
    }

    private function releaseStreamSlot(string|false|null $slot): void
    {
        if (! is_string($slot)) {
            return;
        }
        try {
            Cache::forget($slot);
        } catch (\Throwable) {
        }
    }
}
