<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：委托 token 能调哪些网关接口。**默认拒绝**：不在白名单里的一律 403。
 *
 * 判定顺序（P5 §5.1、§7）：
 *   1. 导出 / 下载类（路径段里有 export、download）→ 403 DELEGATION_EXPORT_FORBIDDEN（单次导出申请不在网关做）
 *   2. 永不可委托黑名单（组织写、管理员权限、员工菜单授权、费用中心、合作伙伴自己的接口、企业认证、企业设置、
 *      成员账号、删除系统、审批发起……）→ 403 DELEGATION_ROUTE_FORBIDDEN
 *   3. 按模式的白名单：production（数据维护，直接作用于客户生产）只放数据维护需要的读接口 + 范围内的表单数据接口；
 *      sandbox（搭建，目标是沙箱企业）放搭建接口，但 reference_only（只读克隆的外部系统）不可写。
 *
 * 返回的 decision：
 *   allow  直接放行（可能带 system 让调用方再核范围、带 filter 让调用方过滤响应）
 *   forms  表单实例接口，调用方按「真实栏目 × 操作」再核
 *   deny   拒绝（带 code、message）
 */
final class Jdy2DelegationRoutes
{
    public const EXPORT_FORBIDDEN = 'DELEGATION_EXPORT_FORBIDDEN';

    public const ROUTE_FORBIDDEN = 'DELEGATION_ROUTE_FORBIDDEN';

    public const SCOPE_DENIED = 'DELEGATION_SCOPE_DENIED';

    /** 任何方法都不许碰的前缀（P5 §5.1 最后一行「永不可委托」+ 与委托无关的自研服务） */
    private const BLACKLIST_PREFIXES = [
        'admin-perm', 'member-menu-grants', 'billing', 'plan-center', 'partner', 'company-cert', 'companies',
        'role', 'plans', 'platform', 'orders', 'weixin', 'weboffice', 'survey', 'survey-public', 'mp', 'hardsys',
        'docgen', 'pages', 'page', 'pay', 'subscribe', 'notify', 'wxacode', 'session', 'config', 'internal',
        'metadata', 'orchestrate', 'demo', 'tenant-tests', 'flows', 'external-auth', 'industries', 'user',
        'oss/recycle-bin',
    ];

    /**
     * @param  array<string, mixed>  $ctx  partner delegate-context 的 data
     * @return array{decision: string, code?: string, message?: string, system_id?: int, column_id?: int, filter?: string, op?: string}
     */
    public static function decide(Request $request, string $path, array $ctx): array
    {
        $method = strtoupper($request->getRealMethod());
        $mode = (string) ($ctx['mode'] ?? '');
        $lower = strtolower($path);

        if (preg_match('#(^|[/_\-.])(export|exports|export-batch|batch-export|download|downloads|batch-download)([/_\-.]|$)#', $lower) === 1) {
            return self::deny(self::EXPORT_FORBIDDEN, '委托身份不能导出或批量下载数据');
        }

        // 下面这几条在黑名单前缀里，但是外壳必需的只读 / 会话接口，先放
        $always = [
            ['GET', '#^auth/me$#'],
            ['POST', '#^auth/logout$#'],
            ['POST', '#^auth/delegate/exit$#'],
            ['GET', '#^users/menu$#'],
            ['GET', '#^companies/me/subscription$#'],
        ];
        foreach ($always as [$m, $re]) {
            if ($method === $m && preg_match($re, $path) === 1) {
                return ['decision' => 'allow', 'filter' => $path === 'users/menu' ? 'menu' : ''];
            }
        }

        if (str_starts_with($lower, 'auth/') || $lower === 'auth' || str_starts_with($lower, 'users')) {
            // 改密、建企业、全端登出、微信绑定、再次换委托 token、成员账号管理
            return self::deny(self::ROUTE_FORBIDDEN, '委托身份不能调用账号或成员管理接口');
        }
        if (GatewayIdentity::pathIn($lower, self::BLACKLIST_PREFIXES)) {
            return self::deny(self::ROUTE_FORBIDDEN, '该功能不在委托范围内');
        }
        if (str_starts_with($lower, 'org') && $method !== 'GET') {
            return self::deny(self::ROUTE_FORBIDDEN, '委托身份不能修改组织架构');
        }
        if (($method === 'DELETE' && preg_match('#^system-apps/\d+$#', $path) === 1) || preg_match('#^system-apps/(\d+)/(close|reopen|destroy|close-impact)$#', $path) === 1) { // jdy2-close: delegate
            return self::deny(self::ROUTE_FORBIDDEN, '关闭、删除系统不可委托');
        }
        if (preg_match('#^oss/files/\d+/(purge|restore)$#', $path) === 1) {
            return self::deny(self::ROUTE_FORBIDDEN, '该功能不在委托范围内');
        }
        if (preg_match('#^approval-runtime/start$#', $path) === 1 && $mode !== 'sandbox') {
            // 流程表单不能以委托人为发起人提交（P5 §3.6）；沙箱里是试填，允许
            return self::deny(self::ROUTE_FORBIDDEN, '委托身份不能发起审批流程，请由企业成员提交');
        }
        $publishConfig = (bool) ($ctx['scopes']['build']['objects']['publish_config'] ?? false);
        if ($method !== 'GET' && (preg_match('#^system-apps/\d+/access-members$#', $path) === 1
            || preg_match('#^system-apps/\d+/columns/\d+/publish$#', $path) === 1)) {
            if ($mode !== 'sandbox' || ! $publishConfig) {
                return self::deny(self::ROUTE_FORBIDDEN, '发布配置（谁能看、数据范围）未授权给委托');
            }
        }

        if (str_starts_with($path, 'forms/instances')) {
            return ['decision' => 'forms'];
        }

        return $mode === 'sandbox' ? self::sandbox($request, $method, $path, $ctx) : self::production($request, $method, $path);
    }

