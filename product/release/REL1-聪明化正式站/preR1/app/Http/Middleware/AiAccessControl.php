<?php

namespace App\Http\Middleware;

use App\Acl\AclService;
use App\Http\Support\RouteRel;
use Closure;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;
use Symfony\Component\HttpFoundation\Response;

/**
 * AI 工作台的访问控制（挂在 /api/v1/ai 整组路由上）。
 *
 *  - 内部回报接口（import-runs / sync-runs / demo-runs / demo-data/rows / internal/*）不归这里管：它们在路由里单独成组，
 *    挂 RequireInternalToken。万一有内部形状的路由被错放进本组，这里仍按「只认内部口令」兜底。
 *  - 所有判定都基于「命中的路由定义」（RouteRel），不看请求路径原文：原文未解码，%xx 编码能让前缀判断全部失效（审计 Z-023）。
 *  - /meta、/acl/me 任何登录成员可读。
 *  - 其余：none → 403；viewer 只能 GET；editor 不能改专家库和权限名单；admin 全部。
 *  - insight/*（AI 问数）：viewer 可以开会话与提问（POST），生成报告与刷新语义卡需要 editor 以上。
 *  - 内置专家（平台共享）的写入额外要求「平台公司 + 企业超管」，由这里盖 X-Platform-Company 头，客户端自带的一律丢弃。
 */
class AiAccessControl
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('atomic.acl_enabled', true)) {
            return $next($request);
        }

        // 客户端不许自带平台头
        $request->headers->remove('X-Platform-Company');

        $rel = RouteRel::of($request);
        if ($rel === null) {
            // 认不出命中了哪条路由就不放行（不能退回去猜请求路径）
            return ApiError::json('AI_FORBIDDEN', 'api.forbidden', 403);
        }
        $method = strtoupper($request->method());

        if (RouteRel::isInternal($rel)) {
            $expected = (string) config('atomic.internal_token');
            $given = (string) $request->headers->get('X-Ai-Internal-Token', '');
            if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
                return ApiError::json('AI_INTERNAL_ONLY', 'api.forbidden', 403);
            }

            return $next($request);
        }

        if ($rel === 'meta' || $rel === 'acl/me') {
            return $next($request);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return ApiError::json('MISSING_AUTH_CONTEXT', 'api.missing_company_id', 401);
        }

        /** @var AclService $acl */
        $acl = app(AclService::class);
        $ctx = $acl->resolve($companyId, $userId);
        $role = $ctx['role'];

        $request->attributes->set('ai_role', $role);
        $request->attributes->set('ai_permission_level', $ctx['permission_level']);
        $request->attributes->set('ai_is_platform', $ctx['is_platform']);

        /*
         * AI 小工具的「使用面」（填表的人点识别）对任何登录成员开放：填表的人通常不在 AI 工作台名单里，
         * 他能不能写回由运行时按栏目权限核验。工具的「搭建面」（建 / 改 / 发布 / 测试 / AI 生成）要 write。
         */
        if (self::under($rel, 'tools')) {
            $isRead = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
            if ($this->toolsMemberOpen($rel, $isRead)) {
                return $next($request);
            }
            if (! AclService::allows($role, 'write')) {
                return $this->forbidden('当前账号不能搭建或修改 AI 小工具，请联系企业管理员在「AI 系统设置 → 权限设置」中授权。');
            }

            return $next($request);
        }

        /*
         * 语音转文字（表单输入框的「语音输入」）：和小工具的使用面一样，用的人是填表的成员，不要求 AI 工作台权限。
         * 能用多少由套餐的「语音转文字」额度管（Speech\SpeechService）。只放开这两条，speech 下以后加别的要单独判断。
         */
        if ($rel === 'speech/status' || $rel === 'speech/recognize') {
            return $next($request);
        }

        if (! AclService::allows($role, 'read')) {
            $this->stopCubeRuns($rel, $acl, $companyId, $userId);

            return $this->forbidden('当前账号没有 AI 工作台权限，请联系企业管理员在「AI 系统设置 → 权限设置」中授权。');
        }

        $isRead = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        if (self::under($rel, 'acl')) {
            if (! $isRead && ! AclService::allows($role, 'acl')) {
                return $this->forbidden('只有 AI 管理员可以修改权限名单。');
            }
        } elseif (self::under($rel, 'experts')) {
            if (! $isRead && ! AclService::allows($role, 'experts')) {
                return $this->forbidden('只有 AI 管理员可以编辑专家库。');
            }
            if ($ctx['is_platform'] && $ctx['permission_level'] === 'super_admin') {
                $request->headers->set('X-Platform-Company', '1');
            }
        } elseif (self::under($rel, 'insight')) {
            // AI 问数：提问本身是「读」——viewer 也能开会话、发问；
            // 生成报告 / 重建语义卡会消耗配额或改派生数据，要 write。
            if (! $isRead && $this->insightNeedsWrite($rel) && ! AclService::allows($role, 'write')) {
                return $this->forbidden('当前账号只有查看权限，不能生成报告或刷新表单语义。');
            }
        } elseif (! $isRead && ! AclService::allows($role, 'write')) {
            $this->stopCubeRuns($rel, $acl, $companyId, $userId);

            return $this->forbidden('当前账号只有查看权限，不能新建、修改或发布 AI 系统。');
        }

        return $next($request);
    }

    /** 工具使用面：读已发布工具、运行、估算、反馈、按绑定批量解析定义 */
    private function toolsMemberOpen(string $rel, bool $isRead): bool
    {
        if ($isRead) {
            // 列表 / 详情 / 自己的运行记录 / 外部 AI 授权状态 / 批量任务；模板库与版本历史属于搭建面
            return preg_match('#^tools(/\*)?$#', $rel) === 1
                || $rel === 'tools/*/runs'
                || $rel === 'tools/runs/*'
                || $rel === 'tools/batches/*'
                || $rel === 'tools/consent';
        }

        // 外部 AI 授权的修改权归企业超管（控制器按 permission_level 判），不要求 AI 工作台 write
        return preg_match('#^tools/\*/(run|estimate|batch(/estimate)?)$#', $rel) === 1
            || $rel === 'tools/runs/*/feedback'
            || $rel === 'tools/batches/*/cancel'
            || $rel === 'tools/resolve'
            || $rel === 'tools/consent';
    }

    private function insightNeedsWrite(string $rel): bool
    {
        return preg_match('#^insight/reports(/|$)#', $rel) === 1
            || preg_match('#^insight/systems/\*/semantics#', $rel) === 1;
    }

    /** 按整段比较：tools 与 tools/…… 算，toolsxyz 不算 */
    private static function under(string $rel, string $head): bool
    {
        return $rel === $head || str_starts_with($rel, $head.'/');
    }

    /**
     * AI 鼠标搭建的请求因为没有编辑权限被拒：不管授权是怎么没的（名单页、库里删行、批量导入、离开企业），
     * 他在跑的搭建都停下置为结束，不然页面那边一直显示 running（DX 复测）。
     */
    private function stopCubeRuns(string $rel, AclService $acl, int $companyId, int $userId): void
    {
        if (self::under($rel, 'cube-build')) {
            $acl->stopCubeRunsOf($companyId, $userId);
        }
    }

    private function forbidden(string $message): Response
    {
        return response()->json(['code' => 'AI_FORBIDDEN', 'message' => $message], 403);
    }
}
