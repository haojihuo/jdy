<?php

namespace App\Modules\Referral\Http\Controllers;

use App\Modules\Referral\Codes\CodeService;
use App\Modules\Referral\Codes\ReferralLogo;
use App\Modules\Referral\Codes\SubjectGate;
use App\Modules\Referral\Support\Ref;
use App\Modules\Referral\Tickets\TicketService;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * 公开入口（不鉴权，限流）：
 *   GET /r/{码}[?s=短号]  —— nginx 把 /r/<码> 改写到 /api/v1/partner-public/referral/r/<码>（片段见交接单）。
 *       记点击 → 签发票据 → 302 /m/#/pages/invite/index?t=<票据>；同时写 cookie jdy2_ref_ticket（/、SameSite=Lax、30 天）。
 *       码无效 / 已停用 / 主体无效 / 限流 / 开关关闭 → 302 落地页 ?invalid=<原因>（不签发票据）。
 *   GET /api/v1/partner-public/referral/landing?t=   落地页展示信息
 *   GET /api/v1/partner-public/referral/logo?t=      落地页上的服务商 Logo（图片）
 */
final class PublicController
{
    public function __construct(private readonly CodeService $codes, private readonly TicketService $tickets) {}

    public function go(Request $r, string $code): Response
    {
        $landing = (string) config('referral.landing_path', '/m/#/pages/invite/index');
        if (! Ref::enabled()) {
            return $this->to($landing.'?invalid=disabled');
        }
        $ip = (string) $r->ip();
        $ua = (string) $r->userAgent();
        $s = Ref::normS((string) $r->query('s', ''));
        // RP R-05：按 IP 的限流放在查码之前，乱试的码也计数（防枚举 / 打库）
        $ipKey = 'pr:ip:'.Ref::hashOf($ip);
        if (RateLimiter::tooManyAttempts($ipKey, (int) config('referral.rate.ip_per_min', 30))) {
            return $this->to($landing.'?invalid=busy');
        }
        RateLimiter::hit($ipKey, 60);
        $row = $this->codes->byCode($code);
        if ($row === null) {
            return $this->to($landing.'?invalid=code');
        }
        $codeKey = 'pr:code:'.$row->id;
        if (RateLimiter::tooManyAttempts($codeKey, (int) config('referral.rate.code_per_min', 600))) {
            return $this->to($landing.'?invalid=busy');
        }
        RateLimiter::hit($codeKey, 60);
        if (! $this->codes->issuable($row)) {
            $this->tickets->click($row, $s, $ip, $ua, false);

            return $this->to($landing.'?invalid=inactive');
        }
        if (Ref::uaKind($ua) === 'bot') {
            // 链接预览 / 爬虫：记点击但不签发票据
            $this->tickets->click($row, $s, $ip, $ua, false);

            return $this->to($landing.'?invalid=bot');
        }
        $clickId = $this->tickets->click($row, $s, $ip, $ua, true);
        $raw = $this->tickets->issue($row, $s, $clickId, $ip, $ua);
        $res = $this->to($landing.'?t='.$raw);
        $res->headers->setCookie(Cookie::create((string) config('referral.cookie', 'jdy2_ref_ticket'), $raw, now()->addDays((int) config('referral.ticket_days', 30)),
            '/', null, $r->isSecure(), false, false, Cookie::SAMESITE_LAX));

        return $res;
    }

    public function landing(Request $r): JsonResponse
    {
        $this->throttle($r);
        $mode = (string) config('referral.register_mode', 'closed');
        $out = [
            'enabled' => Ref::enabled(),
            'state' => 'invalid',
            'platform' => ['name' => (string) config('referral.platform_name'), 'intro' => (string) config('referral.platform_intro')],
            'register_mode' => $mode,
            'register_open' => Ref::enabled() && in_array($mode, ['invite_only', 'open'], true),
            'partner' => null,
            'notice' => null,
            'expires_at' => null,
        ];
        if (! Ref::enabled()) {
            $out['state'] = 'disabled';

            return Api::ok($out);
        }
        $t = $this->tickets->find((string) $r->query('t', ''));
        if ($t === null) {
            return Api::ok($out);
        }
        $p = SubjectGate::profile((int) $t->subject_id);
        $name = $p['display_name'];
        $out['partner'] = [
            'display_name' => $name,
            'slogan' => $p['slogan'],
            'logo_url' => $p['logo_file_id'] ? '/api/v1/partner-public/referral/logo?t='.rawurlencode((string) $r->query('t')) : null,
        ];
        $out['notice'] = '通过本页注册并创建的企业，将由「'.$name.'」服务商为您提供服务。';
        $out['expires_at'] = Carbon::parse((string) $t->expires_at)->toIso8601String();
        $out['state'] = match (true) {
            TicketService::expired($t) => 'expired',
            $t->status !== 'NEW' => 'used',
            ! SubjectGate::valid((int) $t->subject_id) => 'inactive',
            default => 'ok',
        };
        if ($out['state'] !== 'ok') {
            $out['register_open'] = $out['register_open'] && $mode === 'open';
        }

        return Api::ok($out);
    }

    public function logo(Request $r): Response
    {
        $this->throttle($r);
        $t = Ref::enabled() ? $this->tickets->find((string) $r->query('t', '')) : null;
        $img = $t !== null ? app(ReferralLogo::class)->forSubject((int) $t->subject_id) : null;
        if ($img === null) {
            return Api::fail('NOT_FOUND', '没有 Logo', 404);
        }

        return response($img[0], 200, [
            'Content-Type' => $img[1],
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    private function to(string $location): Response
    {
        // 相对地址：partner-service 在 nginx 后面，不能用它自己看到的 Host 拼绝对地址
        return response('', 302, ['Location' => $location, 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function throttle(Request $r): void
    {
        $key = 'pr:landing:'.Ref::hashOf((string) $r->ip());
        if (RateLimiter::tooManyAttempts($key, (int) config('referral.rate.landing_per_min', 120))) {
            abort(429, '操作太频繁，请稍后再试');
        }
        RateLimiter::hit($key, 60);
    }
}
