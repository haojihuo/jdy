<?php

namespace App\Market\Http;

use App\Docgen\Tenancy\CompanyContext;
use App\Market\MarketReply;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 应用市场内部口（installer → docgen）的门卫（jdy2-market: MG，契约 product/15 §6.2、共同约定「市场内部口令」）。
 *
 * 为什么不复用 RequireGatewayContext：那把是「网关转发浏览器请求」的口令，带的是登录用户；
 * 市场口是服务对服务（installer 装 / 卸 / 停 / 启），口令单独一把（DOCGEN_MARKET_TOKEN），
 * 哪一把泄露都不能冒充另一边。
 *
 *  - 带反代头（X-Forwarded-For / X-Real-IP / X-Forwarded-Host / X-Forwarded-Prefix）的一律 404：
 *    这些口只给本机服务直连，经公网反代进来的当它不存在（照 crontab partner-notify 的做法）。
 *  - 服务端没配口令 → 403 MARKET_TOKEN_NOT_CONFIGURED（不因为「没配」而放行）；口令不对 → 403 FORBIDDEN。
 *  - 企业只从 X-Company-Id 取（> 0，否则 422），请求体 / 查询串里的企业号一概不看；进 CompanyContext 后所有查库自动限定在这家企业。
 *  - X-User-Id 可选（操作人，缺省 0）。
 *
 * 参数 resolver：只读的「rule → 系统」解析口另外也认网关已有的入站口令 X-Docgen-Gateway-Token（= DOCGEN_GATEWAY_TOKEN，
 * 只认新口令、不认旧的共用口令），这样网关的运行时授权闸门不用再多拿一把市场口令；写口不认它。
 */
class RequireMarketToken
{
    public function __construct(private readonly CompanyContext $context) {}

    public function handle(Request $request, Closure $next, string $mode = 'market'): Response
    {
        foreach (['X-Forwarded-For', 'X-Real-IP', 'X-Forwarded-Host', 'X-Forwarded-Prefix'] as $h) {
            if ((string) $request->headers->get($h, '') !== '') {
                return MarketReply::fail('NOT_FOUND', '资源不存在', 404);
            }
        }

        // [服务端口令, 请求头]：写口只认市场口令；解析口另外认网关入站口令
        $pairs = [[self::marketToken(), 'X-Market-Internal-Token']];
        if ($mode === 'resolver') {
            $pairs[] = [trim((string) config('docgen.gateway_token', '')), 'X-Docgen-Gateway-Token'];
        }
        $configured = false;
        $ok = false;
        foreach ($pairs as [$expected, $header]) {
            if ($expected === '') {
                continue;
            }
            $configured = true;
            $given = (string) $request->headers->get($header, '');
            if ($given !== '' && hash_equals($expected, $given)) {
                $ok = true;
            }
        }
        if (! $configured) {
            return MarketReply::fail('MARKET_TOKEN_NOT_CONFIGURED', '服务端没有配置市场内部口令', 403);
        }
        if (! $ok) {
            return MarketReply::fail('FORBIDDEN', '口令不对', 403);
        }

        $rawCompany = (string) $request->headers->get('X-Company-Id', '');
        $companyId = ctype_digit($rawCompany) ? (int) $rawCompany : 0;
        if ($companyId <= 0) {
            return MarketReply::fail('VALIDATION_FAILED', '缺少企业（X-Company-Id）', 422, ['errors' => ['X-Company-Id' => ['必须是大于 0 的整数']]]);
        }
        $rawUser = (string) $request->headers->get('X-User-Id', '0');
        $userId = ctype_digit($rawUser) ? (int) $rawUser : 0;

        $this->context->set($companyId);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('service_name', substr((string) $request->headers->get('X-Service-Name', ''), 0, 64));

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }

    /**
     * 市场内部口令。config/docgen.php 不在 MG 的改动范围里，所以先看 config('docgen.market_token')（以后谁把键加进去就用它），
     * 没有再直接读 env（docgen 部署不做 config:cache；要是以后做了，必须把 market_token 加进 config/docgen.php，见报告）。
     */
    public static function marketToken(): string
    {
        $v = config('docgen.market_token');
        if (! is_string($v) || $v === '') {
            $v = env('DOCGEN_MARKET_TOKEN', '');
        }

        return trim((string) $v);
    }
}
