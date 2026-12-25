<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\DualReview;
use App\Modules\Govern\Services\GovernSwitch;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 平台端双人审核队列：/market/admin/dual-reviews（各模块发起，任一另一位平台管理员批准 / 驳回） */
final class DualReviewController extends Controller
{
    public function __construct(private readonly DualReview $dual) {}

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkt_dual_reviews')->orderByDesc('id');
        // status=ALL 看全部（历史）；缺省只看待审
        $st = strtoupper((string) $r->query('status', 'PENDING'));
        $st !== 'ALL' && $st !== '' && $q->where('status', $st);
        $r->filled('action') && $q->where('action', $r->query('action'));
        // MKI：平台各页只看与自己相关的几类（MF2 原来前端按假设前缀筛当前页）。
        // actions=A,B 精确匹配；prefix=PRODUCT_,LISTING_ 按前缀匹配；两者同时给 = 任一命中
        $actions = array_values(array_filter(array_map('trim', explode(',', (string) $r->query('actions', '')))));
        // 前缀只收大写标识符（不做 LIKE 转义：sqlite 与 MySQL 默认转义符不同；'_' 当单字符通配在动作名里不会误命中）
        $prefixes = array_values(array_filter(array_map('trim', explode(',', strtoupper((string) $r->query('prefix', '')))), static fn ($p) => (bool) preg_match('/^[A-Z0-9_]{1,40}$/', $p)));
        if ($actions !== [] || $prefixes !== []) {
            $q->where(function ($w) use ($actions, $prefixes) {
                $actions !== [] && $w->orWhereIn('action', $actions);
                foreach ($prefixes as $p) {
                    $w->orWhere('action', 'like', $p.'%');
                }
            });
        }

        return Api::ok(Api::page($q, $r, fn ($x) => DualReview::shape($x)) + ['required_approvals' => DualReview::REQUIRED_APPROVALS]);
    }

    public function approve(Request $r, int $id): JsonResponse
    {
        $this->usable($id);

        return Api::ok($this->dual->approve($r, $id, $r->input('note')));
    }

    public function reject(Request $r, int $id): JsonResponse
    {
        $this->usable($id);
        $this->dual->reject($r, $id, $r->input('note'));

        return Api::ok(['id' => $id, 'status' => 'REJECTED']);
    }

    /** 新的「待我处理」页上线、打开开关后，商品处理单只能在那里批；开关默认关，旧页面照常 */
    private function usable(int $id): void
    {
        if (GovernSwitch::on('use_product_requests') && DB::table('mkt_dual_reviews')->where('id', $id)->whereNotNull('product_id')->exists()) {
            throw new MarketException('USE_PRODUCT_REQUESTS', '商品处理单请到「待我处理」里审批', 409);
        }
    }
}
