<?php

namespace App\Modules\Score\Listeners;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Score\Services\Models;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\Relations;
use App\Modules\Score\Services\Reviews;
use App\Modules\Score\Services\ScoreEngine;
use App\Modules\Score\Services\ScoreEvents;
use App\Modules\Score\Services\ServiceLinks;
use App\Modules\Score\Support\S;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 订阅所有 PartnerEvent（A 的进程内事件，外部服务经 /internal/partner/events 也走这里），做三件事：
 *   1. 规范化成 ps_facts（指标原料）；
 *   2. 维护 ps_service_links（投诉资格、评价触发、有效客户）与待评价任务；
 *   3. 按「事件类型.trigger_event」写即时奖惩（平台可配，Z9）。
 * 事件名以 P4 §9 + 契约 §4 为准；D、F 实际发的名字（如 coop.response_timeout、delegation.delivery_overdue）一并兼容。
 * 幂等：所有写入都以事件 uid 派生的键去重，A 重派也安全。
 */
class EventIngest
{
    /** MB：市场滚动指标的扣分阈值（样本数下限、质量退款率 10%、安装失败率 20%，按万分比） */
    private const MARKET_RATE_MIN_SAMPLES = 10;

    private const MARKET_REFUND_RATE_BP = 1000;

    private const MARKET_INSTALL_FAIL_BP = 2000;

    /** 本模块自己发出的结果事件，不再回灌 */
    private const OUTPUT = ['partner.score.*', 'partner.band.*', 'partner.review.*', 'partner.tag.*', 'partner.suggestion.*', 'partner.penalty.*', 'partner.complaint.*'];

    public function __construct(
        private readonly ScoreEngine $engine,
        private readonly ScoreEvents $events,
        private readonly Models $models,
        private readonly Reviews $reviews,
        private readonly Relations $relations,
    ) {}

