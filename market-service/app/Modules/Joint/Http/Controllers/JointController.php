<?php

namespace App\Modules\Joint\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Services\Features;
use App\Modules\Joint\Services\JointAgreements;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 联合组合协议：伙伴端（牵头方起草 / 提交 / 终止，参与方同意 / 拒绝 / 退出）、平台端（查看、强制终止） */
final class JointController extends Controller
{
    public function __construct(private readonly JointAgreements $svc) {}

    public function index(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'product_ops');
        $sid = (int) $s['subject_id'];
        $ids = DB::table('mkj_parties')->where('partner_subject_id', $sid)->distinct()->pluck('agreement_id')->all();
        $q = DB::table('mkj_agreements')->where(fn ($w) => $w->where('lead_partner_id', $sid)->orWhereIn('id', $ids ?: [0]))->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($a) => $this->svc->shape($a, false)));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->own($r, $no)[0]));
    }

    public function save(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'product_ops');
        $in = $r->validate(['bundle_product_id' => 'required|integer|min:1', 'terms' => 'nullable|string|max:5000', 'parties' => 'required|array|min:2|max:20',
            'parties.*.child_product_id' => 'required|integer|min:1', 'parties.*.share_bp' => 'required|integer|min:1|max:10000',
            'parties.*.min_net_cents' => 'nullable|integer|min:0', 'parties.*.after_sale_duty' => 'nullable|string|max:2000']);

        $this->feature((int) $in['bundle_product_id']);

        return Api::ok($this->svc->shape($this->svc->save($s, Ctx::userId($r), (int) $in['bundle_product_id'], $in)));
    }

    public function act(Request $r, string $no, string $act): JsonResponse
    {
        [$ag, $s] = $this->own($r, $no);
        $in = $r->validate(['note' => 'nullable|string|max:500', 'reason' => 'nullable|string|max:500']);
        $uid = Ctx::userId($r);
        $sid = (int) $s['subject_id'];
        in_array($act, ['submit', 'agree'], true) && $this->feature((int) $ag->bundle_product_id);
        $ag = match ($act) {
            'submit' => $this->svc->submit($ag, $s, $uid, $r->ip()),
            'agree', 'decline' => $this->svc->consent($ag, $sid, $uid, $r->ip(), $act, $in['note'] ?? null),
            'exit' => $this->svc->exitParty($ag, $sid, $uid, $r->ip(), (string) ($in['reason'] ?? '主动退出')),
            'terminate' => (int) $ag->lead_partner_id === $sid ? $this->svc->terminate($ag, '牵头方终止：'.($in['reason'] ?? ''), $uid)
                : throw MarketException::staffForbidden('只有牵头方能终止协议'),
        };

        return Api::ok($this->svc->shape($ag));
    }

    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mkj_agreements')->orderByDesc('id');
        foreach (['status', 'bundle_product_id', 'lead_partner_id'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }

        return Api::ok(Api::page($q, $r, fn ($a) => $this->svc->shape($a, false)));
    }

    public function adminShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->svc->byNo($no)));
    }

    public function adminTerminate(Request $r, string $no): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|max:500']);

        return Api::ok($this->svc->shape($this->svc->terminate($this->svc->byNo($no), '平台终止：'.$in['reason'], Ctx::userId($r))));
    }

    /** 写开关：JOINT → joint_bundle，SOLUTION → solution_bundle（退出、拒绝、终止不拦，方便收尾） */
    private function feature(int $bundleProductId): void
    {
        $kind = DB::table('mkt_products')->where('id', $bundleProductId)->value('bundle_kind');
        app(Features::class)->assert($kind === 'SOLUTION' ? 'solution_bundle' : 'joint_bundle');
    }

    /** @return array{0: object, 1: array} */
    private function own(Request $r, string $no): array
    {
        $s = Ctx::requireSeller($r, 'partner_admin', 'product_ops');
        $ag = $this->svc->byNo($no);
        if (! $this->svc->isParty($ag, (int) $s['subject_id'])) {
            throw MarketException::notFound('联合协议不存在');
        }

        return [$ag, $s];
    }
}
