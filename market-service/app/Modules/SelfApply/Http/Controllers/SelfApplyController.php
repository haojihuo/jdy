<?php

namespace App\Modules\SelfApply\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Contracts\SellerWhitelist;
use App\Modules\SelfApply\Services\Applications;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

final class SelfApplyController extends Controller
{
    public function __construct(private readonly Applications $svc) {}

    /** 伙伴：我的申请 + 是否已有资格 */
    public function mine(Request $r, SellerWhitelist $wl): JsonResponse
    {
        $s = Ctx::requireSeller($r);
        $rows = DB::table('mky_applications')->where('subject_id', (int) $s['subject_id'])->orderByDesc('id')->limit(20)->get()->map(fn ($a) => $this->svc->shape($a))->all();

        return Api::ok(['whitelisted' => $wl->contains((int) $s['subject_id']), 'applications' => $rows]);
    }

    public function store(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin');
        $in = $r->validate(['contact_name' => 'required|string|max:64', 'contact_phone' => 'required|string|max:32', 'intro' => 'required|string|max:5000',
            'product_types' => 'required|array|min:1|max:6', 'product_types.*' => 'string|in:'.implode(',', Applications::TYPES), 'samples' => 'nullable|array|max:20',
            'samples.*' => 'string|max:500', 'qualifications' => 'nullable|array|max:20', 'qualifications.*' => 'string|max:64']);

        return Api::ok($this->svc->shape($this->svc->submit($s, Ctx::companyId($r), Ctx::userId($r), $in)));
    }

    public function withdraw(Request $r, string $no): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'partner_admin');
        $a = $this->svc->byNo($no);
        if ((int) $a->subject_id !== (int) $s['subject_id']) {
            throw MarketException::notFound('申请不存在');
        }

        return Api::ok($this->svc->shape($this->svc->withdraw($a)));
    }

    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mky_applications')->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($a) => $this->svc->shape($a)));
    }

    public function adminShow(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->svc->byNo($no)));
    }

    public function review(Request $r, string $no): JsonResponse
    {
        $in = $r->validate(['decision' => 'required|string|in:approve,reject', 'note' => 'nullable|string|max:500']);

        return Api::ok($this->svc->shape($this->svc->review($this->svc->byNo($no), Ctx::userId($r), $in['decision'], $in['note'] ?? null)));
    }
}
