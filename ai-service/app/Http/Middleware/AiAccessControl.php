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
 *  - R1（2026-12-17）：按「管理员权限配置 → AI 应用权限」逐项判（AclService::resolve 的 apps）：
 *      tools/*        AI 小工具（使用面对所有成员开放）      insight/*      AI 问数（提问 / 生成报告）
 *      cube-build/*   手动+自动（AI 鼠标搭建）                platform-content/guide*  教程问答（平台企业）
 *      platform-content/*  AI 内容库（= 专家库维护）          quota          有任何一项 AI 功能
 *      其余           AI 生成系统：查看只能 GET；编辑能写；专家库写要「AI 专家库维护」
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
        $apps = $ctx['apps'];

        $request->attributes->set('ai_role', $role);
        $request->attributes->set('ai_apps', $apps);
        $request->attributes->set('ai_permission_level', $ctx['permission_level']);
        $request->attributes->set('ai_is_platform', $ctx['is_platform']);

        $isRead = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        /*
         * AI 小工具的「使用面」（填表的人点识别）对任何登录成员开放：填表的人通常不在授权名单里，
         * 他能不能写回由运行时按栏目权限核验。工具的「搭建面」（建 / 改 / 发布 / 测试 / AI 生成 / 工具中心）要「AI 小工具」权限。
         * ToolsController 只看 ai_role 判 canBuild：在 tools 路由上把 ai_role 换成「小工具」这一项的口径。
         */
        if (self::under($rel, 'tools')) {
            $request->attributes->set('ai_role', ($apps['tools'] ?? false) === true ? AclService::ROLE_EDITOR : AclService::ROLE_NONE);
            if ($this->toolsMemberOpen($rel, $isRead)) {
                return $next($request);
            }
            if (($apps['tools'] ?? false) !== true) {
                return $this->forbidden(\App\Extensions\Wording::of('当前账号没有「AI 小工具」权限，请联系企业超级管理员在「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」中开通。'));
            }

            return $next($request);
        }

        /*
         * 语音转文字（表单输入框的「语音输入」）：和小工具的使用面一样，用的人是填表的成员，不要求 AI 应用权限。
         * 能用多少由套餐的「语音转文字」额度管（Speech\SpeechService）。只放开这两条，speech 下以后加别的要单独判断。
         */
        if ($rel === 'speech/status' || $rel === 'speech/recognize') {
            return $next($request);
        }

        // 表单设计器「用一句话设置」：看的是能不能设计表单，不看 AI 应用权限（控制器里再核一次）
        if (self::under($rel, 'formula-assist')) {
            return app(\App\Acl\CompanyProbe::class)->canBuildSystems($companyId, $userId) ? $next($request) : $this->forbidden('只有能设计表单的人才能用这个功能。');
        }

        // 额度：有任何一项 AI 功能就能看（AI 问数、小工具中心等页面都要显示剩余点数）
        if (self::under($rel, 'quota')) {
            return $isRead && AclService::anyAi($apps) ? $next($request) : $this->forbidden(self::NO_AI);
        }

        // AI 问数：「提问」能开会话、发问；生成报告 / 重建语义卡会消耗配额或改派生数据，要「生成报告」
        if (self::under($rel, 'insight')) {
            $insight = (string) ($apps['insight'] ?? 'none');
            if ($insight === 'none') {
                return $this->forbidden('当前账号没有「AI 问数」权限，请联系企业超级管理员在「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」中开通。');
            }
            if (! $isRead && $this->insightNeedsWrite($rel) && $insight !== 'edit') {
                return $this->forbidden('当前账号只能提问，不能生成报告或刷新表单语义。');
            }

            return $next($request);
        }

        // 手动+自动（AI 鼠标搭建）
        if (self::under($rel, 'cube-build')) {
            if (($apps['cube_build'] ?? false) !== true) {
                $this->stopCubeRuns($rel, $acl, $companyId, $userId);

                return $this->forbidden('当前账号没有「手动+自动（AI 搭建）」权限，请联系企业超级管理员。');
            }

            return $next($request);
        }

        // 平台企业：教程问答 / 资料库 / AI 配置助手（平台企业的判断在 GuideGate 再做一次）
        if (self::under($rel, 'platform-content/guide')) {
            return ($apps['guide'] ?? false) === true ? $next($request) : $this->forbidden('当前账号没有「教程问答」权限。');
        }
        // 平台企业：AI 内容库（提示词 / 模式库 / 小工具模板 / 平台设置），和专家库同一项
        if (self::under($rel, 'platform-content')) {
            return ($apps['experts'] ?? false) === true ? $next($request) : $this->forbidden('只有平台的 AI 管理员可以管理 AI 内容库。');
        }

        // 以下都是「AI 生成系统」（AI 工作台、AI 系统设置、生成规则、专家库、附件与联网、模型状态……）
        if (! AclService::allows($role, 'read')) {
            return $this->forbidden(self::NO_STUDIO);
        }

        if ($rel === 'acl/grants') {
            // 旧名单读和改都只给企业超管（R1 复测 F6）；改只许收回（AclService::replace 只减不增），新增授权去管理员权限配置
            if ($ctx['permission_level'] !== 'super_admin') {
                return $this->forbidden('AI 权限已统一到「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」，请在那里设置。');
            }
        } elseif (self::under($rel, 'acl')) {
            if (! $isRead && ! AclService::allows($role, 'acl')) {
                return $this->forbidden('只有 AI 管理员可以修改权限名单。');
            }
        } elseif (self::under($rel, 'experts')) {
            if (! $isRead && ! AclService::allows($role, 'experts')) {
                return $this->forbidden('当前账号没有「AI 专家库维护」权限。');
            }
            if ($ctx['is_platform'] && $ctx['permission_level'] === 'super_admin') {
                $request->headers->set('X-Platform-Company', '1');
            }
        } elseif (! $isRead && ! AclService::allows($role, 'write')) {
            $this->stopCubeRuns($rel, $acl, $companyId, $userId);

            return $this->forbidden('当前账号只有「AI 生成系统」的查看权限，不能新建、修改或发布 AI 系统。');
        }

        return $next($request);
    }

    private const NO_AI = '当前账号没有 AI 应用权限，请联系企业超级管理员在「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」中开通。';

    private const NO_STUDIO = '当前账号没有「AI 生成系统」权限，请联系企业超级管理员在「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」中开通。';

    /** 工具使用面：读已发布工具、运行、估算、反馈、按绑定批量解析定义 */
    private function toolsMemberOpen(string $rel, bool $isRead): bool
    {
        if ($isRead) {
            // 列表 / 详情 / 自己的运行记录 / 批量任务；模板库、版本历史、外部 AI 授权状态属于搭建面（R1 复测 F6：consent 只在小工具中心用）
            return preg_match('#^tools(/\*)?$#', $rel) === 1
                || $rel === 'tools/*/runs'
                || $rel === 'tools/runs/*'
                || $rel === 'tools/batches/*';
        }

        // 外部 AI 授权（tools/consent）读写都要「AI 小工具」；改仍只归企业超管（控制器按 permission_level 判）
        return preg_match('#^tools/\*/(run|estimate|batch(/estimate)?)$#', $rel) === 1
            || $rel === 'tools/runs/*/feedback'
            || $rel === 'tools/batches/*/cancel'
            || $rel === 'tools/resolve';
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
