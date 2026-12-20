<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 网关 /auth/me 结果的共享缓存（overlay 新增文件，审计 Z-034 / Z-067 / Z-128）。
 *
 * 上游把结果放在 php-fpm worker 的静态数组里，fpm 下每个请求都是空的，等于每个请求都打一次 users-service。
 * 这里换成默认缓存仓库（线上是 file，所有 worker 共用），并补上两件上游没有的事：
 *   - 负缓存：无效 token 短时间内不再问 users-service；
 *   - 吊销水位：按用户 / 按企业记一个「此刻之前的缓存全部作废」的时间点，
 *     登出、改密、暂停企业、成员变动时写入，命中缓存前先比对，不用等 TTL 过期。
 *
 * 键里只有 sha256(Authorization)，不落任何 token 原文。缓存读写出错一律当作未命中，不能因为缓存坏了让鉴权失败。
 */
final class AuthMeCache
{
    private const PREFIX = 'jdy2:me:';

    /** 吊销水位保留多久：只要比正向缓存 TTL 长就够，给一天是为了 TTL 被人调大时也安全 */
    private const REVOKE_KEEP_SECONDS = 86400;

    /**
     * 几台网关共用一份缓存时，缓存时间和吊销时间可能是两台机器各自的钟（XG）。钟差几秒以内，吊销前取的结果也不能当成之后取的；
     * 代价只是吊销后的头几秒多问几次 users-service。
     */
    private const CLOCK_SKEW_SECONDS = 3.0;

    public static function key(string $authorization): string
    {
        return self::PREFIX.hash('sha256', $authorization);
    }

    /**
     * @return array{ok: bool, at: float, body?: array<string, mixed>, status?: int}|null
     */
    public static function get(string $authorization): ?array
    {
        try {
            $entry = Cache::get(self::key($authorization));
        } catch (Throwable) {
            return null;
        }
        if (! is_array($entry) || ! isset($entry['ok'], $entry['at'])) {
            return null;
        }
        if ($entry['ok'] === true) {
            $body = $entry['body'] ?? null;
            if (! is_array($body)) {
                return null;
            }
            $at = (float) $entry['at'];
            $userId = (int) ($body['user_id'] ?? 0);
            $companyId = (int) ($body['company_id'] ?? 0);
            if ($userId > 0 && $at <= self::revokedAt('u', $userId)) {
                return null;
            }
            if ($companyId > 0 && $at <= self::revokedAt('c', $companyId)) {
                return null;
            }
        }

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  float|null  $askedAt  向 users-service 发请求「之前」的时间。水位比较要用它而不是写缓存的时间：
     *                               请求在途时用户被吊销，结果回来再写缓存，按写入时间算会被当成吊销之后取的（R1-08）。
     */
    public static function putOk(string $authorization, array $body, int $ttl, ?float $askedAt = null): void
    {
        if ($ttl <= 0) {
            return;
        }
        try {
            Cache::put(self::key($authorization), ['ok' => true, 'at' => $askedAt ?? microtime(true), 'body' => $body], $ttl);
        } catch (Throwable) {
            // 缓存写不进去只是少一次命中
        }
    }

    public static function putInvalid(string $authorization, int $status, int $ttl): void
    {
        if ($ttl <= 0) {
            return;
        }
        try {
            Cache::put(self::key($authorization), ['ok' => false, 'at' => microtime(true), 'status' => $status], $ttl);
        } catch (Throwable) {
        }
    }

    public static function forget(string $authorization): void
    {
        if ($authorization === '') {
            return;
        }
        try {
            Cache::forget(self::key($authorization));
        } catch (Throwable) {
        }
    }

    /** 该用户名下所有 token 的缓存立即作废（改密、冻结账号） */
    public static function revokeUser(int $userId): void
    {
        self::revoke('u', $userId);
    }

    /** 该企业下所有会话的缓存立即作废（暂停 / 恢复企业、成员增删改） */
    public static function revokeCompany(int $companyId): void
    {
        self::revoke('c', $companyId);
    }

    private static function revoke(string $kind, int $id): void
    {
        if ($id <= 0) {
            return;
        }
        try {
            Cache::put(self::PREFIX.'rev:'.$kind.':'.$id, microtime(true), self::REVOKE_KEEP_SECONDS);
        } catch (Throwable) {
        }
    }

    private static function revokedAt(string $kind, int $id): float
    {
        try {
            $v = Cache::get(self::PREFIX.'rev:'.$kind.':'.$id);
        } catch (Throwable) {
            return 0.0;
        }

        return is_numeric($v) ? (float) $v + self::CLOCK_SKEW_SECONDS : 0.0;
    }
}
