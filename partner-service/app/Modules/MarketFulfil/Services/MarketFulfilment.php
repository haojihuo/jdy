<?php

namespace App\Modules\MarketFulfil\Services;

use App\Modules\Coop\Services\MarketCooperations;
use App\Modules\Core\Services\Outbox;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Sandbox\Services\Upstreams;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * MS2 · MarketFulfil（契约 §5.1 P8 P9；总控补充「试装」）。只调用 Coop / Delegation / Sandbox 的现有服务，不改它们的文件。
 *   cooperation()     P8：MarketCooperations::ensure，按 market 工单号幂等
 *   delegationDraft() P9：先判委托总开关 partner.delegation_enabled（W4：createDraft 不判）→ 关着 FEATURE_DISABLED {feature:'delegation'}；
 *                     开着 → DelegationService::createDraft（customer = 买家企业，partner_subject_id = 服务方）；
 *                     服务声明的委托类型要客户勾范围（data / modify 的系统、栏目）时，createDraft 的范围校验不让建空草稿 →
 *                     登记 MANUAL：客户自己在「服务商 → 委托」新建并发送给该服务商时，按「企业 × 服务商」自动关联到这张工单。
 *   onDelegationEvent() 关联了工单的委托事件 → 投 market partner-events（type = fulfil.delegation.<事件>，带 work_order_no）
 *   trialSandbox() / destroyTrial()  试装沙箱企业：company-service 建 / 删 + users-service 沙箱标记；伪委托号 = 基数 + 本表 id；判 partner.sandbox_enabled
 */
final class MarketFulfilment
{
    public const OUTBOX_KIND = 'MARKET_FULFIL_EVENT';

    public function __construct(private readonly Outbox $outbox) {}

    public function cooperation(array $in): array
    {
        $ref = (string) $in['ref'];
        $link = DB::table('pmf_cooperation_links')->where('ref', $ref)->first();
        if ($link !== null) {
            $alive = DB::table('pd_cooperations')->where('id', $link->cooperation_id)->value('status') === 'accepted';
            if ($alive) {
                return ['cooperation_id' => (int) $link->cooperation_id, 'created' => false];
            }
        }
        $r = app(MarketCooperations::class)->ensure((int) $in['company_id'], (int) $in['subject_id'], isset($in['membership_id']) ? (int) $in['membership_id'] : null, $ref);
        DB::table('pmf_cooperation_links')->updateOrInsert(['ref' => $ref], ['cooperation_id' => $r['cooperation_id'], 'company_id' => (int) $in['company_id'],
            'subject_id' => (int) $in['subject_id'], 'order_no' => (string) $in['order_no'], 'line_no' => (int) $in['line_no'], 'created_new' => $r['created'],
            'created_at' => now(), 'updated_at' => now()]);

        return $r;
    }

    public function delegationDraft(array $in): array
    {
        if (! (bool) config('partner.delegation_enabled', false)) {
            throw PartnerException::featureDisabled('delegation');
        }
        $lineId = (int) $in['order_line_id'];
        $link = DB::table('pmf_delegation_links')->where('market_order_line_id', $lineId)->first();
        if ($link !== null) {
            return ['state' => $link->state, 'delegation_id' => $link->delegation_id !== null ? (int) $link->delegation_id : null, 'delegation_no' => $link->delegation_no];
        }
        $companyId = (int) $in['company_id'];
        $subjectId = (int) $in['subject_id'];
        $base = ['market_order_line_id' => $lineId, 'work_order_no' => (string) $in['work_order_no'], 'order_no' => (string) $in['order_no'], 'line_no' => (int) $in['line_no'],
            'company_id' => $companyId, 'subject_id' => $subjectId, 'created_at' => now(), 'updated_at' => now()];
        try {
            $d = app(DelegationService::class)->createDraft($companyId, 0, [
                'types' => (array) $in['types'], 'scope' => [], 'partner_subject_id' => $subjectId,
                'membership_id' => isset($in['membership_id']) ? (int) $in['membership_id'] : null,
                'requirement_md' => mb_substr((string) ($in['requirement_md'] ?? ''), 0, 20000),
            ]);
        } catch (PartnerException $e) {
            if ($e->errorCode !== 'VALIDATION_FAILED' || ! array_filter(array_keys((array) ($e->data['errors'] ?? [])), static fn ($k) => str_starts_with((string) $k, 'scope'))) {
                throw $e;
            }
            DB::table('pmf_delegation_links')->insertOrIgnore($base + ['state' => 'MANUAL']);

            return ['state' => 'MANUAL', 'delegation_id' => null, 'delegation_no' => null];
        }
        DB::table('pmf_delegation_links')->insertOrIgnore($base + ['state' => 'DRAFT', 'delegation_id' => (int) $d->id, 'delegation_no' => (string) $d->no]);

        return ['state' => 'DRAFT', 'delegation_id' => (int) $d->id, 'delegation_no' => (string) $d->no];
    }

    /** PartnerEvents delegation.*：关联了市场工单的转给 market */
    public function onDelegationEvent(string $type, array $p, string $uid): void
    {
        $did = (int) ($p['delegation_id'] ?? 0);
        if ($did <= 0) {
            return;
        }
        $link = DB::table('pmf_delegation_links')->where('delegation_id', $did)->first();
        if ($link === null && in_array($type, ['delegation.created', 'delegation.accepted'], true)) {
            $link = $this->attachManual($did);
        }
        if ($link === null) {
            return;
        }
        $event = substr($type, strlen('delegation.'));
        $this->outbox->enqueue(self::OUTBOX_KIND, 'pmf:'.$uid, ['event_uid' => 'pmf:'.$uid, 'type' => 'fulfil.delegation.'.$event, 'work_order_no' => $link->work_order_no,
            'order_no' => $link->order_no, 'line_no' => (int) $link->line_no, 'delegation_id' => $did, 'delegation_no' => (string) ($p['delegation_no'] ?? $link->delegation_no),
            'occurred_at' => (string) ($p['occurred_at'] ?? now()->toIso8601String())], 0);
    }

