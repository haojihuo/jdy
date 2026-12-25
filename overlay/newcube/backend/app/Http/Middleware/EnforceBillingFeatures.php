<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 套餐功能开关（overlay 新增文件，套餐钱包 D 包；契约 product/10 §3「功能开关」表、D11）。
 *
 * 由 BillingBridgeServiceProvider 挂到 api 组，并排到 users.service.token.auth 之后（进来时已有 company_id）。
 * 只拦「写操作和会产生成本的操作」：功能关掉时读操作照常（已有数据能看），命中就回 403 FEATURE_NOT_IN_PLAN。
 *
 *   路径（相对 api/v1/）                                方法          功能键
 *   ai-generator/systems*、ai-generator/sessions*       写            f_ai_studio      （生成系统实际走 sessions，契约只写了 systems，两段都算）
 *   ai-generator/insight*                               写            f_ai_insight
 *   ai-generator/tools*                                 写            f_ai_tools
 *   pages/{id}/assistant*                               写            f_page_assist    （page-service 实际路由，契约写的 assist*）
 *   pages*（pages/{id}/query 除外，那是 POST 的读）      写            f_custom_page
 *   data-factory*                                       写            f_data_factory
 *   docgen*                                             写            f_docgen
 *   weboffice*                                          全部          f_weboffice      （打开文档本身就是 WPS 成本；WPS 回调不带登录态，不经过这里）
 *   survey/*（survey-public/* 不算）                    写            f_survey
 *   print-templates*（{id}/export* 除外，那是打印）      写            f_print_designer
 *   f_message_push：消息中心前端直连 crontab 服务，不经网关，网关拦不到（由 C 包在 crontab 侧拦、E 包裁菜单）。
 *
 * 判定顺序：命中上表 → 总开关 BILLING_ENFORCE → 平台企业直接放行 → 权益快照（billing 内部接口，缓存 60 秒）：
 * 快照 exempt=true（平台 / 身份桥 / INTERNAL）或 enforce=false 放行；features[key]===0 才拦。
 * 任何一步拿不到数据（没配口令、billing 不通、返回格式不对）一律放行（fail-open，D11）。
 */
class EnforceBillingFeatures
{
    public const CODE = 'FEATURE_NOT_IN_PLAN';

    private const CACHE_TTL = 60;

    /** 问不到快照时的负缓存秒数：billing 挂了的时候不让每个写请求都去等超时 */
    private const FAIL_TTL = 10;

    private const TIMEOUT = 3;

