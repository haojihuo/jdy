<?php

namespace App\Modules\Referral\Http\Controllers;

use App\Http\Middleware\PartnerContext;
use App\Modules\Coop\Support\Mask;
use App\Modules\Referral\Binding\Ports\CentralPort;
use App\Modules\Referral\Codes\CodeService;
use App\Modules\Referral\Codes\SubjectGate;
use App\Modules\Referral\Contracts\ReferralStats;
use App\Modules\Referral\Stats\ReferralStatsService;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 伙伴端（gateway.token + partner.context）：我的邀请码（查看 / 换码）、推广漏斗、推荐来的客户（手机号打码，P3 隐私规则）。
 * 主体：当前企业的伙伴主体；企业不是伙伴时退回当前用户的自然人主体（Z3，自然人也有 CAP_REFERRAL）。
 */
final class PartnerController
{
    public function __construct(private readonly CodeService $codes) {}

    private function subjectId(Request $r, bool $manage = false): int
    {
        $s = $r->attributes->get('partner_subject');
        if (is_array($s)) {
            if ($manage) {
                PartnerContext::requireStaff($r, 'PARTNER_ADMIN', 'COOP_MANAGER');
            } else {
                PartnerContext::requireStaff($r);
            }

            return (int) $s['id'];
        }
        $p = $r->attributes->get('partner_person');
        if (is_array($p)) {
            return (int) $p['id'];
        }
        throw PartnerException::notFound();
    }

    public function code(Request $r): JsonResponse
    {
        return Api::ok($this->codeOut($this->subjectId($r)));
    }

    public function rotate(Request $r, AuditLogger $audit): JsonResponse
    {
        $sid = $this->subjectId($r, true);
        $old = $this->codes->current($sid);
        $code = $this->codes->rotate($sid, (int) $r->attributes->get('user_id', 0));
        $audit->log($r, 'referral.code_rotated', 'subject', $sid, $old ? ['code' => $old->code] : null, ['code' => $code]);

        return Api::ok($this->codeOut($sid));
    }

    public function funnel(Request $r, ReferralStats $stats): JsonResponse
    {
        $sid = $this->subjectId($r);
        $from = (string) $r->query('from', now()->subDays(29)->toDateString());
        $to = (string) $r->query('to', now()->toDateString());
        [$f, $t] = ReferralStatsService::range($from, $to);

        return Api::ok(['from' => $f->toDateString(), 'to' => $t->toDateString(), 's' => $r->query('s')] + $stats->funnel($sid, $from, $to, $r->query('s') ? (string) $r->query('s') : null));
    }

    /** 推荐来的客户：企业名、注册（绑定）时间、联系人姓名、打码手机号；不给完整手机号 */
    public function customers(Request $r, CentralPort $central): JsonResponse
    {
        $sid = $this->subjectId($r);
        $size = max(1, min(100, (int) $r->query('page_size', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $q = DB::table('pr_bindings')->where('subject_id', $sid)->whereIn('status', ['ACTIVE', 'ORPHAN']);
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('bound_at')->forPage($page, $size)->get();
        $companies = [];
        $users = [];
        try {
            $companies = $central->companies($rows->pluck('company_id')->map(fn ($v) => (int) $v)->all());
            $users = $central->users($rows->pluck('user_id')->filter()->map(fn ($v) => (int) $v)->all());
        } catch (Throwable) {
            // 只读库不可用：只给企业号
        }
        $items = $rows->map(function ($b) use ($companies, $users) {
            $c = $companies[(int) $b->company_id] ?? null;
            $u = $b->user_id ? ($users[(int) $b->user_id] ?? null) : null;

            return [
                'company_id' => (int) $b->company_id,
                'company_name' => $c['name'] ?? (DB::table('pd_prefs')->where('company_id', $b->company_id)->value('display_name') ?: '企业 #'.$b->company_id),
                'bound_at' => $b->bound_at,
                'contact_name' => $u['name'] ?? null,
                'contact_mobile' => Mask::mobile($u['mobile'] ?? null),
                'status' => $b->status,
                'effective' => $b->effective_at !== null,
                's' => $b->s,
            ];
        })->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $size]);
    }

    private function codeOut(int $sid): array
    {
        $code = $this->codes->activeCode($sid);
        $cur = $this->codes->current($sid);

        return [
            'subject_id' => $sid,
            'eligible' => $code !== null,
            'code' => $code,
            'url' => $code !== null ? $this->codes->url($sid) : null,
            'status' => $cur->status ?? null,
            'created_at' => $cur->created_at ?? null,
            'public_base_configured' => $this->codes->publicBase() !== null,
            'enabled' => (bool) config('referral.enabled'),
            'partner_name' => SubjectGate::displayName($sid),
            'message' => $code === null ? '当前不是有效会员（已退出 / 冻结 / 不在有效期），邀请码已停用' : null,
        ];
    }
}
