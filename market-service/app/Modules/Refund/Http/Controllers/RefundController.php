<?php

namespace App\Modules\Refund\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Core\Services\DualReview;
use App\Modules\Refund\Services\RefundPolicy;
use App\Modules\Refund\Services\RefundPrep;
use App\Modules\Refund\Services\RefundSwitches;
use App\Modules\Refund\Services\RefundTerms;
use App\Modules\Refund\Services\SpecialRefunds;
use App\Modules\Refund\Services\Unavailable;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 退款规则（契约 69 §7）：企业端看「能不能退」和规则原文；平台端管开关、特批、卸载进度 */
final class RefundController extends Controller
{
    // ---------- 企业端 ----------
    public function policy(Request $r, string $no, RefundPolicy $policy): JsonResponse
    {
        Ctx::requireFinance($r);
        $o = DB::table('mkt_orders')->where('order_no', $no)->where('company_id', Ctx::companyId($r))->first() ?? throw MarketException::orderNotFound();

        return Api::ok($policy->forOrder($o));
    }

    public function terms(): JsonResponse
    {
        return Api::ok(RefundTerms::current());
    }

    // ---------- 平台端 ----------
    public function switches(): JsonResponse
    {
        return Api::ok(['items' => RefundSwitches::all(), 'effective_at' => DB::table('mkt_settings')->where('key', 'refund_rules.effective_at')->value('value')]);
    }

    public function setSwitch(Request $r, DualReview $dual): JsonResponse
    {
        $in = $r->validate(['category' => 'required|string|in:'.implode(',', array_keys(RefundSwitches::CATEGORIES)), 'on' => 'required|boolean', 'reason' => 'required|string|max:500']);
        $from = RefundSwitches::on($in['category']);
        if (in_array($in['category'], RefundSwitches::LOCKED, true) || $from === (bool) $in['on']) {
            throw MarketException::validation(['category' => [$from === (bool) $in['on'] ? '开关已经是这个状态' : '这个开关不能改']]);
        }

        return Api::ok(['review_id' => $dual->request($r, 'REFUND_SWITCH', 'refund_switch', $in['category'], ['category' => $in['category'], 'from' => $from, 'to' => (bool) $in['on']], $in['reason'])]);
    }

    public function specials(Request $r): JsonResponse
    {
        $q = DB::table('mka_special_refunds')->orderByDesc('id');
        foreach (['status', 'reason_code', 'order_no', 'company_id'] as $f) {
            $r->filled($f) && $q->where($f, $r->query($f));
        }

        return Api::ok(Api::page($q, $r, fn ($s) => SpecialRefunds::shape($s)));
    }

    public function special(int $id, SpecialRefunds $svc, RefundPrep $prep): JsonResponse
    {
        $s = $svc->get($id);
        $f = $s->refund_key ? DB::table('mkt_refunds')->where('refund_key', $s->refund_key)->first() : null;

        return Api::ok(SpecialRefunds::shape($s) + ['refund' => $f !== null ? $this->prepShape($f, $prep) : null,
            'can_withdraw' => $s->status === 'PAYING' && $f !== null && $f->status === 'PENDING' && $f->sent_at === null]); // 只看钱送没送；卸没卸掉东西，点的时候再问安装服务
    }

    public function withdrawSpecial(Request $r, int $id, SpecialRefunds $svc): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|min:2|max:500']);

        return Api::ok($svc->withdraw($r, $id, trim($in['reason'])));
    }

    public function createSpecial(Request $r, SpecialRefunds $svc): JsonResponse
    {
        $in = $r->validate(['order_no' => 'required|string|max:32', 'lines' => 'required|array|min:1|max:50', 'lines.*.line_no' => 'required|integer|min:1', 'lines.*.amount_cents' => 'required|integer|min:1',
            'mode' => 'required|in:'.implode(',', SpecialRefunds::MODES), 'reason_code' => 'required|in:'.implode(',', array_keys(SpecialRefunds::REASONS)), 'reason' => 'required|string|max:500',
            'internal_note' => 'nullable|string|max:2000', 'evidence_note' => 'nullable|string|max:1000', 'evidence' => 'nullable|array|max:9', 'responsible' => 'required|in:PARTNER,PLATFORM']);

        return Api::ok($svc->request($r, $in, Ctx::userId($r)));
    }

    public function summary(Request $r, SpecialRefunds $svc): JsonResponse
    {
        return Api::ok($svc->summary($r->validate(['month' => ['required', 'regex:/^20\d\d-(0[1-9]|1[0-2])$/']])['month']));
    }

    public function prep(int $id, RefundPrep $prep): JsonResponse
    {
        return Api::ok($this->prepShape($prep->find($id), $prep));
    }

    /** 财务审批页用：待审的退款各有什么要提醒的（商品已恢复可装、卸载卡在哪）。没有要说的不返回 */
    public function notes(Request $r, RefundPrep $prep, Unavailable $gone): JsonResponse
    {
        $keys = $r->validate(['refund_keys' => 'required|array|min:1|max:100', 'refund_keys.*' => 'required|string|max:128'])['refund_keys'];
        $out = [];
        foreach (DB::table('mkt_refunds')->whereIn('refund_key', $keys)->whereNotIn('status', ['SUCCESS', 'REJECTED', 'FAILED'])->get() as $f) {
            $x = [];
            if ($f->category === 'unavailable' && ($back = $gone->restored((string) $f->order_no, array_column(Clock::decode($f->lines), 'line_no')))['titles'] !== []) {
                $x['restored'] = ['titles' => $back['titles'], 'text' => '商品已恢复可装：「'.implode('」「', $back['titles']).'」。客户是在装不了的时候申请的，可以批准退款；也可以先联系客户，问要不要改成安装。客户要安装的，请驳回，授权会恢复'];
            }
            if (($stuck = RefundPrep::stuck($f, $prep->prep($f))) !== null) {
                $x['stuck'] = $stuck;
            }
            $x !== [] && $out[] = ['id' => (int) $f->id, 'refund_key' => $f->refund_key, 'phase' => $f->phase] + $x;
        }

        return Api::ok(['items' => $out]);
    }

    public function cleanRetry(Request $r, int $id, RefundPrep $prep, AuditLogger $audit): JsonResponse
    {
        $f = $prep->retryClean($id);
        $audit->log($r, 'refund.clean_retry', 'refund', $id, null, ['phase' => $f->phase]);

        return Api::ok($this->prepShape($f, $prep));
    }

    private function prepShape(object $f, RefundPrep $prep): array
    {
        $p = $prep->prep($f);

        return ['id' => (int) $f->id, 'refund_key' => $f->refund_key, 'order_no' => $f->order_no, 'category' => $f->category, 'status' => $f->status, 'amount_cents' => (int) $f->amount_cents, 'phase' => $f->phase,
            'blocked' => $p['blocked'], 'stuck' => RefundPrep::stuck($f, $p), 'license_ids' => array_map('intval', array_keys($p['licenses'])), 'installs' => array_map(static fn ($iid, $x) => ['installation_id' => (string) $iid, 'task_id' => $x['task'], 'tries' => $x['tries']], array_keys($p['installs']), $p['installs'])];
    }
}