    /** 数据维护：只读 + 范围内表单数据 */
    private static function production(Request $request, string $method, string $path): array
    {
        $m = [];
        $rules = [
            ['GET', '#^form-designer/maintain-access$#', null],
            ['GET', '#^system-apps$#', 'systems'],
            ['GET', '#^system-apps/(accessible|designable)$#', 'systems'],
            ['GET', '#^system-apps/(\d+)$#', 'path'],
            // 栏目树 / 栏目列表：除了系统在范围内，响应还要在网关裁到范围内的栏目（W2，F §5 第 9 条）
            ['GET', '#^system-apps/(\d+)/columns(/tree|/visible-tree)?$#', 'path_columns'],
            ['GET', '#^system-apps/(\d+)/columns/(\d+)/publish/effective-access$#', 'path_column'],
            ['GET', '#^forms/designer/definitions$#', 'query'],
            // 数据源：列表要裁到范围内栏目；显示字段要核到「真实栏目」在范围内（Jdy2DelegationGuard）
            ['GET', '#^forms/designer/data-sources$#', 'data_sources'],
            ['GET', '#^forms/designer/data-sources/display-fields$#', 'display_fields'],
            ['GET', '#^approval-flows(/current|/\d+)?$#', 'query'],
            ['GET', '#^approval-runtime/instances/by-forms$#', null],
            ['GET', '#^approval-runtime/tasks/mine/count$#', null],
            ['POST', '#^rules/evaluate$#', null],
            ['GET', '#^org(/.*)?$#', 'org'],
            // 文件：只能打开本委托上传过或在范围内表单里见过的（Jdy2DelegationFiles），文件 id 可被枚举
            ['POST', '#^oss/files$#', 'oss_upload'],
            // 大文件分片上传：只有「完成」会产生文件 id，要记进本委托的名单
            ['POST', '#^oss/uploads(/[a-f0-9]{32}/parts/\d+)?$#', null],
            ['POST', '#^oss/uploads/[a-f0-9]{32}/complete$#', 'oss_upload'],
            ['DELETE', '#^oss/uploads/[a-f0-9]{32}$#', null],
            ['GET', '#^oss/files/(\d+)(/raw)?$#', 'oss_file'],
            ['POST', '#^oss/files/(\d+)/(temporary-url|thumbnails)$#', 'oss_file'],
        ];
        foreach ($rules as [$rm, $re, $kind]) {
            if ($method !== $rm || preg_match($re, $path, $m) !== 1) {
                continue;
            }
            return match ($kind) {
                'systems' => ['decision' => 'allow', 'filter' => 'systems'],
                'org' => ['decision' => 'allow', 'filter' => 'org'],
                'path' => ['decision' => 'allow', 'system_id' => (int) $m[1]],
                'path_columns' => ['decision' => 'allow', 'system_id' => (int) $m[1], 'check' => 'columns'],
                'path_column' => ['decision' => 'allow', 'system_id' => (int) $m[1], 'column_id' => (int) $m[2]],
                'query' => ['decision' => 'allow', 'system_id' => max(0, (int) $request->query('system_id', 0)), 'require_system' => true],
                'data_sources' => ['decision' => 'allow', 'system_id' => max(0, (int) $request->query('system_id', 0)), 'require_system' => true, 'check' => 'data_sources'],
                'display_fields' => ['decision' => 'allow', 'check' => 'display_fields'],
                'oss_upload' => ['decision' => 'allow', 'check' => 'oss_upload'],
                'oss_file' => ['decision' => 'allow', 'check' => 'oss_file', 'file_id' => (int) $m[1]],
                default => ['decision' => 'allow'],
            };
        }

        return self::deny(self::ROUTE_FORBIDDEN, '数据维护委托不能使用该功能');
    }