    public function handle(PartnerEvent $e): void
    {
        foreach (self::OUTPUT as $p) {
            if (Str::is($p, $e->type)) {
                return;
            }
        }
        $p = $e->payload;
        $at = S::parse($p['occurred_at'] ?? $e->occurredAt) ?? S::now();
        // K 包：F 的 delegation.overdue 只带 deadline_at，没有 overdue_days——按截止时间折算（用于扣分档位与原因文案）
        if (in_array($e->type, ['delegation.overdue', 'delegation.delivery_overdue'], true) && ! isset($p['overdue_days']) && ! empty($p['deadline_at'])) {
            $deadline = S::parse((string) $p['deadline_at']);
            $p['overdue_days'] = $deadline !== null ? max(0, (int) floor(($at->getTimestamp() - $deadline->getTimestamp()) / 86400)) : 0;
        }

        // 不需要伙伴主体的事件
        if ($e->type === 'billing.order_paid' && ($p['ref_type'] ?? '') === PenaltyBills::REF_TYPE) {
            app(PenaltyBills::class)->onArrearsPaid((string) ($p['ref_id'] ?? ''));

            return;
        }
        // Y：billing 冲正回调（执行器已落库时幂等跳过；别的路径冲正的这里补落）
        if ($e->type === 'billing.penalty_reversed') {
            app(PenaltyBills::class)->onReversed((string) ($p['order_no'] ?? ''), (array) ($p['penalty'] ?? []));

            return;
        }
        if ($e->type === 'risk.signal' || isset($p['ip_hash']) || isset($p['device_hash'])) {
            $this->signals($p);
            if ($e->type === 'risk.signal') {
                return;
            }
        }

        $sid = $this->subjectId($p);
        if ($sid === null) {
            return;
        }
        $mid = isset($p['membership_id']) ? (int) $p['membership_id'] : null;
        $m = $this->events->resolveMembership($sid, $mid, isset($p['role_code']) ? (string) $p['role_code'] : (isset($p['role_type_code']) ? (string) $p['role_type_code'] : null));
        $client = isset($p['client_company_id']) ? (int) $p['client_company_id'] : (isset($p['company_id']) && ! str_starts_with($e->type, 'membership.') && ! str_starts_with($e->type, 'partner.') ? (int) $p['company_id'] : null);
        $triggers = [$e->type];

        switch ($e->type) {
            case 'partner.role.activated':
            case 'membership.activated':
                if ($m) {
                    $this->engine->init($m);
                }
                break;

            case 'coop.responded':
                $req = (string) ($p['request_id'] ?? $p['ref_id'] ?? '');
                if (($p['first_response'] ?? true) !== false && $req !== '') {
                    $this->fact("resp_ontime:$req", $sid, $m, $client, 'RESP_ONTIME', 'cooperation', $req, ! empty($p['within_sla']) ? 100 : 0, $at);
                    if (isset($p['response_minutes'])) {
                        $this->fact("resp_min:$req", $sid, $m, $client, 'RESP_MINUTES', 'cooperation', $req, (float) $p['response_minutes'], $at);
                    }
                    $this->fact("resp_reject:$req", $sid, $m, $client, 'RESP_REJECT', 'cooperation', $req, strtoupper((string) ($p['result'] ?? '')) === 'REJECT' ? 100 : 0, $at);
                }
                break;

            case 'coop.request_expired':
            case 'coop.response_timeout':
                $req = (string) ($p['request_id'] ?? $p['cooperation_id'] ?? $p['ref_id'] ?? '');
                if ($req !== '') {
                    $this->fact("resp_ontime:$req", $sid, $m, $client, 'RESP_ONTIME', 'cooperation', $req, 0, $at);
                }
                break;

            case 'coop.established':
            case 'coop.accepted':
                if ($client) {
                    ServiceLinks::upsert($sid, $m?->id, $m?->role_type_code, $client, 'COOP', (string) ($p['coop_id'] ?? $p['ref_id']), 'ACTIVE', S::parse($p['start_at'] ?? null) ?? $at);
                }
                break;

            case 'coop.renewed':
                $this->fact('coop_renew:'.$e->uid, $sid, $m, $client, 'COOP_RENEW', 'cooperation', (string) ($p['coop_id'] ?? $p['ref_id'] ?? ''), 100, $at);
                break;

            case 'coop.ended':
                $coopId = (string) ($p['coop_id'] ?? $p['ref_id'] ?? '');
                if ($client && $coopId !== '') {
                    $linkId = ServiceLinks::upsert($sid, $m?->id, $m?->role_type_code, $client, 'COOP', $coopId, 'ENDED', S::parse($p['start_at'] ?? null), S::parse($p['end_at'] ?? null) ?? $at);
                    DB::table('ps_service_links')->where('id', $linkId)->update(['status' => 'ENDED', 'ended_at' => S::parse($p['end_at'] ?? null) ?? $at]);
                    $this->reviews->openTask(DB::table('ps_service_links')->where('id', $linkId)->first(), 'COOP_END', $coopId);
                    $this->fact("coop_renew:end:$coopId", $sid, $m, $client, 'COOP_RENEW', 'cooperation', $coopId, 0, $at);
                    $byCompany = in_array(strtolower((string) ($p['ended_by_side'] ?? '')), ['company', 'enterprise'], true);
                    $this->fact("coop_churn:$coopId", $sid, $m, $client, 'COOP_CHURN', 'cooperation', $coopId, $byCompany ? 100 : 0, $at);
                }
                break;

            case 'coop.dispute_resolved':
                if (in_array(strtoupper((string) ($p['result'] ?? '')), ['PARTNER', 'PARTNER_FAULT', 'PARTNER_RESPONSIBLE'], true)) {
                    $triggers[] = 'coop.dispute_partner_fault';
                }
                break;

            case 'report.resolved':
                // D.md：举报处理结果只有 DEDUCT 才扣分；WARN/NO_OUTREACH/DELIST 等由 D 自己执行处置，不重复扣分（UPHELD 兼容旧名）
                if (in_array(strtoupper((string) ($p['result_code'] ?? $p['result'] ?? '')), ['DEDUCT', 'UPHELD'], true)) {
                    $triggers[] = 'report.upheld';
                }
                break;

            case 'chat.first_replied':
                if (isset($p['work_minutes'])) {
                    $this->fact('chat_first:'.($p['session_id'] ?? $e->uid), $sid, $m, $client, 'CHAT_FIRST_REPLY', 'conversation', (string) ($p['session_id'] ?? ''), (float) $p['work_minutes'], $at);
                }
                break;

            case 'chat.session_stats':
                if (isset($p['coop_id'], $p['rounds'])) {
                    DB::table('ps_service_links')->where('ref_type', 'COOP')->where('ref_id', (string) $p['coop_id'])->update(['chat_rounds' => (int) $p['rounds'], 'updated_at' => now()]);
                }
                break;

            case 'delegation.created':
            case 'delegation.confirmed':
            case 'delegation.accepted':
            case 'delegation.submitted':
            case 'delegation.reviewed':
            case 'delegation.submission_rejected':
            case 'delegation.completed':
            case 'delegation.terminated':
            case 'delegation.delivery_overdue':
            case 'delegation.overdue':
                $triggers = array_merge($triggers, $this->delegation($e, $sid, $m, $client, $at));
                break;

            case 'delegation.build_published':
                $this->fact('build:'.$sid.':'.($p['schema_hash'] ?? $e->uid), $sid, $m, $client, 'BUILD_PUBLISHED', (string) ($p['object_type'] ?? 'object'), (string) ($p['schema_hash'] ?? $p['object_id'] ?? $e->uid), 1, $at);
                break;

            // K 包（以 F 实际发出的为准）：F 发布成功发的是 delegation.published {system_ids, form_ids}，没有 build_published。
            // 每个发布到生产的表单（没有表单时按系统）记一条搭建量，键按「委托 + 对象」幂等，同一委托重发布不重复计。
            case 'delegation.published':
                $did = (string) ($p['delegation_id'] ?? $p['ref_id'] ?? '');
                $objs = array_map(fn ($id) => ['form', (string) $id], (array) ($p['form_ids'] ?? []));
                if ($objs === []) {
                    $objs = array_map(fn ($id) => ['system', (string) $id], (array) ($p['system_ids'] ?? []));
                }
                foreach ($objs as [$type, $oid]) {
                    $this->fact('build:'.$sid.':dlg:'.$did.':'.$type.':'.$oid, $sid, $m, $client, 'BUILD_PUBLISHED', $type, $oid, 1, $at);
                }
                break;

            case 'partner.fee.paid':
                $this->fact('fee:'.$e->uid, $sid, $m, null, 'FEE_STATUS', 'fee', (string) ($p['period'] ?? ''), 100, $at);
                break;

            case 'partner.fee.overdue':
            case 'membership.fee_overdue':
                $days = (int) ($p['overdue_days'] ?? 0);
                $this->fact('fee:'.$e->uid, $sid, $m, null, 'FEE_STATUS', 'fee', (string) ($p['period'] ?? ''), $days > 15 ? 0 : 60, $at);
                break;

            case 'fin.partner_deposit.changed':
                $ok = (int) ($p['balance_cents'] ?? 0) >= (int) ($p['required_cents'] ?? 0);
                $this->fact('deposit:'.$e->uid, $sid, $m, null, 'DEPOSIT_STATUS', 'deposit', null, $ok ? 100 : 50, $at);
                break;

            case 'partner.cert.added':
                $this->fact('cert_add:'.$e->uid, $sid, $m, null, 'CERT_ADDED', 'cert', (string) ($p['cert_type'] ?? $e->uid), 1, $at);
                $this->fact('cert:'.$e->uid, $sid, $m, null, 'CERT_STATUS', 'cert', null, 100, $at);
                break;
            case 'partner.cert.expiring':
                $this->fact('cert:'.$e->uid, $sid, $m, null, 'CERT_STATUS', 'cert', null, 70, $at);
                break;
            case 'partner.cert.expired':
            case 'qualification.expired':
                $this->fact('cert:'.$e->uid, $sid, $m, null, 'CERT_STATUS', 'cert', null, 0, $at);
                break;

            // MB · 应用市场（M2 §6.2 的 16 个事件，market 经 /internal/partner/events 投；P4 原有的 listed/delisted 保留）
            case 'market.product.listed':
            case 'market.product.delisted':
                if (isset($p['listed_count'])) {
                    $this->fact('mkt:'.$e->uid, $sid, $m, null, 'MARKET_LISTED_COUNT', 'product', isset($p['product_id']) ? (string) $p['product_id'] : null, (float) $p['listed_count'], $at);
                }
                // 只有「首次上架」加分：同一商品下架后再上架（first=false）不重复加；自主下架不扣分
                if ($e->type === 'market.product.delisted' || ($p['first'] ?? true) === false) {
                    $triggers = [];
                }
                break;
            case 'market.product.force_delisted':
                if (isset($p['listed_count'])) {
                    $this->fact('mkt:'.$e->uid, $sid, $m, null, 'MARKET_LISTED_COUNT', 'product', isset($p['product_id']) ? (string) $p['product_id'] : null, (float) $p['listed_count'], $at);
                }
                // 违规级别 SEVERE / CRITICAL → 严重档；其他（含没带）按一般档
                $triggers[] = in_array(strtoupper((string) ($p['level'] ?? $p['violation_level'] ?? '')), ['SEVERE', 'CRITICAL'], true)
                    ? 'market.product.force_delisted.severe' : 'market.product.force_delisted.general';
                break;
            case 'market.review.rejected':
                // 只有安全类原因（脚本、数据残留、恶意外联）扣分，其他驳回只计数
                $this->fact('mkt_reject:'.$e->uid, $sid, $m, null, 'MARKET_REVIEW_REJECTED', 'product', isset($p['product_id']) ? (string) $p['product_id'] : null, 1, $at);
                if (! empty($p['security']) || in_array(strtoupper((string) ($p['reason_group'] ?? '')), ['SECURITY'], true)) {
                    $triggers[] = 'market.review.rejected.security';
                }
                break;
            case 'market.rating.submitted':
                if (isset($p['stars'])) {
                    $this->fact('mkt_rating:'.($p['review_id'] ?? $e->uid), $sid, $m, isset($p['buyer_company_id']) ? (int) $p['buyer_company_id'] : null, 'MARKET_RATING', 'product', isset($p['product_id']) ? (string) $p['product_id'] : null, (float) $p['stars'], $at);
                }
                break;
            case 'market.refund_rate':
            case 'market.refund_rate.daily':
                // market 每天都按伙伴投近 30 天滚动值（MA Reports 发的是 market.refund_rate，契约写的 .daily，两个都认）；样本够且超阈值才合成扣分触发
                $this->fact('mkt_refund_rate:'.$e->uid, $sid, $m, null, 'MARKET_REFUND_RATE', 'market', null, (int) ($p['rate_bp'] ?? 0) / 100, $at);
                if ((int) ($p['lines'] ?? 0) >= self::MARKET_RATE_MIN_SAMPLES && (int) ($p['rate_bp'] ?? 0) >= self::MARKET_REFUND_RATE_BP) {
                    $triggers[] = 'market.refund_rate.exceeded';
                }
                break;
            case 'market.install.failed_rate':
            case 'market.install.failed_rate.daily':
                $this->fact('mkt_install_fail:'.$e->uid, $sid, $m, null, 'MARKET_INSTALL_FAILED_RATE', 'market', null, (int) ($p['rate_bp'] ?? 0) / 100, $at);
                if ((int) ($p['tasks'] ?? 0) >= self::MARKET_RATE_MIN_SAMPLES && (int) ($p['rate_bp'] ?? 0) >= self::MARKET_INSTALL_FAIL_BP) {
                    $triggers[] = 'market.install.failed_rate.exceeded';
                }
                break;
            case 'market.version.released':
                // 同一商品的版本只在首发之后才算「持续维护」（首版随 listed 已加分）
                if ((int) ($p['version_seq'] ?? 2) < 2) {
                    $triggers = [];
                }
                break;
            case 'order.completed':
            case 'market.order.completed':
                $this->fact('mkt_order:'.($p['order_no'] ?? $e->uid).':'.($p['line_no'] ?? 0), $sid, $m, isset($p['buyer_company_id']) ? (int) $p['buyer_company_id'] : null, 'MARKET_ORDER', 'order', (string) ($p['order_no'] ?? ''), 1, $at);
                break;
            case 'fin.order.paid':
                // 付费转化：需要投递方带上归因到的伙伴（partner_id / subject_id）；退款用负数冲回
                $this->fact('paid:'.$e->uid, $sid, $m, $client, 'PAID_CONVERSION', 'order', (string) ($p['order_no'] ?? ''), (int) ($p['amount_cents'] ?? 0) / 100, $at);
                break;
            case 'fin.refund.succeeded':
                $this->fact('paid:'.$e->uid, $sid, $m, $client, 'PAID_CONVERSION', 'refund', (string) ($p['order_no'] ?? ''), -1 * (int) ($p['amount_cents'] ?? 0) / 100, $at);
                break;

            case 'partner.engineer.certified':
                $this->fact('cert_add:'.$e->uid, $sid, $m, null, 'CERT_ADDED', 'engineer', (string) ($p['user_id'] ?? $e->uid), 1, $at);
                break;

            case 'membership.exit_requested':
                if ($m) {
                    app(PenaltyBills::class)->registerExitObligations((int) $m->id, $sid);
                }
                break;
        }

        $this->triggerEvents($e, $triggers, $sid, $m, $p, $at);
    }

