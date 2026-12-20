<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2ReferralClient;
use App\Support\Jdy2\Jdy2ReferralSpool;
use App\Support\Jdy2\Jdy2ReferralTicket;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 服务商推广：注册 → 建企业链路的票据捕获（overlay 新增文件，PR2 包；方案 18 §2.2，契约 19 §2、D3）。
 * 由 Jdy2ReferralServiceProvider 挂到 api 组。不改上游控制器，只在网关这一层「进门剥字段、出门发通知」。
 *
 * 进门（只看 POST 的这几条）：
 *   auth/register、auth/sms/register         注册（前者是上游老入口，守卫已经常关；留着识别以防将来打开）
 *   auth/create-enterprise                   建企业
 *   auth/sms/code、auth/sms/send            发码（只剥字段，invite_only 下守卫要看票据）
 *   票据取请求体 ref_ticket 或请求头 X-Jdy2-Ref（Jdy2ReferralTicket），记到请求属性上，再把 ref_ticket 从请求体里剥掉。
 *
 * 出门：
 *   注册回 201 且带 user_id（= 这次请求新建出来的用户；老用户登录走别的接口，碰不到这里）且有票据
 *       → attach-user {ticket, user_id, client_ip, user_agent}
 *   建企业回 2xx 且带 user_id + company_id（users-service CreateEnterpriseService 的回包）
 *       → bind {user_id, company_id, ticket?, client_ip, user_agent}。没带票据也调：用户已挂在票据上时 partner 自己认得出来。
 *   通知在响应发出之后做（app()->terminating，php-fpm 下在 fastcgi_finish_request 之后），失败写本地 spool，
 *   cron 每分钟 jdy2:referral-spool-flush 重投。**这里任何异常都吞掉，主流程永不因推广失败而失败。**
 *
 * 判定（是不是新用户、第一家公司、防自推……）全在 partner-service BindingEngine，网关不做。
 */
class Jdy2ReferralCapture
{
    private const REGISTER_PATHS = ['auth/register', 'auth/sms/register'];

    private const STRIP_ONLY_PATHS = ['auth/sms/code', 'auth/sms/send'];

    private const ENTERPRISE_PATH = 'auth/create-enterprise';

    public function handle(Request $request, Closure $next): Response
    {
        $path = strtoupper($request->method()) === 'POST' ? GatewayIdentity::apiPath($request) : null;
        $isRegister = $path !== null && in_array($path, self::REGISTER_PATHS, true);
        $isEnterprise = $path === self::ENTERPRISE_PATH;
        if (! $isRegister && ! $isEnterprise && ! ($path !== null && in_array($path, self::STRIP_ONLY_PATHS, true))) {
            return $next($request);
        }

        try {
            $ticket = Jdy2ReferralTicket::capture($request);
        } catch (Throwable) {
            $ticket = null;
        }

        $response = $next($request);

        if (! $isRegister && ! $isEnterprise) {
            return $response;
        }
        try {
            if ($isRegister && $ticket !== null && $response->getStatusCode() === 201) {
                // 票据已用掉：清掉网关上「有效」的缓存，免得 60 秒内同一张票据再注册出几个账号（RP R-12）
                Jdy2ReferralClient::forgetCheck($ticket);
            }
            if (! (bool) config('jdy2_referral.capture', true)) {
                return $response;
            }
            $status = $response->getStatusCode();
            $data = $this->json($response);
            if ($isRegister) {
                $userId = (int) ($data['user_id'] ?? 0);
                if ($status === 201 && $userId > 0 && $ticket !== null) {
                    $this->defer('attach-user', ['ticket' => $ticket, 'user_id' => $userId] + $this->client($request));
                }
            } elseif ($status >= 200 && $status < 300) {
                $userId = (int) ($data['user_id'] ?? 0);
                $companyId = (int) ($data['company_id'] ?? 0);
                if ($userId > 0 && $companyId > 0) {
                    $body = ['user_id' => $userId, 'company_id' => $companyId];
                    if ($ticket !== null) {
                        $body['ticket'] = $ticket;
                    }
                    $this->defer('bind', $body + $this->client($request));
                }
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_referral.capture_failed', ['error' => (new \ReflectionClass($e))->getShortName()]);
        }

        return $response;
    }

    /** @param array<string, mixed> $body */
    private function defer(string $op, array $body): void
    {
        $job = static function () use ($op, $body): void {
            try {
                Jdy2ReferralSpool::deliver($op, $body);
            } catch (Throwable) {
                // deliver 自己不抛；这里再兜一层
            }
        };
        if ((bool) config('jdy2_referral.async', true) && ! app()->runningInConsole()) {
            app()->terminating($job);
        } else {
            $job();
        }
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);

            return is_array($data) ? $data : [];
        }
        $data = json_decode((string) $response->getContent(), true);

        return is_array($data) ? $data : [];
    }

    /** @return array{client_ip: string, user_agent?: string} */
    private function client(Request $request): array
    {
        $out = ['client_ip' => (string) $request->ip()];
        $ua = $request->userAgent();
        if (is_string($ua) && $ua !== '') {
            $out['user_agent'] = mb_substr($ua, 0, 255);
        }

        return $out;
    }
}
