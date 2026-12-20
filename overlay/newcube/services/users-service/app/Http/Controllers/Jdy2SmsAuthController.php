<?php

namespace App\Http\Controllers;

use App\Domain\Auth\AuthConstants;
use App\Jdy2SmsAuth\SmsAuthError;
use App\Jdy2SmsAuth\SmsAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * jdy2 overlay 新增文件（SL 包）：短信验证码登录 / 短信找回密码的 users-service 接口。
 * 路由由 Jdy2SmsAuthServiceProvider 注册（都在 api/v1/auth/sms/ 下，公开接口），网关 Jdy2SmsAuthController 原样转发。
 *
 *   GET  /api/v1/auth/sms/options                                    → {sms_login, sms_reset_password, channel_ready, code_length, resend_seconds}
 *   POST /api/v1/auth/sms/code            {mobile, scene}            scene = login | reset_password
 *   POST /api/v1/auth/sms/companies       {mobile, code}             → {user_id, companies, suspended_companies, sms_login_ticket, ticket_expires_in}
 *   POST /api/v1/auth/sms/login           {sms_login_ticket, company_id, client?}  → {user_id, company_id, token, token_type, must_change_password}
 *   POST /api/v1/auth/sms/reset-password  {mobile, code, password}
 *   POST /api/v1/auth/sms/register        {mobile, code, password, username?}  → 201 {user_id, username, mobile}（PR2 包，scene=register 的码）
 */
class Jdy2SmsAuthController extends Controller
{
    private const MOBILE_RULE = 'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/';

    /** 网关把真实来源 IP 放在这个头里（网关已按可信反代解析过 X-Forwarded-For） */
    public const CLIENT_IP_HEADER = 'X-Jdy2-Client-Ip';

    public function __construct(private readonly SmsAuthService $service) {}

    public function options(): JsonResponse
    {
        return response()->json($this->service->options());
    }

    public function code(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => ['required', 'string', 'max:20', self::MOBILE_RULE],
            'scene' => ['required', 'string', 'in:'.SmsAuthService::SCENE_LOGIN.','.SmsAuthService::SCENE_RESET.','.SmsAuthService::SCENE_REGISTER],
        ]);

        return $this->run(fn () => $this->service->requestCode($data['mobile'], $data['scene'], $this->req($request)));
    }

    public function companies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => ['required', 'string', 'max:20', self::MOBILE_RULE],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        return $this->run(fn () => $this->service->companies($data['mobile'], $data['code'], $this->req($request)));
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sms_login_ticket' => ['required', 'string', 'min:16', 'max:128'],
            'company_id' => ['required', 'integer', 'min:1'],
            'client' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', AuthConstants::passwordAuthClients())],
        ]);
        $client = is_string($data['client'] ?? null) && $data['client'] !== ''
            ? $data['client']
            : AuthConstants::guessClientFromUserAgent($request->userAgent());

        return $this->run(fn () => $this->service->login($data['sms_login_ticket'], (int) $data['company_id'], $client, $this->req($request)));
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => ['required', 'string', 'max:20', self::MOBILE_RULE],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'password' => ['required', 'string', 'regex:/^\w{6,18}$/'],
        ]);

        return $this->run(fn () => $this->service->resetPassword($data['mobile'], $data['code'], $data['password'], $this->req($request)));
    }

    /** PR2 包：短信注册。用户名规则与上游 /auth/register 相同，不给时用手机号 */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => ['required', 'string', 'max:20', self::MOBILE_RULE],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'password' => ['required', 'string', 'regex:/^\w{6,18}$/'],
            'username' => ['sometimes', 'nullable', 'string', 'max:128', 'regex:/^[\x{4e00}-\x{9fa5}a-zA-Z0-9_-]{2,16}$/u'],
        ]);

        return $this->run(fn () => $this->service->register(
            $data['mobile'], $data['code'], $data['password'], $data['username'] ?? null, $this->req($request)
        ), 201);
    }

    /**
     * @param  callable(): array<string, mixed>  $fn
     */
    private function run(callable $fn, int $status = 200): JsonResponse
    {
        try {
            return response()->json($fn(), $status);
        } catch (SmsAuthError $e) {
            return $e->toResponse();
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }
    }

    /**
     * @return array{ip: string, user_agent: ?string}
     */
    private function req(Request $request): array
    {
        return ['ip' => self::clientIp($request), 'user_agent' => $request->userAgent()];
    }

    /**
     * 来源 IP：只有本机来的请求（网关）才认 X-Jdy2-Client-Ip；配置了服务间口令时还要口令对得上。其余一律用连接地址。
     */
    public static function clientIp(Request $request): string
    {
        $remote = (string) $request->server('REMOTE_ADDR', '');
        $given = trim((string) $request->headers->get(self::CLIENT_IP_HEADER, ''));
        if ($given !== '' && in_array($remote, ['127.0.0.1', '::1'], true) && filter_var($given, FILTER_VALIDATE_IP) !== false) {
            $token = (string) config('services.internal.token', '');
            $sent = (string) $request->headers->get('X-Internal-Service-Token', '');
            if ($token === '' || ($sent !== '' && hash_equals($token, $sent))) {
                return $given;
            }
        }

        return (string) ($request->ip() ?? $remote);
    }
}
