<?php

namespace App\Modules\Trial\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Trial\Services\Trials;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 试装：企业管理员发起 / 查看 / 提前结束；平台查看 / 强制销毁 */
final class TrialController extends Controller
{
    public function __construct(private readonly Trials $svc) {}

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkd_trials')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($t) => $this->svc->shape($t)));
    }

    public function store(Request $r): JsonResponse
    {
        Ctx::requireAdmin($r);
        $in = $r->validate(['product_id' => 'required|integer|min:1']);

        return Api::ok($this->svc->shape($this->svc->create(Ctx::companyId($r), Ctx::userId($r), (int) $in['product_id'])));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->own($r, $no)));
    }

    public function end(Request $r, string $no): JsonResponse
    {
        Ctx::requireAdmin($r);

        return Api::ok($this->svc->shape($this->svc->end($this->own($r, $no), '发起人提前结束')));
    }

    public function adminIndex(Request $r): JsonResponse
    {
        $q = DB::table('mkd_trials')->orderByDesc('id');
        foreach (['status', 'company_id', 'product_id'] as $k) {
            $r->filled($k) && $q->where($k, $r->query($k));
        }

        return Api::ok(Api::page($q, $r, fn ($t) => $this->svc->shape($t)));
    }

    public function adminEnd(Request $r, string $no): JsonResponse
    {
        return Api::ok($this->svc->shape($this->svc->end($this->svc->byNo($no), '平台销毁')));
    }

    private function own(Request $r, string $no): object
    {
        $t = $this->svc->byNo($no);
        if ((int) $t->company_id !== Ctx::companyId($r)) {
            throw MarketException::notFound('试装不存在');
        }

        return $t;
    }
}