    /** 委托事件（F）。@return list<string> 合成的触发名 */
    private function delegation(PartnerEvent $e, int $sid, ?object $m, ?int $client, $at): array
    {
        $p = $e->payload;
        $did = (string) ($p['delegation_id'] ?? $p['ref_id'] ?? '');
        if ($did === '') {
            return [];
        }
        $out = [];
        $link = DB::table('ps_service_links')->where('ref_type', 'DELEGATION')->where('ref_id', $did)->first();
        if ($link === null && $client) {
            ServiceLinks::upsert($sid, $m?->id, $m?->role_type_code, $client, 'DELEGATION', $did, 'ACTIVE', $at, null, isset($p['contact_user_id']) ? (int) $p['contact_user_id'] : null);
            $link = DB::table('ps_service_links')->where('ref_type', 'DELEGATION')->where('ref_id', $did)->first();
        }
        $round = (int) ($p['round'] ?? 1);
        switch ($e->type) {
            case 'delegation.accepted':
            case 'delegation.confirmed':
                // P5 的 accepted = 伙伴接受（带响应时长）；P4 的 accepted = 企业审核通过生效。按载荷区分
                // K 包：F 的 delegation.confirmed（伙伴接受）带的是 response_seconds，不是 response_minutes
                if (isset($p['response_minutes']) || ($e->type === 'delegation.confirmed' && isset($p['response_seconds']))) {
                    $min = isset($p['response_minutes']) ? (float) $p['response_minutes'] : round((float) $p['response_seconds'] / 60, 2);
                    $this->fact("deleg_confirm:$did", $sid, $m, $client, 'DELEG_CONFIRM_MIN', 'delegation', $did, $min, $at);
                    break;
                }
                if ($e->type === 'delegation.accepted') {
                    $this->completed($did, $sid, $m, $client, $link, $at);
                }
                break;
            case 'delegation.submitted':
                if ($link && $this->fact("deleg_sub:$did:$round", $sid, $m, $client, 'DELEG_SUBMIT', 'delegation', $did, 1, $at)) {
                    DB::table('ps_service_links')->where('id', $link->id)->increment('submissions');
                }
                break;
            case 'delegation.reviewed':
            case 'delegation.submission_rejected':
                $rejected = $e->type === 'delegation.submission_rejected' || strtoupper((string) ($p['result'] ?? '')) === 'REJECT';
                if ($rejected && $round >= 3) {
                    $out[] = 'delegation.rejected_3';
                }
                if (! $rejected) {
                    $this->fact("deleg_pass1:$did", $sid, $m, $client, 'DELEG_FIRST_PASS', 'delegation', $did, $round <= 1 ? 100 : 0, $at);
                    $this->fact("deleg_rejects:$did", $sid, $m, $client, 'DELEG_REJECTS', 'delegation', $did, max(0, $round - 1), $at);
                }
                if ($link && (int) $link->submissions < $round) {
                    DB::table('ps_service_links')->where('id', $link->id)->update(['submissions' => $round]);
                }
                break;
            case 'delegation.completed':
                $this->completed($did, $sid, $m, $client, $link, $at);
                break;
            case 'delegation.terminated':
                if ($link) {
                    DB::table('ps_service_links')->where('id', $link->id)->update(['status' => 'ENDED', 'ended_at' => $at, 'updated_at' => now()]);
                }
                break;
            case 'delegation.delivery_overdue':
            case 'delegation.overdue':
                $this->fact("deleg_overdue:$did", $sid, $m, $client, 'DELEG_OVERDUE_MARK', 'delegation', $did, 1, $at);
                break;
        }

        return $out;
    }

