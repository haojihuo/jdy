<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * 网关向原子服务转发请求时复用 Authorization 与租户上下文请求头。
 */
trait ForwardsServiceAuthorization
{
    /**
     * @return array<string, string>
     */
    protected function authorizationHeaders(Request $request): array
    {
        $authorization = $request->header('Authorization', '');
        $headers = [];
        if ($authorization !== '' && str_starts_with($authorization, 'Bearer ')) {
            $headers['Authorization'] = $authorization;
        }

        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

        return $headers;
    }

    /**
     * @return array{company_id: int, user_id: int}
     */
    protected function authContext(Request $request): array
    {
        return [
            'company_id' => (int) $request->attributes->get('company_id', 0),
            'user_id' => (int) $request->attributes->get('user_id', 0),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function tenantContextHeaders(Request $request): array
    {
        $context = $this->authContext($request);

        // 必须声明接收 JSON：否则下游服务的校验异常(422)会被 Laravel 当作
        // 非 JSON 请求返回 302 重定向，Http 客户端跟随后变成 200，造成“假成功”。
        $headers = ['Accept' => 'application/json'];

        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

        if ($context['company_id'] > 0) {
            $headers['X-Company-Id'] = (string) $context['company_id'];
        }

        if ($context['user_id'] > 0) {
            $headers['X-User-Id'] = (string) $context['user_id'];
        }

        return $headers;
    }
}