    /** 功能键 → [名称, 最低可用版本]（契约 §3 表；快照里带了 upgrade_to 时以快照为准） */
    public const FEATURES = [
        'f_ai_studio' => ['AI 生成系统', 'BASIC'],
        'f_ai_insight' => ['AI 问数', 'BASIC'],
        'f_ai_tools' => ['AI 小工具', 'BASIC'],
        'f_custom_page' => ['自定义页面', 'BASIC'],
        'f_page_assist' => ['页面助手', 'BASIC'],
        'f_data_factory' => ['数据工厂', 'BASIC'],
        'f_docgen' => ['单据生成', 'BASIC'],
        'f_weboffice' => ['在线文档', 'PRO'],
        'f_survey' => ['问卷', 'BASIC'],
        'f_message_push' => ['消息推送', 'BASIC'],
        'f_print_designer' => ['打印模板设计', 'BASIC'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = GatewayIdentity::apiPath($request);
        if ($path === null || $path === '') {
            return $next($request);
        }
        $feature = self::featureFor(strtoupper($request->method()), $path);
        if ($feature === null) {
            return $next($request);
        }
        if (! (bool) config('atomic.billing_enforce', true)) {
            return $next($request);
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0) {
            return $next($request);   // 没有企业上下文（公开接口 / 回调）：不归这里管
        }
        if (GatewayIdentity::isPlatformCompany($companyId, $userId) === true) {
            return $next($request);
        }

        $snap = self::snapshot($companyId);
        if ($snap === null) {
            return $next($request);
        }
        if (($snap['exempt'] ?? false) === true || ($snap['enforce'] ?? true) === false) {
            return $next($request);
        }
        $features = $snap['features'] ?? null;
        if (! is_array($features) || ! array_key_exists($feature, $features)) {
            return $next($request);
        }
        $on = $features[$feature];
        if ($on === 0 || $on === '0' || $on === false) {
            [$name, $upgrade] = self::FEATURES[$feature];
            if ($feature === 'f_ai_tools' && config('jdy2_enterprise_menu.ext_center') === true) {
                $name = '扩展中心';
            }
            $upgradeMap = $snap['feature_upgrade_to'] ?? null;
            if (is_array($upgradeMap) && is_string($upgradeMap[$feature] ?? null) && $upgradeMap[$feature] !== '') {
                $upgrade = $upgradeMap[$feature];
            }

            return response()->json([
                'code' => self::CODE,
                'message' => '当前套餐未开通「'.$name.'」，升级套餐后可用。',
                'data' => ['feature' => $feature, 'name' => $name, 'upgrade_to' => $upgrade],
            ], 403);
        }

        return $next($request);
    }

    /** 这个请求归哪个功能开关管；null = 不归任何开关（读操作、不在表里的路径） */
    public static function featureFor(string $method, string $path): ?string
    {
        $write = ! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        $path = trim($path, '/');

        if (self::under($path, 'weboffice')) {
            return $method === 'OPTIONS' ? null : 'f_weboffice';
        }
        if (! $write) {
            return null;
        }
        if (self::under($path, 'ai-generator/systems') || self::under($path, 'ai-generator/sessions')) {
            return 'f_ai_studio';
        }
        if (self::under($path, 'ai-generator/insight')) {
            return 'f_ai_insight';
        }
        if (self::under($path, 'ai-generator/tools')) {
            return 'f_ai_tools';
        }
        if (preg_match('#^pages/\d+/assistant(/|$)#', $path) === 1) {
            return 'f_page_assist';
        }
        if (self::under($path, 'pages')) {
            return preg_match('#^pages/\d+/query$#', $path) === 1 ? null : 'f_custom_page';
        }
        if (self::under($path, 'data-factory')) {
            return 'f_data_factory';
        }
        if (self::under($path, 'docgen')) {
            return 'f_docgen';
        }
        if (self::under($path, 'survey')) {
            return 'f_survey';
        }
        if (self::under($path, 'print-templates')) {
            return preg_match('#^print-templates/\d+/export(-batch)?$#', $path) === 1 ? null : 'f_print_designer';
        }

        return null;
    }

    /** 整段相等或后面紧跟 /（survey 不会误中 survey-public） */
    private static function under(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    /**
     * 权益快照（契约 §5.2 GET /api/v1/internal/billing/entitlements/{companyId}）。null = 拿不到（调用方放行）。
     *
     * @return array<string, mixed>|null
     */
    public static function snapshot(int $companyId): ?array
    {
        $base = rtrim((string) config('atomic.billing_url', ''), '/');
        $token = (string) config('atomic.billing_internal_token', '');
        if ($base === '' || $token === '' || $companyId <= 0) {
            return null;
        }
        $key = self::cacheKey($companyId);
        try {
            $cached = Cache::get($key);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return isset($cached['__fail']) ? null : $cached;
        }

        $snap = null;
        try {
            $r = Http::timeout(self::TIMEOUT)->acceptJson()->withHeaders([
                'X-Billing-Internal-Token' => $token,
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => '0',
                'X-Service-Name' => 'gateway',
            ])->get($base.'/api/v1/internal/billing/entitlements/'.$companyId);
            $body = $r->json();
            if ($r->successful() && is_array($body)) {
                // 统一返回是 {code, message, data}；也认直接返回快照本体
                $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
                if (isset($data['features']) || isset($data['exempt'])) {
                    $snap = $data;
                }
            }
            if ($snap === null) {
                Log::warning('jdy2_billing.entitlements_failed', ['company_id' => $companyId, 'status' => $r->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_billing.entitlements_exception', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        try {
            Cache::put($key, $snap ?? ['__fail' => 1], $snap === null ? self::FAIL_TTL : self::CACHE_TTL);
        } catch (Throwable) {
        }

        return $snap;
    }

    public static function cacheKey(int $companyId): string
    {
        return 'jdy2:billing:entitlements:'.$companyId;
    }
}
