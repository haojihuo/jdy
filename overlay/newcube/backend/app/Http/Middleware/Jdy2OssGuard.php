<?php

namespace App\Http\Middleware;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Api\V1\OssEngineController;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 审计修复 Z-017 / Z-009 / Z-037（overlay 新增文件，由 Jdy2DataPlaneGuardServiceProvider 挂到 api 组，排在鉴权之后）。
 *
 * 上游 OssEngineController 的 show / raw / temporary-url / destroy / restore / purge / thumbnails 只按自增 id 操作，
 * 网关和 oss-service 两层都不比对企业，任何登录用户遍历 id 就能读、删别家企业的文件。
 * 这里在进控制器之前先问 oss-service「这个文件是谁家的」，不是当前企业的一律按不存在处理（404，不泄露存在性）。
 * oss-service 侧还有第二道（Jdy2OssServiceGuard，按网关补的 X-Company-Id 再比一次）。
 *
 * 上传：这里只挡「落盘后可能被执行或同源渲染」的类型（php / html / svg / js 等，按扩展名和内容各判一次），
 * 这类上传没有正当用途，所以不设开关；完整的扩展名白名单、大小和容量配额在 oss-service 那一层（可配置）。
 * 真正的 RCE 止血在 nginx（/storage/ 不交给 php-fpm），这里是第二道。
 */