    /** 搭建：沙箱企业里放搭建接口；只读克隆的外部系统（reference_only）不可写 */
    private static function sandbox(Request $request, string $method, string $path, array $ctx): array
    {
        $objects = (array) ($ctx['scopes']['build']['objects'] ?? []);
        $write = ! in_array($method, ['GET', 'HEAD'], true);

        $rules = [
            ['*', '#^form-designer/#'],
            ['*', '#^forms/(designer|schemas)(/|$)#'],
            ['*', '#^system-apps(/|$)#'],
            ['*', '#^columns/\d+(/(name|move|restore))?$#'],
            ['*', '#^approval-flows(/|$)#'],
            ['*', '#^approval-runtime(/|$)#'],
            ['*', '#^print-templates(/|$)#'],
            ['GET', '#^print-template-presets(/|$)#'],
            ['POST', '#^rules/evaluate$#'],
            ['GET', '#^org(/|$)#'],
            ['POST', '#^oss/files$#'],
            ['POST', '#^oss/uploads(/[a-f0-9]{32}/(parts/\d+|complete))?$#'],
            ['DELETE', '#^oss/uploads/[a-f0-9]{32}$#'],
            ['GET', '#^oss/files/\d+(/raw)?$#'],
            ['POST', '#^oss/files/\d+/(temporary-url|thumbnails)$#'],
            ['DELETE', '#^oss/files/\d+$#'],
        ];
        $hit = false;
        foreach ($rules as [$rm, $re]) {
            if (($rm === '*' || $rm === $method || ($rm === 'GET' && $method === 'HEAD')) && preg_match($re, $path) === 1) {
                $hit = true;
                break;
            }
        }
        if (! $hit && str_starts_with($path, 'data-factory') && ! empty($objects['data_factory'])) {
            $hit = true;
        }
        if (! $hit && str_starts_with($path, 'ai-generator') && (! empty($objects['ai_tools']) || ! empty($objects['ai_studio']))) {
            $hit = true;
        }
        if (! $hit) {
            return self::deny(self::ROUTE_FORBIDDEN, '搭建委托不能使用该功能');
        }

        if ($write) {
            $systemId = self::systemIdOf($request, $path);
            if ($systemId > 0 && self::isReferenceOnly($ctx, $systemId)) {
                return self::deny(self::SCOPE_DENIED, '该系统是只读引用，委托里不能修改');
            }
        }

        return ['decision' => 'allow', 'filter' => str_starts_with($path, 'org') ? 'org' : ''];
    }

    /** 从路径 / 请求体 / 查询 / X-System-Id 头里认出这次操作的系统（认不出返回 0） */
    public static function systemIdOf(Request $request, string $path): int
    {
        if (preg_match('#^system-apps/(\d+)(/|$)#', $path, $m) === 1) {
            return (int) $m[1];
        }
        $id = (int) $request->input('system_id', 0);
        if ($id > 0) {
            return $id;
        }

        return (int) $request->headers->get('X-System-Id', 0);
    }

    public static function isReferenceOnly(array $ctx, int $systemId): bool
    {
        foreach ((array) ($ctx['scopes']['build']['systems'] ?? []) as $s) {
            if (is_array($s) && (int) ($s['system_id'] ?? 0) === $systemId) {
                return (string) ($s['mode'] ?? '') === 'reference_only';
            }
        }

        return false;
    }

    /** @return array{decision: string, code: string, message: string} */
    private static function deny(string $code, string $message): array
    {
        return ['decision' => 'deny', 'code' => $code, 'message' => $message];
    }
}
