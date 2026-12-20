<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（契约 product/37 · 6.8）：AI 鼠标点出来的写请求，只放行四件事，而且每次都要短时凭证。
 *
 *   建栏目、栏目改名、保存表单定义、保存审批流草稿。发布、启用、删除、改权限等一律 403，不管凭证对不对。
 *
 * 认 AI 的办法：引擎执行步骤期间发的请求带 X-Jdy2-Cube-Actor；带了凭证头也算。没有这两个头的是人，原样放行，什么都不查。
 * 标记是前端自己报的，所以它只会让限制变严，不会带来任何多出来的权限：登录、搭建权限、可搭建范围照旧由原来的守卫检查。
 *
 * 挂在各路由自己的中间件之后（Jdy2CubeServiceProvider），进来时已经过了登录。
 */
class Jdy2CubeActorGuard
{
    public const ACTOR = 'X-Jdy2-Cube-Actor';

    public const TICKET = 'X-Jdy2-Cube-Ticket';

    /** 核对通过才写，审计（Jdy2AuditTap）只认它 */
    public const ATTR = 'jdy2_cube';

    /** [方法, 路径正则, 回报哪些编号, 送去核对的请求体字段] */
    private const ALLOWED = [
        ['POST', '#^system-apps/\d+/columns$#', 'column', ['node_type', 'name', 'parent_id']],
        ['PUT', '#^system-apps/\d+/columns/\d+/name$#', 'rename', ['name']],
        ['POST', '#^forms/designer/definitions$#', 'definition', ['system_id', 'column_id', 'base_definition_id']],
        ['POST', '#^approval-flows$#', 'flow', ['system_id', 'column_id', 'id']],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // S11-4：网关这边的开关关着，AI 搭建的接口整组不可用（ai-service 那边关着时它自己回 404）。任一边关掉就全关
        if (! (bool) config('jdy2_cube.enabled', false) && preg_match('#^ai-generator/+cube-build(/|$)#i', (string) GatewayIdentity::apiPath($request)) === 1) {
            return preg_match('#^ai-generator/+cube-build/+status/*$#i', (string) GatewayIdentity::apiPath($request)) === 1 && $request->isMethod('GET')
                ? response()->json(['data' => ['enabled' => false, 'can_use' => false, 'reason' => 'AI 搭建还没有开放。']])
                : self::deny('CUBE_DISABLED', 'AI 搭建还没有开放。', 404);
        }
        $ticket = trim((string) $request->headers->get(self::TICKET, ''));
        if ($ticket === '' && trim((string) $request->headers->get(self::ACTOR, '')) === '') {
            return $next($request);
        }
        // getRealMethod：不认 _method 改写，免得把 DELETE 伪装成别的
        $method = strtoupper($request->getRealMethod());
        $path = GatewayIdentity::apiPath($request);
        if (($request->isMethodSafe() && in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) || $path === null) {
            return $next($request);
        }
        foreach ((array) config('jdy2_cube.read_like', []) as $pattern) {
            if (fnmatch((string) $pattern, $path)) {
                return $next($request);
            }
        }

        $rule = null;
        foreach (self::ALLOWED as $r) {
            if ($r[0] === $method && $method === strtoupper($request->getMethod()) && preg_match($r[1], $path) === 1) {
                $rule = $r;
            }
        }
        if ($rule === null || ! (bool) config('jdy2_cube.enabled', false)) {
            $this->log($request, $path, 'CUBE_WRITE_FORBIDDEN');

            return self::deny('CUBE_WRITE_FORBIDDEN', 'AI 不能做这个操作。发布、启用、删除和改权限都要您自己点。');
        }
        if (is_array($request->attributes->get(Jdy2DelegationGuard::ATTR)) || is_array($request->attributes->get(Jdy2SupportViewGuard::ATTR))) {
            return self::deny('CUBE_DELEGATE_FORBIDDEN', '代客户操作时不能使用 AI 搭建。');
        }
        if ($ticket === '' || strlen($ticket) > 120) {
            $this->log($request, $path, 'CUBE_TICKET_REQUIRED');

            return self::deny('CUBE_TICKET_REQUIRED', 'AI 这一步没有保存许可，没有保存。');
        }

        $who = ['ticket' => $ticket, 'company_id' => GatewayIdentity::companyId($request), 'user_id' => GatewayIdentity::userId($request), 'request_id' => (string) $request->attributes->get(Jdy2AuditTap::ATTR_REQUEST_ID, '')];
        try {
            $r = $this->client()->post($this->url('consume'), $who + ['method' => $method, 'path' => $path, 'body' => $request->only($rule[3])]);
        } catch (Throwable) {
            $r = null;
        }
        $grant = $r?->json('data');
        if ($r === null || ! $r->successful() || ! is_array($grant)) {
            $code = (string) $r?->json('code');
            $this->log($request, $path, $code !== '' ? $code : 'CUBE_CHECK_FAILED');
            // 只原样转 AI 搭建自己的错误；别的（口令不对、服务挂了）对用户都是「暂时核对不了」
            if ($r !== null && str_starts_with($code, 'CUBE_') && $r->status() >= 400) {
                return $code === 'CUBE_DISABLED' ? self::deny('CUBE_WRITE_FORBIDDEN', 'AI 搭建还没有开放。') : response()->json(['code' => $code, 'message' => (string) $r->json('message')], $r->status());
            }

            return self::deny('CUBE_CHECK_FAILED', '暂时核对不了 AI 的保存许可，没有保存，请稍后再试。', 503);
        }

        // 防重复编号只认后台给的，前端带的丢掉
        if ($rule[2] === 'column') {
            $request->merge(['client_node_id' => (string) ($grant['inject']['client_node_id'] ?? '') ?: null]);
        }
        $request->attributes->set(self::ATTR, ['step_id' => (string) ($grant['step_id'] ?? ''), 'run_id' => (int) ($grant['run_id'] ?? 0)]);

        $response = $next($request);

        try {
            $this->client()->post($this->url('report'), $who + ['op' => (int) ($grant['op'] ?? 0), 'status' => $response->getStatusCode(), 'ids' => self::ids($rule[2], $path, $response)]);
        } catch (Throwable $e) {
            // 报不回去不影响这次保存：AI 那边会「先查再定」
            Log::warning('jdy2.cube.report_failed', ['step_id' => $grant['step_id'] ?? null, 'error' => (new \ReflectionClass($e))->getShortName()]);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private static function ids(string $op, string $path, Response $response): array
    {
        $b = json_decode((string) $response->getContent(), true);
        $b = is_array($b['data'] ?? null) ? $b['data'] : (is_array($b) ? $b : []);
        $id = is_numeric($b['id'] ?? null) ? (int) $b['id'] : null;

        return array_filter(match ($op) {
            'column' => ['column_id' => $id, 'name' => $b['name'] ?? null],
            'rename' => ['column_id' => (int) explode('/', $path)[3], 'name' => $b['name'] ?? null],
            'definition' => ['definition_id' => $id],
            default => ['flow_id' => $id, 'flow_updated_at' => $b['updated_at'] ?? null],
        }, static fn ($v) => $v !== null);
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout((int) config('jdy2_cube.timeout', 10))->acceptJson()->asJson()->withHeaders(['X-Ai-Internal-Token' => (string) config('atomic.ai_internal_token', '')]);
    }

    private function url(string $what): string
    {
        return rtrim((string) config('atomic.ai_url'), '/').'/api/v1/ai/internal/cube/tickets/'.$what;
    }

    private function log(Request $request, string $path, string $code): void
    {
        Log::warning('jdy2.cube.denied', ['company_id' => GatewayIdentity::companyId($request), 'user_id' => GatewayIdentity::userId($request), 'path' => mb_substr($path, 0, 200), 'code' => $code]);
    }

    private static function deny(string $code, string $message, int $status = 403): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