    private function completed(string $did, int $sid, ?object $m, ?int $client, ?object $link, $at): void
    {
        $overdue = DB::table('ps_facts')->where('event_uid', "deleg_overdue:$did")->exists();
        $this->fact("deleg_ontime:$did", $sid, $m, $client, 'DELEG_ONTIME', 'delegation', $did, $overdue ? 0 : 100, $at);
        if ($link) {
            DB::table('ps_service_links')->where('id', $link->id)->update(['status' => 'ENDED', 'ended_at' => $at, 'updated_at' => now()]);
            $this->reviews->openTask(DB::table('ps_service_links')->where('id', $link->id)->first(), 'DELEGATION', $did);
        }
    }

    /** 写即时奖惩：所有 trigger_event 命中的事件类型 */
    private function triggerEvents(PartnerEvent $e, array $triggers, int $sid, ?object $m, array $p, $at): void
    {
        $roleCode = $m->role_type_code ?? (string) (DB::table('pt_memberships')->where('subject_id', $sid)->value('role_type_code') ?? '*');
        $types = $this->models->eventTypes($this->models->active((string) $roleCode));
        foreach ($types as $code => $t) {
            if (! $t['enabled'] || empty($t['trigger_event'])) {
                continue;
            }
            $names = array_map('trim', explode('|', (string) $t['trigger_event']));
            foreach ($triggers as $trig) {
                if (! in_array($trig, $names, true)) {
                    continue;
                }
                $opt = ['ref_type' => $p['ref_type'] ?? null, 'ref_id' => $p['ref_id'] ?? null, 'occurred_at' => $at,
                    'reason' => $this->reasonText($trig, $p)];
                $uid = $code.':'.$e->uid;
                // 委托逾期：首次 −2，此后每逾期 7 天再 −1，单委托最多 −5（P4 §1.5）
                if ($code === 'DELEG_OVERDUE') {
                    $did = (string) ($p['delegation_id'] ?? $p['ref_id'] ?? '');
                    if (! empty($p['extension_agreed'])) {
                        continue 2;
                    }
                    $k = intdiv(max(0, (int) ($p['overdue_days'] ?? 0)), 7);
                    $uid = $code.':'.$did.':'.$k;
                    $used = (float) DB::table('ps_score_events')->where('type_code', $code)->where('source_ref_id', $did)->sum(DB::raw('ABS(points)'));
                    $opt['points'] = $k === 0 ? (float) $t['points'] : (float) $t['points'] / 2;
                    if ($used + abs($opt['points']) > 5) {
                        $opt['points'] = -max(0, 5 - $used);
                    }
                    $opt['ref_type'] = 'delegation';
                    $opt['ref_id'] = $did;
                }
                $this->events->record($uid, $sid, $m, $code, $opt);
                break;
            }
        }
    }

