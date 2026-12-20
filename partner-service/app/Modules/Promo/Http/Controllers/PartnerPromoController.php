<?php

namespace App\Modules\Promo\Http\Controllers;

use App\Http\Middleware\PartnerContext;
use App\Modules\Promo\Ports\PartnerSource;
use App\Modules\Promo\Ports\ReferralPort;
use App\Modules\Promo\Renders\PartnerSettings;
use App\Modules\Promo\Renders\RenderService;
use App\Modules\Promo\Renders\SignedLinks;
use App\Modules\Promo\Support\PromoGate;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 合作伙伴中心「推广」页（partner-center_promo）的接口：/api/v1/partner/promo/**（partner.web）。
 * 只认网关可信头里的企业 → 服务商主体；所有查询都按主体过滤，A 服务商看不到也下载不了 B 的视频。
 * 团队里任何角色都能看和生成；推广设置只有伙伴管理员（PARTNER_ADMIN / 超管）能改。
 */
final class PartnerPromoController extends Controller
{
    public function __construct(
        private readonly RenderService $renders,
        private readonly PartnerSettings $settings,
        private readonly PartnerSource $partners,
        private readonly ReferralPort $referral,
    ) {}

    public function overview(Request $r): JsonResponse
    {
        [$sid] = $this->ctx($r);
        $roles = $this->partners->workingRoles($sid);
        $code = $this->referral->activeCode($sid);

        return Api::ok([
            'eligible' => $roles !== [],
            'referral' => ['ready' => $this->referral->ready(), 'code' => $code, 'url' => $code ? $this->referral->url($sid) : null],
            'settings' => $this->settings->get($sid),
            'daily' => ['limit' => (int) config('promo.daily_limit'), 'used' => $this->renders->usedToday($sid)],
            'retention_days' => (int) config('promo.retention_days'),
            'can_edit_settings' => $this->isAdmin($r),
        ]);
    }

    public function templates(Request $r): JsonResponse
    {
        [$sid] = $this->ctx($r);
        $mine = DB::table('pv_renders')->where('subject_id', $sid)->orderByDesc('id')->get(['id', 'template_id', 'status'])->groupBy('template_id');
        $out = [];
        foreach ($this->renders->templatesFor($sid, $r->only(['category', 'aspect'])) as $t) {
            $last = ($mine[$t->id] ?? collect())->first();
            $out[] = [
                'id' => (int) $t->id, 'title' => $t->title, 'category' => $t->category, 'aspect' => $t->aspect,
                'duration' => $t->duration !== null ? (float) $t->duration : null, 'version' => (int) $t->listed_version,
                'cover' => ($t->cover_key || $t->preview_key) ? SignedLinks::make('cover', (int) $t->id, 0, 3600) : null,
                'my_last_render' => $last ? ['id' => (int) $last->id, 'status' => $last->status] : null,
            ];
        }
        $cats = DB::table('pv_templates')->where('status', 'LISTED')->distinct()->orderBy('category')->pluck('category')->all();

        return Api::ok(['items' => $out, 'categories' => $cats]);
    }

    public function generate(Request $r, int $id): JsonResponse
    {
        [$sid, $companyId, $userId] = $this->ctx($r);
        $res = $this->renders->generate($sid, $companyId, $userId, $id);

        return Api::ok(['render' => $this->renders->shape($res['render']), 'reused' => $res['reused'],
            'daily' => ['limit' => (int) config('promo.daily_limit'), 'used' => $this->renders->usedToday($sid)]], $res['reused'] ? '已有相同内容的视频，直接复用' : '已提交生成');
    }

    public function renders(Request $r): JsonResponse
    {
        [$sid] = $this->ctx($r);

        return Api::ok(['items' => $this->renders->listFor($sid)]);
    }

    public function render(Request $r, int $id): JsonResponse
    {
        [$sid] = $this->ctx($r);
        $row = DB::table('pv_renders')->where('id', $id)->where('subject_id', $sid)->first();
        if (! $row) {
            throw new PartnerException('NOT_FOUND', '视频不存在', 404);
        }

        return Api::ok($this->renders->shape($row));
    }

    public function downloadLink(Request $r, int $id): JsonResponse
    {
        [$sid] = $this->ctx($r);
        if ($this->partners->workingRoles($sid) === []) {
            throw new PartnerException('PROMO_NOT_ELIGIBLE', '会员身份已失效，推广视频不能再下载', 403);
        }

        return Api::ok($this->renders->downloadLink($sid, $id));
    }

    public function getSettings(Request $r): JsonResponse
    {
        [$sid] = $this->ctx($r);

        return Api::ok($this->settings->get($sid));
    }

    public function saveSettings(Request $r): JsonResponse
    {
        [$sid, , $userId] = $this->ctx($r);
        PartnerContext::requireStaff($r, 'PARTNER_ADMIN');

        return Api::ok($this->settings->save($sid, (array) $r->only(['phone', 'contact', 'city']), $userId));
    }

    /** 漏斗：扫码 → 票据 → 注册 → 建企业 → 绑定 → 有效客户（PR 的 ReferralStats::funnel；PR 未交付时全 0） */
    public function funnel(Request $r): JsonResponse
    {
        [$sid] = $this->ctx($r);
        $from = (string) $r->query('from', now()->subDays(29)->toDateString());
        $to = (string) $r->query('to', now()->toDateString());
        $s = $r->query('s');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
            throw PartnerException::validation(['from' => ['日期格式 YYYY-MM-DD，且开始不晚于结束']]);
        }
        if ($s !== null && $s !== '' && ! preg_match('/^[a-z0-9]{6}$/', (string) $s)) {
            throw PartnerException::validation(['s' => ['素材短号是 6 位小写字母或数字']]);
        }
        $s = ($s === null || $s === '') ? null : (string) $s;
        // 按素材查时只能查自己的素材
        if ($s !== null && ! DB::table('pv_renders')->where('subject_id', $sid)->where('s', $s)->exists()) {
            throw new PartnerException('NOT_FOUND', '素材不存在', 404);
        }

        return Api::ok(['from' => $from, 'to' => $to, 's' => $s, 'ready' => $this->referral->ready(), 'funnel' => $this->referral->funnel($sid, $from, $to, $s)]);
    }

    /** @return array{0:int, 1:int, 2:int} [subject_id, company_id, user_id] */
    private function ctx(Request $r): array
    {
        PromoGate::assertEnabled();
        $subject = PartnerContext::requireSubject($r);
        PartnerContext::requireStaff($r);

        return [(int) $subject['id'], (int) $r->attributes->get('company_id', 0), (int) $r->attributes->get('user_id', 0)];
    }

    private function isAdmin(Request $r): bool
    {
        $roles = (array) $r->attributes->get('partner_staff_roles', []);

        return in_array('SUPER_ADMIN', $roles, true) || in_array('PARTNER_ADMIN', $roles, true);
    }
}
