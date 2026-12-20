<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关调 partner-service 推荐绑定内部接口（overlay 新增文件，PR2 包；接口由 PR 包提供，契约 product/19 §2）。
 *
 *   GET  /api/v1/internal/partner/referral/ticket-check?ticket=     → data {valid, partner_display_name?, reason?}
 *   POST /api/v1/internal/partner/referral/attach-user {ticket, user_id, client_ip?, user_agent?}
 *   POST /api/v1/internal/partner/referral/bind        {user_id, company_id, ticket?, client_ip?, user_agent?}
 *
 * 头：X-Partner-Internal-Token（PARTNER_INTERNAL_TOKEN）、X-Service-Name: gateway。地址 ATOMIC_PARTNER_URL。
 * 口令或地址为空 = 没配置：通知类调用直接返回 null（调用方不进 spool，配好之前的建企业由 partner 侧对账补）；
 * ticket-check 返回 null（守卫在 invite_only 下据此拒绝注册，fail-closed）。
 * 日志里不写票据原文（只写前 6 位摘要）。
 */
final class Jdy2ReferralClient
{
    public static function configured(): bool
    {
        return self::base() !== '' && self::token() !== '';
    }

    /**
     * 票据是否可用于注册；null = 问不到（没配置 / partner 不可用 / 回包不认识）。
     *
     * @return array{valid: bool, partner_display_name?: ?string, reason?: ?string}|null
     */
    /** 注册成功后清掉这张票据的 ticket-check 缓存 */
    public static function forgetCheck(string $ticket): void
    {
        try {
            Cache::forget('jdy2:referral:check:'.hash('sha256', $ticket));
        } catch (Throwable) {
        }
    }

    public static function ticketCheck(string $ticket): ?array
    {
        if (! Jdy2ReferralTicket::valid($ticket) || ! self::configured()) {
            return null;
        }
        $ttl = (int) config('jdy2_referral.check_cache_ttl', 60);
        $key = 'jdy2:referral:check:'.hash('sha256', $ticket);
        if ($ttl > 0) {
            try {
                $hit = Cache::get($key);
                if (is_array($hit)) {
                    return $hit;
                }
            } catch (Throwable) {
            }
        }
        try {
            $r = Http::withHeaders(self::headers())
                ->connectTimeout(1)->timeout((int) config('jdy2_referral.check_timeout', 3))
                ->get(self::base().'/api/v1/internal/partner/referral/ticket-check', ['ticket' => $ticket]);
            if (! $r->successful()) {
                self::warnOnce('check_status', ['status' => $r->status()]);

                return null;
            }
            $data = self::data($r->json());
            if ($data === null || ! array_key_exists('valid', $data)) {
                self::warnOnce('check_shape', []);

                return null;
            }
            $out = [
                'valid' => $data['valid'] === true, // 只认真布尔 true（RP R-13）
                'partner_display_name' => isset($data['partner_display_name']) && is_string($data['partner_display_name']) ? $data['partner_display_name'] : null,
                'reason' => isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : null,
            ];
            if ($ttl > 0) {
                try {
                    // 无效的结果只缓存一半时间：partner 那边开关刚打开时不至于卡太久
                    Cache::put($key, $out, $out['valid'] ? $ttl : max(1, intdiv($ttl, 2)));
                } catch (Throwable) {
                }
            }

            return $out;
        } catch (Throwable $e) {
            self::warnOnce('check_exception', ['error' => (new \ReflectionClass($e))->getShortName()]);

            return null;
        }
    }

    /**
     * 通知类调用（attach-user / bind）。返回：
     *   array = partner 收下了（HTTP 2xx），值是 data（{result, reason, ...}）；
     *   false = 没送到 / partner 出错（调用方写 spool 重试）；
     *   null  = 没配置（不重试）。
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|false|null
     */
    public static function notify(string $op, array $body): array|false|null
    {
        if (! in_array($op, ['attach-user', 'bind'], true)) {
            return false;
        }
        if (! self::configured()) {
            return null;
        }
        try {
            $r = Http::withHeaders(self::headers())->asJson()
                ->connectTimeout(1)->timeout((int) config('jdy2_referral.notify_timeout', 5))
                ->post(self::base().'/api/v1/internal/partner/referral/'.$op, $body);
            if (! $r->successful()) {
                self::warnOnce('notify_status', ['op' => $op, 'status' => $r->status()]);

                return false;
            }

            return self::data($r->json()) ?? [];
        } catch (Throwable $e) {
            self::warnOnce('notify_exception', ['op' => $op, 'error' => (new \ReflectionClass($e))->getShortName()]);

            return false;
        }
    }

    /** 日志用：票据只露前 6 位 */
    public static function hint(?string $ticket): ?string
    {
        return $ticket === null ? null : substr($ticket, 0, 6).'…';
    }

    /** @return array<string, mixed>|null */
    private static function data(mixed $body): ?array
    {
        if (! is_array($body)) {
            return null;
        }

        return isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return [
            'Accept' => 'application/json',
            'X-Partner-Internal-Token' => self::token(),
            'X-Service-Name' => 'gateway',
        ];
    }

    private static function base(): string
    {
        return rtrim((string) config('atomic.partner_url', ''), '/');
    }

    private static function token(): string
    {
        return (string) config('atomic.partner_internal_token', '');
    }

    /** @param array<string, mixed> $ctx */
    private static function warnOnce(string $what, array $ctx): void
    {
        try {
            if (! Cache::add('jdy2:referral:warn:'.$what, 1, 60)) {
                return;
            }
        } catch (Throwable) {
        }
        Log::warning('jdy2_referral.'.$what, $ctx);
    }
}