    private function reasonText(string $trigger, array $p): string
    {
        return match ($trigger) {
            'coop.response_overdue' => '合作请求超过答复时限未答复',
            'coop.request_expired' => '合作请求超时未答复，已自动关闭',
            'lead.first_contact_overdue' => '新客线索超时未首次联系',
            'lead.claim_unfollowed' => '领取的线索超时未跟进',
            'delegation.delivery_overdue', 'delegation.overdue' => '委托逾期未交付（逾期 '.(int) ($p['overdue_days'] ?? 0).' 天）',
            'delegation.rejected_3' => '同一委托被驳回第 '.(int) ($p['round'] ?? 3).' 次',
            'penalty.executed' => '违约账单 '.($p['bill_no'] ?? '').' 已执行',
            'review.praise' => '企业 5 星推荐',
            default => $trigger,
        };
    }

    private function fact(string $key, int $sid, ?object $m, ?int $client, string $type, ?string $refType, ?string $refId, float $value, $at): bool
    {
        $partnerCompany = DB::table('pt_subjects')->where('id', $sid)->value('company_id');
        $w = $client && $partnerCompany ? ($this->relations->relatedWeights((int) $partnerCompany)[$client] ?? 1.0) : 1.0;

        return DB::table('ps_facts')->insertOrIgnore([
            'event_uid' => mb_substr($key, 0, 160), 'subject_id' => $sid, 'membership_id' => $m?->id, 'client_company_id' => $client,
            'fact_type' => $type, 'ref_type' => $refType, 'ref_id' => $refId, 'value' => $value,
            'counted' => $w > 0, 'discount_reason' => $w > 0 ? null : 'RELATED', 'occurred_at' => $at, 'created_at' => now(),
        ]) > 0;
    }

