<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;

/**
 * 服务商推广票据在网关里的取法（overlay 新增文件，PR2 包）。
 *
 * 票据原文：partner-service 签发的 32 字节随机数，base64url 43 位（PR 交接单 §4）。来源两处：
 *   - 请求体字段 ref_ticket（PC / H5 的注册、建企业请求带）；
 *   - 请求头 X-Jdy2-Ref。
 * Jdy2ReferralCapture 进门时把票据记到请求属性上、再从请求体里剥掉（上游 / users-service 都按字段白名单校验，
 * 多一个字段虽不至于报错，但不该往下游带）。守卫（Jdy2PublicAuthFlowGuard）可能排在它前面也可能在后面，
 * 所以一律经 fromRequest() 取：先看属性，再看请求体，最后看请求头。格式不对的一律当没带。
 */
final class Jdy2ReferralTicket
{
    public const ATTR = 'jdy2_ref_ticket';

    public const FIELD = 'ref_ticket';

    public const HEADER = 'X-Jdy2-Ref';

    public const PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public static function valid(mixed $v): bool
    {
        return is_string($v) && preg_match(self::PATTERN, $v) === 1;
    }

    public static function fromRequest(Request $request): ?string
    {
        if ($request->attributes->has(self::ATTR)) {
            $v = $request->attributes->get(self::ATTR);

            return self::valid($v) ? $v : null;
        }

        return self::read($request);
    }

    /** 记到属性上并从请求体 / 查询串里剥掉；返回票据（没有或格式不对返回 null） */
    public static function capture(Request $request): ?string
    {
        $ticket = $request->attributes->has(self::ATTR) ? self::fromRequest($request) : self::read($request);
        $request->attributes->set(self::ATTR, $ticket);
        self::strip($request);

        return $ticket;
    }

    public static function strip(Request $request): void
    {
        $request->request->remove(self::FIELD);
        $request->query->remove(self::FIELD);
        if ($request->isJson()) {
            $request->json()->remove(self::FIELD);
        }
    }

    private static function read(Request $request): ?string
    {
        $v = $request->input(self::FIELD);
        if (is_string($v)) {
            $v = trim($v);
        }
        if (self::valid($v)) {
            return $v;
        }
        $h = trim((string) $request->headers->get(self::HEADER, ''));

        return self::valid($h) ? $h : null;
    }
}
