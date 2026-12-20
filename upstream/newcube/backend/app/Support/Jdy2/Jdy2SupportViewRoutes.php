<?php

namespace App\Support\Jdy2;

/**
 * Y3 只读代查看：只读 token 能调哪些网关接口。**默认拒绝**，判定顺序：
 *   1. 路径里有 ..、%（二次编码）、反斜杠、任何一段是 internal → 400 / 403
 *   2. 方法不是 GET（含 HEAD / OPTIONS / 以 POST 实现的查询） → 403 SUPPORT_READ_ONLY（只读：所有写接口、改密码、发起审批……都在这里挡掉）
 *   3. 导出 / 下载 / 附件原件（路径段 export、download、raw、original、attachment…） → 403 SUPPORT_EXPORT_FORBIDDEN
 *   4. 平台接口（platform/*、ops/*、log/*、tenant/*、internal/*） → 403 SUPPORT_PLATFORM_FORBIDDEN
 *   5. 白名单：企业控台「看」所需的只读接口（菜单、订阅状态、系统 / 栏目 / 发布配置 / 仪表盘定义、表单定义与数据、流程定义与实例、组织、打印模板定义）
 *      —— 都是网关按登录态重写 X-Company-Id / X-User-Id 的转发接口，不把 Authorization 透传给下游；
 *      密钥类配置（公众号 / 小程序 / 数据工厂连接 / AI 模型 / 支付）一律不在白名单；附件（oss/*）整体不在白名单。
 *   其余 → 403 SUPPORT_ROUTE_FORBIDDEN。
 * auth/me、support-view/session、support-view/exit、auth/logout 由 Jdy2SupportViewGuard 自己回答，不走这里。
 */
final class Jdy2SupportViewRoutes
{
    public const READ_ONLY = 'SUPPORT_READ_ONLY';

    public const EXPORT_FORBIDDEN = 'SUPPORT_EXPORT_FORBIDDEN';

    public const PLATFORM_FORBIDDEN = 'SUPPORT_PLATFORM_FORBIDDEN';

    public const ROUTE_FORBIDDEN = 'SUPPORT_ROUTE_FORBIDDEN';

    /** GET 白名单（相对 api/v1/，整段匹配） */
    public const ALLOW = [
        '#^users/menu$#',
        '#^companies/me/subscription$#',
        '#^form-designer/maintain-access$#',
        '#^system-apps(/(accessible|designable))?$#',
        '#^system-apps/\d+$#',
        '#^system-apps/\d+/columns(/(tree|visible-tree))?$#',
        '#^system-apps/\d+/columns/\d+/publish(/effective-access)?$#',
        '#^system-apps/\d+/columns/\d+/dashboard/(definition|published)$#',
        '#^system-apps/\d+/columns/\d+/aggregate/definition$#',
        '#^forms/designer/definitions$#',
        '#^forms/designer/data-sources(/display-fields)?$#',
        '#^forms/instances(/(detail|subform-lines))?$#',
        '#^approval-flows(/(current|\d+))?$#',
        '#^approval-runtime/instances/(mine|by-forms|\d+)$#',
        '#^approval-runtime/tasks/mine(/count)?$#',
        '#^org(/[a-z0-9][a-z0-9_-]{0,63}){0,4}$#',
        '#^print-templates(/\d+)?$#',
        '#^print-template-presets$#',
    ];

    private const PLATFORM_PREFIXES = ['platform', 'ops', 'log', 'logs', 'tenant', 'internal', 'billing/admin', 'partner/admin', 'market/admin'];

    /** @return array{allow: bool, status?: int, code?: string, message?: string} */
    public static function decide(string $method, string $path): array
    {
        $lower = strtolower($path);
        if (str_contains($path, '..') || str_contains($path, '%') || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return self::deny(400, 'BAD_PATH', '请求路径不合法');
        }
        foreach (explode('/', $lower) as $seg) {
            if ($seg === 'internal') {
                return self::deny(403, self::PLATFORM_FORBIDDEN, '代查看不能访问内部接口');
            }
        }
        if ($method !== 'GET') {
            return self::deny(403, self::READ_ONLY, '代查看是只读的，不能新增、修改、删除或提交任何数据');
        }
        if (preg_match('#(^|[/_\-.])(export|exports|export-batch|batch-export|download|downloads|batch-download|raw|original|attachment|attachments|import-template)([/_\-.]|$)#', $lower) === 1) {
            return self::deny(403, self::EXPORT_FORBIDDEN, '代查看不能导出数据或下载附件原件');
        }
        if (GatewayIdentity::pathIn($lower, self::PLATFORM_PREFIXES)) {
            return self::deny(403, self::PLATFORM_FORBIDDEN, '代查看不能访问平台接口');
        }
        foreach (self::ALLOW as $re) {
            if (preg_match($re, $lower) === 1) {
                return ['allow' => true];
            }
        }

        return self::deny(403, self::ROUTE_FORBIDDEN, '该功能不在代查看范围内');
    }

    /** @return array{allow: false, status: int, code: string, message: string} */
    private static function deny(int $status, string $code, string $message): array
    {
        return ['allow' => false, 'status' => $status, 'code' => $code, 'message' => $message];
    }
}
