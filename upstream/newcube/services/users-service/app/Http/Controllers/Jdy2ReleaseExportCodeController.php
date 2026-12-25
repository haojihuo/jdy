<?php

namespace App\Http\Controllers;

use App\Jdy2SmsAuth\ReleaseExportCode;
use App\Jdy2SmsAuth\SmsAuthError;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** 整包导出的短信验证（契约 product/67 §18.9）。只收带内部口令的请求：网关发码、核对；计费问「验证码短信发得出去吗」。 */
class Jdy2ReleaseExportCodeController extends Controller
{
    private const IDS = ['user_id' => ['required', 'integer', 'min:1'], 'company_id' => ['required', 'integer', 'min:1'], 'client_ip' => ['nullable', 'ip']];

    public function __construct(private readonly ReleaseExportCode $codes) {}

    public function send(Request $request): JsonResponse
    {
        return $this->guard($request, self::IDS, fn (array $v): array => $this->codes->send((int) $v['user_id'], (int) $v['company_id'], (string) ($v['client_ip'] ?? '')));
    }

    public function verify(Request $request): JsonResponse
    {
        return $this->guard($request, self::IDS + ['code' => ['required', 'string', 'max:20'], 'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,80}$/']], function (array $v): array {
            $this->codes->verify((int) $v['user_id'], (int) $v['company_id'], trim((string) $v['code']), (string) $v['idempotency_key'], (string) ($v['client_ip'] ?? ''));

            return ['verified' => true];
        });
    }

    public function ready(Request $request): JsonResponse
    {
        return $this->guard($request, [], fn (): array => ['ready' => $this->codes->ready()]);
    }

    /** @param array<string, mixed> $rules @param Closure(array<string, mixed>): array<string, mixed> $do */
    private function guard(Request $request, array $rules, Closure $do): JsonResponse
    {
        $expected = (string) config('services.internal.token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return self::json(403, 'INTERNAL_TOKEN_REQUIRED', '需要内部口令');
        }
        $v = Validator::make($request->all(), $rules);
        if ($v->fails()) {
            return self::json(422, 'VALIDATION_FAILED', '参数不对', ['fields' => $v->errors()->keys()]);
        }
        // 平台自己的安全验证：短信费不记到客户头上（计费按这个头认企业）
        $request->headers->remove('X-Company-Id');
        try {
            return self::json(200, 'OK', 'ok', $do($v->validated()));
        } catch (SmsAuthError $e) {
            $r = self::json($e->status, $e->errorCode, $e->getMessage(), $e->extra === [] ? null : $e->extra);

            return isset($e->extra['retry_after']) ? $r->header('Retry-After', (string) $e->extra['retry_after']) : $r;
        }
    }

    /** @param array<string, mixed>|null $data */
    private static function json(int $status, string $code, string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
    }
}