    private function subjectId(array $p): ?int
    {
        foreach (['subject_id', 'partner_id', 'partner_subject_id'] as $k) {
            if (! empty($p[$k])) {
                return (int) $p[$k];
            }
        }
        if (! empty($p['membership_id'])) {
            $sid = DB::table('pt_memberships')->where('id', (int) $p['membership_id'])->value('subject_id');
            if ($sid) {
                return (int) $sid;
            }
        }
        if (! empty($p['partner_company_id'])) {
            $s = app(PartnerDirectory::class)->subjectByCompany((int) $p['partner_company_id']);

            return $s ? (int) $s['id'] : null;
        }

        return null;
    }

    private function signals(array $p): void
    {
        $cid = (int) ($p['company_id'] ?? 0);
        if ($cid <= 0) {
            return;
        }
        if (isset($p['kind'], $p['hash'])) {
            $this->relations->signal($cid, (string) $p['kind'], (string) $p['hash'], isset($p['day']) ? (string) $p['day'] : null);
        }
        foreach (['ip_hash' => 'IP', 'device_hash' => 'DEVICE', 'phone_hash' => 'PHONE'] as $k => $kind) {
            if (! empty($p[$k])) {
                $this->relations->signal($cid, $kind, (string) $p[$k], isset($p['day']) ? (string) $p['day'] : null);
            }
        }
    }
}
