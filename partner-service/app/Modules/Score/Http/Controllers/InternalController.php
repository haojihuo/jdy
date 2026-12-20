<?php

namespace App\Modules\Score\Http\Controllers;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Score\Services\Relations;
use App\Modules\Score\Services\ScoreQuery;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 内部接口（/api/v1/internal/partner/*，X-Partner-Internal-Token） */
class InternalController
{
    /** GET /scores?subject_ids=1,2,3（也认 partner_ids） */
    public function scores(Request $r, ScoreQuery $q): JsonResponse
    {
        $ids = array_filter(array_map('intval', explode(',', (string) ($r->input('subject_ids') ?? $r->input('partner_ids', '')))));
        if ($ids === [] || count($ids) > 500) {
            throw PartnerException::validation(['subject_ids' => ['1–500 个主体 id，逗号分隔']]);
        }

        return Api::ok($q->batch($ids));
    }

    /** POST /eligibility/check {subject_id|partner_id, membership_id?, action} */
    public function eligibility(Request $r, ScoreQuery $q): JsonResponse
    {
        $sid = (int) ($r->input('subject_id') ?? $r->input('partner_id', 0));
        $action = (string) $r->input('action', '');
        if ($sid <= 0 || $action === '') {
            throw PartnerException::validation(['subject_id' => ['subject_id 与 action 必填']]);
        }

        return Api::ok($q->eligibility($sid, $r->input('membership_id') ? (int) $r->input('membership_id') : null, $action));
    }

    public function relationCheck(Request $r, Relations $rel): JsonResponse
    {
        $a = (int) $r->input('company_a');
        $b = (int) $r->input('company_b');
        if ($a <= 0 || $b <= 0) {
            throw PartnerException::validation(['company_a' => ['company_a、company_b 必填']]);
        }

        return Api::ok($rel->check($a, $b));
    }

    public function renewalDiscount(Request $r, ScoreQuery $q): JsonResponse
    {
        return Api::ok($q->renewalDiscount((int) $r->input('membership_id')));
    }

    /** P4 §8.3 的批量投递口：转成 A 的事件入口（event_uid 幂等） */
    public function facts(Request $r): JsonResponse
    {
        $events = (array) $r->input('events', []);
        if ($events === [] || count($events) > 100) {
            throw PartnerException::validation(['events' => ['1–100 条']]);
        }
        $out = [];
        foreach ($events as $e) {
            $uid = (string) ($e['event_uid'] ?? '');
            $name = (string) ($e['event_name'] ?? '');
            if ($uid === '' || $name === '') {
                $out[] = ['event_uid' => $uid, 'status' => 'INVALID'];

                continue;
            }
            $payload = (array) ($e['payload'] ?? []) + array_diff_key($e, ['payload' => 1]);
            $new = PartnerEvents::emit($name, $payload, $uid, (string) $r->attributes->get('service', 'external'), $e['occurred_at'] ?? null);
            $out[] = ['event_uid' => $uid, 'status' => $new ? 'ACCEPTED' : 'DUPLICATE'];
        }

        return Api::ok(['results' => $out]);
    }

    /** 关联识别信号（只收哈希）：{items:[{company_id, kind, hash, day?}]} */
    public function signals(Request $r, Relations $rel): JsonResponse
    {
        $n = 0;
        foreach (array_slice((array) $r->input('items', []), 0, 500) as $it) {
            $rel->signal((int) ($it['company_id'] ?? 0), (string) ($it['kind'] ?? ''), (string) ($it['hash'] ?? ''), $it['day'] ?? null);
            $n++;
        }

        return Api::ok(['accepted' => $n]);
    }
}
