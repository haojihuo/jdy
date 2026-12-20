<?php

namespace App\Docgen\Platform;

/**
 * 调平台服务时每个请求都要带的头（审计 Z-044、修复计划 2.1）。
 *
 *  - X-Internal-Service-Token：平台服务之间的公共内部口令。forms / company / workflow 以后会拒绝不带口令的直连请求，
 *    所以本服务所有出站请求都先带上；没配（INTERNAL_SERVICE_TOKEN 为空）就不带，对方的强制开关没开之前不受影响。
 *  - X-Company-Id / X-User-Id / X-Operator-Id：以谁的身份。forms-service 缺 X-User-Id 时会把操作记到一个固定的用户号上，
 *    所以这里不接受「不知道是谁」：用户号不大于 0 直接抛错，调用方必须给出真实的人
 *    （手工生成是点按钮的人；自动生成、对账没有正在操作的人，用规则最后修改人，见各调用处）。
 */
final class ServiceAuth
{
    /** @return array<string, string> */
    public static function token(): array
    {
        $token = (string) config('docgen.internal_service_token', '');

        return $token === '' ? [] : ['X-Internal-Service-Token' => $token];
    }

    /**
     * @return array<string, string>
     */
    public static function identity(int $companyId, int $userId): array
    {
        if ($companyId <= 0 || $userId <= 0) {
            throw new \InvalidArgumentException('outbound identity must be a real company and user');
        }

        return [
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            // 网关转发时两个头是同一个人；这里照着带，免得下游把「操作人」另外缺省成别的值
            'X-Operator-Id' => (string) $userId,
        ] + self::token();
    }
}