class Jdy2OssGuard
{
    /** 落到公开目录后会被服务器执行或被浏览器当页面 / 脚本渲染的扩展名 */
    private const DANGEROUS_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps',
        'html', 'htm', 'xhtml', 'shtml', 'xht', 'svg', 'svgz',
        'js', 'mjs', 'cjs', 'jsp', 'jspx', 'asp', 'aspx', 'cgi',
        'htaccess', 'htpasswd', 'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'jar', 'war', 'swf',
    ];

    /** finfo 识别出的内容类型命中这些就拒绝，不管扩展名写的是什么 */
    private const DANGEROUS_MIMES = [
        'text/x-php', 'application/x-php', 'application/x-httpd-php', 'text/html', 'application/xhtml+xml',
        'image/svg+xml', 'text/javascript', 'application/javascript', 'application/x-javascript',
        'text/x-shellscript', 'application/x-sh', 'application/x-executable', 'application/x-dosexec',
        'application/x-sharedlib', 'application/x-mach-binary', 'application/java-archive',
    ];

    private const BY_ID_ACTIONS = ['show', 'raw', 'temporaryUrl', 'destroy', 'restore', 'purge', 'thumbnails'];

    public function handle(Request $request, Closure $next): Response
    {
        $action = (string) ($request->route()?->getActionName() ?? '');
        $prefix = OssEngineController::class.'@';
        if (! str_starts_with($action, $prefix) || config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        $method = substr($action, strlen($prefix));

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            // 这些路由都在登录组里；走到这里还没有身份，只可能是本守卫排到了鉴权前面。宁可拒绝也不放行。
            Log::error('jdy2.oss_guard.no_identity', ['action' => $action]);

            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少登录信息'], 401);
        }

        if ($method === 'store') {
            $file = $request->file('file');
            if ($file instanceof UploadedFile && ($reason = $this->dangerousUploadReason($file)) !== null) {
                Log::warning('jdy2.oss_guard.upload_rejected', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'reason' => $reason,
                    'extension' => strtolower((string) $file->getClientOriginalExtension()),
                ]);

                return response()->json(['message' => '不支持上传该类型的文件', 'errors' => ['file' => ['不支持上传该类型的文件']]], 422);
            }

            return $next($request);
        }

        if (! in_array($method, self::BY_ID_ACTIONS, true)) {
            return $next($request);
        }

        // 编号写成 1abc 时控制器会因为类型不对报 500（S06-13）
        if (preg_match('/^\d{1,18}$/', (string) $request->route('id')) !== 1) {
            return response()->json(['message' => 'File not found'], 404);
        }

        $mode = (string) config('jdy2_dataplane.oss_ownership_guard', 'enforce');
        if ($mode === 'off') {
            return $next($request);
        }

        $id = (int) $request->route('id');
        $file = $id > 0 ? $this->ownerOf($id) : ['enterprise_id' => 0, 'biz_domain' => null];
        $owner = $file['enterprise_id'];
        if ($owner !== $companyId) {
            // R3-03：企业认证审核、客户管理里，平台方要看客户企业上传的营业执照，天然跨企业。
            // 只对「认证材料」这个业务域、只对查看详情放行，并且要求是平台企业里能打开这两个页面的人。
            if ($owner > 0 && $method === 'show' && $this->platformMayReadCert($companyId, $userId, $file['biz_domain'])) {
                // 告诉 Provider 这次转发不要补当前企业头，否则 oss-service 的第二道会按「不是本企业的文件」挡掉
                $request->attributes->set('jdy2_oss_platform_cert_read', true);
                Log::info('jdy2.oss_guard.platform_cert_read', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'file_id' => $id,
                    'owner_enterprise_id' => $owner,
                ]);

                return $next($request);
            }

            // 财务审核要看客户上传的转账回单：只对「转账回单」业务域、只对读原文件放行，要求是平台企业的管理员，
            // 再按「财务审核：查看」权限点判一次（RBAC 开着时生效，和对公转账列表同一个点）。改、删、换临时地址都不放行。
            if ($owner > 0 && $method === 'raw' && $request->isMethod('GET') && $this->platformMayReadReceipt($request, $file['biz_domain'])) {
                return app(Jdy2OpsPerm::class)->handle($request, function (Request $request) use ($next, $companyId, $userId, $id, $owner): Response {
                    $request->attributes->set('jdy2_oss_platform_cert_read', true); // 同上：这次转发不补当前企业头
                    Log::info('jdy2.oss_guard.platform_receipt_read', ['company_id' => $companyId, 'user_id' => $userId, 'file_id' => $id, 'owner_enterprise_id' => $owner]);

                    return $next($request);
                }, 'ops:finance:audit:view');
            }

            // owner = 0：文件不存在，或查不到归属（oss-service 不可用 / 回收站里的文件而 oss 侧 overlay 没部署）——都按不存在处理
            Log::warning('jdy2.oss_guard.ownership_mismatch', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'file_id' => $id,
                'owner_enterprise_id' => $owner,
                'action' => $method,
                'mode' => $mode,
            ]);
            if ($mode === 'enforce') {
                return response()->json(['message' => 'File not found'], 404);
            }
        }

        if ($method === 'purge' && (bool) config('jdy2_dataplane.oss_purge_admin_only', true)) {
            // 物理删除不可恢复，只给企业超管。前端目前没有调用 purge 的地方，数据工厂删文件走的是服务间直连。
            if (! app(MenuAssemblyService::class)->isCurrentCompanySuperAdmin($companyId, $userId)) {
                Log::warning('jdy2.oss_guard.purge_denied', ['company_id' => $companyId, 'user_id' => $userId, 'file_id' => $id]);

                return response()->json(['message' => '只有企业超级管理员可以彻底删除文件'], 403);
            }
        }

        return $next($request);
    }

    /**
     * 平台方只读客户企业认证材料的出口（R3-03）。四个条件都满足才放行：
     * 开关开着；文件的业务域在认证材料名单里；当前企业是平台企业（A 包的 GatewayIdentity，问不到按「不是」）；
     * 这个人是平台企业超管，或侧栏里有「企业认证审核 / 客户管理」菜单。
     */
    private function platformMayReadCert(int $companyId, int $userId, ?string $bizDomain): bool
    {
        if (! (bool) config('jdy2_dataplane.oss_platform_cert_read', true)) {
            return false;
        }
        $domains = (array) config('jdy2_dataplane.oss_platform_cert_domains', ['company-cert']);
        if ($bizDomain === null || $bizDomain === '' || ! in_array($bizDomain, $domains, true)) {
            return false;
        }
        try {
            if (! class_exists(GatewayIdentity::class) || GatewayIdentity::isPlatformCompany($companyId, $userId) !== true) {
                return false;
            }
            $menu = app(MenuAssemblyService::class);
            if ($menu->isCurrentCompanySuperAdmin($companyId, $userId)) {
                return true;
            }
            $keys = (array) config('jdy2_dataplane.oss_platform_cert_menu_keys', ['platform-manage_enterprise-audit', 'platform-manage_customer-manage']);

            return $keys !== [] && $this->treeHasAnyRouteKey($menu->assembleForCompany($companyId, $userId), $keys);
        } catch (\Throwable $e) {
            Log::warning('jdy2.oss_guard.platform_check_failed', ['company_id' => $companyId, 'user_id' => $userId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function platformMayReadReceipt(Request $request, ?string $bizDomain): bool
    {
        return (bool) config('jdy2_dataplane.oss_platform_receipt_read', true) && $bizDomain === 'billing-receipt' && BillingContext::isPlatformAdmin($request);
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<int, string>  $keys
     */
    private function treeHasAnyRouteKey(array $nodes, array $keys): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (in_array((string) ($node['routeKey'] ?? $node['route_key'] ?? ''), $keys, true)) {
                return true;
            }
            if (isset($node['children']) && is_array($node['children']) && $this->treeHasAnyRouteKey($node['children'], $keys)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 文件所属企业和业务域；查不到企业为 0。
     * 先问 overlay 加的归属接口（含回收站里的文件）；oss 侧 overlay 没部署时该路由不存在（404），退回详情接口（不含回收站）。
     * 查到的结果按文件 id 缓存 5 分钟（R3-20）：文件不会换企业、不会换业务域，id 也不复用；查不到的不缓存。
     *
     * @return array{enterprise_id: int, biz_domain: ?string}
     */
    private function ownerOf(int $id): array
    {
        $none = ['enterprise_id' => 0, 'biz_domain' => null];
        $cacheKey = 'jdy2:oss-owner:'.$id;
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && (int) ($cached['enterprise_id'] ?? 0) > 0) {
                return ['enterprise_id' => (int) $cached['enterprise_id'], 'biz_domain' => isset($cached['biz_domain']) ? (string) $cached['biz_domain'] : null];
            }
        } catch (\Throwable) {
            // 缓存不可用就直接查
        }

        $base = rtrim((string) config('atomic.oss_url'), '/');
        try {
            $r = Http::timeout(10)->acceptJson()->get($base.'/api/v1/internal/jdy2/oss/files/'.$id.'/owner');
            if ($r->successful() && is_array($r->json())) {
                if (! (bool) $r->json('found')) {
                    return $none;
                }
                $found = ['enterprise_id' => (int) $r->json('enterprise_id'), 'biz_domain' => is_string($r->json('biz_domain')) ? $r->json('biz_domain') : null];
            } elseif ($r->status() !== 404) {
                return $none;
            } else {
                // 退路：详情接口（查不到回收站里的）。Provider 的全局中间件会给这次请求补上当前企业头，
                // oss 侧 overlay 在的话不是本企业的直接 404，结果同样是「按不存在处理」。
                $r = Http::timeout(10)->acceptJson()->get($base.'/api/v1/oss/files/'.$id);
                if (! $r->successful()) {
                    return $none;
                }
                $found = ['enterprise_id' => (int) $r->json('enterprise_id'), 'biz_domain' => is_string($r->json('biz_domain')) ? $r->json('biz_domain') : null];
            }
            if ($found['enterprise_id'] > 0) {
                try {
                    Cache::put($cacheKey, $found, 300);
                } catch (\Throwable) {
                }
            }

            return $found;
        } catch (\Throwable $e) {
            Log::warning('jdy2.oss_guard.owner_lookup_failed', ['file_id' => $id, 'error' => $e->getMessage()]);

            return $none;
        }
    }

    private function dangerousUploadReason(UploadedFile $file): ?string
    {
        // 只看最后一段扩展名：oss-service 落盘的文件名是「uuid.最后一段扩展名」，前面的段不会保留
        $ext = strtolower(trim((string) $file->getClientOriginalExtension()));
        if ($ext !== '' && in_array($ext, self::DANGEROUS_EXTENSIONS, true)) {
            return 'extension';
        }

        $path = $file->getRealPath();
        if (is_string($path) && $path !== '' && is_file($path)) {
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (is_string($detected)) {
                $detected = strtolower(trim(strtok($detected, ';') ?: $detected));
                if (in_array($detected, self::DANGEROUS_MIMES, true)) {
                    return 'content:'.$detected;
                }
            }
            // finfo 对前面垫了几个字节的 PHP 识别不出来，再直接找一次开标签
            $head = (string) @file_get_contents($path, false, null, 0, 4096);
            if (stripos($head, '<?php') !== false) {
                return 'content:php-tag';
            }
            // XML 类内容里出现页面或脚本标签（改了扩展名的 svg / xhtml）。html 本身 finfo 能认出来，上面已经挡了；
            // 普通文本和二进制不查，避免导出的 csv / txt 里恰好有这几个字而被误拒。
            $xmlLike = is_string($detected) && in_array($detected, ['text/xml', 'application/xml'], true);
            // 带命名空间前缀的写法（<x:script>）和 XHTML / SVG 命名空间声明也算（R1-11）
            if ($xmlLike && preg_match('#<(?:[a-z0-9_-]+:)?(?:script|svg|html|iframe|object|embed)\\b|www\\.w3\\.org/(?:1999/xhtml|2000/svg)#i', $head) === 1) {
                return 'content:markup';
            }
        }

        return null;
    }
}
