<?php

namespace App\Modules\Referral\Tickets;

use App\Modules\Referral\Support\Ref;
use Illuminate\Support\Facades\DB;

/**
 * 推荐票据（pr_tickets）：随机 32 字节（base64url 43 字符），库里只存 sha256；有效期 REFERRAL_TICKET_DAYS（默认 30 天）。
 * 状态：NEW（刚签发）→ ATTACHED（网关通知挂上新注册用户）→ BOUND（绑定成功）/ REJECTED（判定不通过，带原因）；过期 → EXPIRED。
 * 一张票据最多挂一个用户、最多消费一次（防重放）。
 */
class TicketService
{
    /** 记一次点击（ip / ua 只存哈希）。返回点击 id */
    public function click(object $code, ?string $s, ?string $ip, ?string $ua, bool $issued): int
    {
        return (int) DB::table('pr_clicks')->insertGetId([
            'code_id' => $code->id, 'subject_id' => $code->subject_id, 's' => $s,
            'ip_hash' => Ref::hashOf($ip), 'ua_hash' => Ref::hashOf($ua), 'ua_kind' => Ref::uaKind($ua),
            'issued' => $issued, 'created_at' => now(),
        ]);
    }

    /** 签发，返回票据原文（只在这一刻出现，之后库里只有哈希） */
    public function issue(object $code, ?string $s, ?int $clickId, ?string $ip, ?string $ua): string
    {
        $raw = Ref::newToken();
        $now = now();
        DB::table('pr_tickets')->insert([
            'token_hash' => Ref::tokenHash($raw), 'code_id' => $code->id, 'subject_id' => $code->subject_id, 's' => $s, 'click_id' => $clickId,
            'status' => 'NEW', 'issued_at' => $now, 'expires_at' => $now->copy()->addDays((int) config('referral.ticket_days', 30)),
            'ip_hash' => Ref::hashOf($ip), 'ua_hash' => Ref::hashOf($ua), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $raw;
    }

    public function find(?string $raw): ?object
    {
        if (! Ref::tokenValid($raw)) {
            return null;
        }

        return DB::table('pr_tickets')->where('token_hash', Ref::tokenHash((string) $raw))->first();
    }

    public static function expired(object $t): bool
    {
        return $t->status === 'EXPIRED' || now()->greaterThan(\Illuminate\Support\Carbon::parse((string) $t->expires_at));
    }

    /** 过期清扫：NEW / ATTACHED 过了有效期 → EXPIRED（已挂用户的也不再对账） */
    public function sweepExpired(): int
    {
        return DB::table('pr_tickets')->whereIn('status', ['NEW', 'ATTACHED'])->where('expires_at', '<', now())
            ->update(['status' => 'EXPIRED', 'updated_at' => now()]);
    }
}