    /** MANUAL：客户自己新建的、发给同一服务商的委托 → 关联到最早一张未关联的工单 */
    private function attachManual(int $delegationId): ?object
    {
        $d = DB::table('dlg_delegations')->where('id', $delegationId)->first(['id', 'no', 'customer_company_id', 'partner_subject_id']);
        if ($d === null) {
            return null;
        }
        $link = DB::table('pmf_delegation_links')->where('company_id', $d->customer_company_id)->where('subject_id', $d->partner_subject_id)->where('state', 'MANUAL')
            ->whereNull('delegation_id')->orderBy('id')->first();
        if ($link === null) {
            return null;
        }
        $n = DB::table('pmf_delegation_links')->where('id', $link->id)->whereNull('delegation_id')->update(['delegation_id' => $delegationId, 'delegation_no' => $d->no, 'updated_at' => now()]);

        return $n === 1 ? DB::table('pmf_delegation_links')->where('id', $link->id)->first() : null;
    }

    public static function deliver(array $payload): void
    {
        $token = (string) config('market_fulfil.market.token');
        if ($token === '') {
            Log::warning('market_fulfil.market_not_configured', ['event_uid' => $payload['event_uid'] ?? null]);

            return;
        }
        $res = Http::timeout((int) config('market_fulfil.market.timeout', 5))->acceptJson()->withHeaders(['X-Market-Internal-Token' => $token, 'X-Service-Name' => 'partner-service'])
            ->post(config('market_fulfil.market.url').'/api/v1/internal/market/partner-events', ['events' => [$payload]]);
        if (! $res->successful()) {
            throw new RuntimeException('market partner-events HTTP '.$res->status());
        }
    }

    // ───────────────────────── 试装沙箱 ─────────────────────────

    public function trialSandbox(array $in): array
    {
        if (! (bool) config('partner.sandbox_enabled', false)) {
            throw PartnerException::featureDisabled('sandbox');
        }
        $no = (string) $in['trial_no'];
        DB::table('pmf_trial_sandboxes')->insertOrIgnore(['trial_no' => $no, 'origin_company_id' => (int) $in['origin_company_id'], 'product_id' => $in['product_id'] ?? null,
            'state' => 'CREATING', 'expires_at' => $in['expires_at'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('pmf_trial_sandboxes')->where('trial_no', $no)->first();
        if ($row->state === 'DESTROYED') {
            throw PartnerException::stateConflict('DESTROYED', ['CREATING', 'READY'], '演示环境已销毁');
        }
        if ($row->state === 'READY' && $row->sandbox_company_id) {
            return ['sandbox_company_id' => (int) $row->sandbox_company_id];
        }
        $pseudo = (int) config('market_fulfil.trial_delegation_base', 8000000000) + (int) $row->id;
        $up = app(Upstreams::class);
        try {
            $sid = (int) $row->sandbox_company_id;
            if ($sid <= 0) {
                $c = $up->createSandboxCompany((int) $row->origin_company_id, $pseudo, 'DEMO-'.$no);
                $sid = (int) ($c['sandbox_company_id'] ?? 0);
                if ($sid <= 0) {
                    throw PartnerException::upstream('company', '沙箱企业没有建成');
                }
                DB::table('pmf_trial_sandboxes')->where('id', $row->id)->update(['sandbox_company_id' => $sid, 'updated_at' => now()]);
            }
            $up->markUsersSandbox($sid, $pseudo);
        } catch (Throwable $e) {
            DB::table('pmf_trial_sandboxes')->where('id', $row->id)->update(['state' => 'FAILED', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
            throw $e instanceof PartnerException ? $e : PartnerException::upstream('sandbox', '建演示沙箱失败');
        }
        DB::table('pmf_trial_sandboxes')->where('id', $row->id)->update(['state' => 'READY', 'error' => null, 'updated_at' => now()]);

        return ['sandbox_company_id' => $sid];
    }

    public function destroyTrial(string $no): array
    {
        $row = DB::table('pmf_trial_sandboxes')->where('trial_no', $no)->first() ?? throw new PartnerException('NOT_FOUND', '演示环境不存在', 404);
        if ($row->state !== 'DESTROYED' && $row->sandbox_company_id) {
            $up = app(Upstreams::class);
            $up->destroySandboxCompany((int) $row->sandbox_company_id);
            foreach (['unmarkUsersSandbox' => 'users', 'revokeSandboxGrant' => 'installer'] as $m => $svc) {
                try {
                    $up->{$m}((int) $row->sandbox_company_id);
                } catch (Throwable $e) {
                    Log::warning('market_fulfil.trial_cleanup_failed', ['trial_no' => $no, 'service' => $svc, 'error' => $e->getMessage()]);
                }
            }
        }
        DB::table('pmf_trial_sandboxes')->where('id', $row->id)->update(['state' => 'DESTROYED', 'destroyed_at' => now(), 'updated_at' => now()]);

        return ['trial_no' => $no, 'state' => 'DESTROYED'];
    }
}
