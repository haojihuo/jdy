<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use Illuminate\Support\Facades\DB;

/**
 * 举报与拉黑（P3 §5）。
 *  - 举报带证据快照（消息前后 20 条 / 邀约 / 主页），快照保存 3 年；
 *  - 一周内被 3 家不同企业举报或拉黑 → 自动暂停该伙伴主动联系（打 A 的 OUTREACH_BLOCKED 标记）并进人工复核；
 *  - 同一企业 30 天内举报被驳回 3 次 → 之后的举报进低优先级；
 *  - 平台处理结果：驳回 / 警告 / 扣分（事件给 E）/ 限制主动联系 N 天 / 下架名录 N 天 / 提请清退（事件给 A）。
 */
final class ReportService
{
    public const RESULTS = ['REJECT', 'WARN', 'DEDUCT', 'NO_OUTREACH', 'DELIST', 'EXPEL_PROPOSAL'];

    public function __construct(private PartnerPort $partners)
    {
    }

    /** @param array<string, mixed> $d */
    public function file(Ctx $ctx, array $d): array
    {
        $type = (string) ($d['target_type'] ?? '');
        $tid = (int) ($d['target_id'] ?? 0);
        $cat = (string) ($d['category'] ?? '');
        if (! DB::table('pd_dicts')->where('kind', 'report_category')->where('code', $cat)->exists()) {
            throw CoopException::invalid(['category' => ['请选择举报类型']]);
        }
        $chat = app(ChatService::class);
        $subjectId = null;
        $companyId = null;
        $side = null;
        $evidence = [];
        switch ($type) {
            case 'message':
                $m = DB::table('pd_messages')->find($tid);
                if (! $m) {
                    throw CoopException::notFound();
                }
                $conv = $chat->conv((int) $m->conversation_id);
                $side = $chat->sideOf($ctx, $conv);
                if ($m->sender_side === $side) {
                    throw CoopException::rule('OWN_MESSAGE', '不能举报自己发的消息');
                }
                $subjectId = (int) $conv->subject_id;
                $companyId = (int) $conv->company_id;
                $evidence = $chat->snapshotAround($tid);
                break;
            case 'outreach':
                $o = DB::table('pd_outreaches')->find($tid);
                if (! $o || (int) $o->company_id !== $ctx->companyId) {
                    throw CoopException::notFound();
                }
                $side = 'company';
                $subjectId = (int) $o->subject_id;
                $companyId = (int) $o->company_id;
                $evidence = ['outreach' => (array) $o, 'messages' => $o->conversation_id ? DB::table('pd_messages')->where('conversation_id', $o->conversation_id)->orderBy('id')->limit(50)->get()->map(fn ($x) => (array) $x)->all() : []];
                break;
            case 'partner':
                $l = DB::table('pd_listings')->where('subject_id', $tid)->first();
                if (! $l) {
                    throw CoopException::notFound();
                }
                $side = 'company';
                $subjectId = $tid;
                $companyId = $ctx->companyId;
                $p = DB::table('pd_profiles')->where('subject_id', $tid)->first();
                $evidence = ['listing' => (array) $l, 'live_version' => $p && $p->live_version_id ? (array) DB::table('pd_profile_versions')->find($p->live_version_id) : null];
                break;
            case 'company':
                // 伙伴举报企业：必须有过往来
                $sid = $ctx->requirePartnerCoop();
                if (! DB::table('pd_conversations')->where('subject_id', $sid)->where('company_id', $tid)->exists()) {
                    throw CoopException::notFound();
                }
                $side = 'partner';
                $subjectId = $sid;
                $companyId = $tid;
                $evidence = ['conversations' => DB::table('pd_conversations')->where('subject_id', $sid)->where('company_id', $tid)->pluck('id')->all()];
                break;
            default:
                throw CoopException::invalid(['target_type' => ['举报对象不对']]);
        }
        if ($side === 'company') {
            $ctx->requireCompanyManage();
        }
        $rejected = DB::table('pd_reports')->where('reporter_company_id', $ctx->companyId)->where('status', 'rejected')->where('handled_at', '>=', Clock::now()->subDays(30))->count();
        $id = DB::table('pd_reports')->insertGetId([
            'reporter_side' => $side, 'reporter_company_id' => $ctx->companyId, 'reporter_user_id' => $ctx->userId, 'target_type' => $type, 'target_id' => $tid,
            'subject_id' => $side === 'company' ? $subjectId : null, 'company_id' => $side === 'partner' ? $companyId : null,
            'category' => $cat, 'description' => mb_substr((string) ($d['description'] ?? ''), 0, 1000),
            'evidence_json' => json_encode($evidence, JSON_UNESCAPED_UNICODE), 'status' => 'pending', 'low_priority' => $rejected >= 3,
            'evidence_purge_at' => Clock::now()->addYears(Cfg::int('report_evidence_years')), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($side === 'company' && $subjectId) {
            Bus::emit('report.filed', 'report.filed:'.$id, $subjectId, null, $ctx->companyId, 'report', $id, ['target' => $type, 'category' => $cat]);
            $this->checkAutoRestrict($subjectId);
        }
        foreach (config('coop.platform_company_ids') as $pc) {
            app(NotifyPort::class)->todo('coop.report', (int) $pc, null, '新的举报待处理', config('coop.links.admin_coop').'?tab=reports&id='.$id, Clock::now()->addDays(3)->format('Y-m-d H:i:s'), 'coop:report:'.$id);
        }

        return ['id' => $id];
    }

    /** 拉黑（企业拉黑伙伴 / 伙伴拉黑企业）：对方不能邀约、发起合作，未成立合作的会话只读；已生效的合作不受影响 */
    public function block(Ctx $ctx, string $side, int $companyId, int $subjectId): array
    {
        DB::table('pd_blocks')->insertOrIgnore(['company_id' => $companyId, 'subject_id' => $subjectId, 'blocker_side' => $side, 'created_by' => $ctx->userId,
            'created_at' => now(), 'updated_at' => now()]);
        $chat = app(ChatService::class);
        foreach (DB::table('pd_conversations')->where('company_id', $companyId)->where('subject_id', $subjectId)->whereIn('status', ['restricted', 'open'])->get() as $c) {
            $coop = $c->type === 'cooperation' ? DB::table('pd_cooperations')->find($c->ref_id) : null;
            if (! $coop || $coop->accepted_at === null) {
                $chat->setStatus((int) $c->id, 'readonly');
            }
        }
        // 企业拉黑时，还在途的邀约一起关闭
        foreach (DB::table('pd_outreaches')->where('company_id', $companyId)->where('subject_id', $subjectId)->whereIn('status', ['pending', 'intent'])->get() as $o) {
            DB::table('pd_outreaches')->where('id', $o->id)->update(['status' => 'blocked', 'decided_at' => now(), 'updated_at' => now()]);
            app(PoolService::class)->releaseClaimOf($o, 'blocked');
        }
        if ($side === 'company') {
            $this->checkAutoRestrict($subjectId);
        }

        return ['blocked' => true];
    }

    public function unblock(Ctx $ctx, string $side, int $companyId, int $subjectId): array
    {
        DB::table('pd_blocks')->where(['company_id' => $companyId, 'subject_id' => $subjectId, 'blocker_side' => $side])->delete();

        return ['blocked' => false];
    }

    public function blocksFor(Ctx $ctx, string $side): array
    {
        $coop = app(CoopService::class);
        $rows = $side === 'company'
            ? DB::table('pd_blocks')->where('company_id', $ctx->companyId)->where('blocker_side', 'company')->get()
            : DB::table('pd_blocks')->where('subject_id', $ctx->requirePartnerCoop())->where('blocker_side', 'partner')->get();

        return ['items' => $rows->map(fn ($b) => ['id' => (int) $b->id, 'subject_id' => (int) $b->subject_id,
            'name' => $side === 'company' ? $coop->partnerName((int) $b->subject_id) : $coop->companyName((int) $b->company_id),
            'company_id' => $side === 'partner' ? (int) $b->company_id : null, 'created_at' => $b->created_at])->all()];
    }

    /** 一周内 ≥ N 家不同企业举报或拉黑 → 暂停主动联系，平台待办复核 */
    private function checkAutoRestrict(int $subjectId): void
    {
        $since = Clock::now()->subDays(7);
        $companies = DB::table('pd_reports')->where('subject_id', $subjectId)->where('reporter_side', 'company')->where('created_at', '>=', $since)->pluck('reporter_company_id')
            ->merge(DB::table('pd_blocks')->where('subject_id', $subjectId)->where('blocker_side', 'company')->where('created_at', '>=', $since)->pluck('company_id'))
            ->unique()->count();
        if ($companies < Cfg::int('report_auto_threshold')) {
            return;
        }
        if (DB::table('pd_holds')->where('subject_id', $subjectId)->where('kind', 'NO_OUTREACH')->where('ref', 'auto')->where('until', '>', now())->exists()) {
            return;
        }
        DB::table('pd_holds')->insert(['subject_id' => $subjectId, 'kind' => 'NO_OUTREACH', 'until' => Clock::now()->addYears(10), 'reason' => '一周内被多家企业举报或拉黑，待人工复核',
            'ref' => 'auto', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($this->partners->memberships($subjectId) as $m) {
            try {
                $this->partners->setFlag((int) $m['id'], 'OUTREACH_BLOCKED', true, '一周内被 '.$companies.' 家企业举报或拉黑（D 自动暂停主动联系）');
            } catch (\Throwable $e) {
                report($e);
            }
        }
        foreach (config('coop.platform_company_ids') as $pc) {
            app(NotifyPort::class)->todo('coop.auto_restrict', (int) $pc, null, '伙伴被自动暂停主动联系，请复核', config('coop.links.admin_coop').'?tab=reports&subject='.$subjectId, null, 'coop:auto-restrict:'.$subjectId);
        }
    }

    public function adminList(array $q): array
    {
        $qb = DB::table('pd_reports');
        if (! empty($q['status'])) {
            $qb->where('status', (string) $q['status']);
        }
        $coop = app(CoopService::class);

        return ['items' => $qb->orderBy('low_priority')->orderByDesc('id')->limit(300)->get()->map(fn ($r) => array_merge((array) $r, [
            'evidence' => json_decode((string) $r->evidence_json, true), 'evidence_json' => null,
            'partner_name' => $r->subject_id ? $coop->partnerName((int) $r->subject_id) : null,
            'reporter_name' => $coop->companyName((int) $r->reporter_company_id),
            // 关联会话（平台「看对话」入口；查看正文另记审计）
            'conversation_id' => match ($r->target_type) {
                'message' => DB::table('pd_messages')->where('id', $r->target_id)->value('conversation_id'),
                'outreach' => DB::table('pd_outreaches')->where('id', $r->target_id)->value('conversation_id'),
                default => null,
            },
        ]))->all()];
    }

    public function resolve(int $id, string $result, ?int $days, string $note, int $adminId): array
    {
        if (! in_array($result, self::RESULTS, true)) {
            throw CoopException::invalid(['result_code' => ['处理结果不对']]);
        }
        if (in_array($result, ['NO_OUTREACH', 'DELIST'], true) && (! $days || $days < 1)) {
            throw CoopException::invalid(['days' => ['请填写天数']]);
        }

        return DB::transaction(function () use ($id, $result, $days, $note, $adminId) {
            $r = DB::table('pd_reports')->where('id', $id)->lockForUpdate()->first();
            if (! $r) {
                throw CoopException::notFound();
            }
            if ($r->status !== 'pending') {
                throw CoopException::state($r->status, ['pending']);
            }
            DB::table('pd_reports')->where('id', $id)->update(['status' => $result === 'REJECT' ? 'rejected' : 'resolved', 'result_code' => $result, 'result_days' => $days,
                'result_note' => mb_substr($note, 0, 500), 'handled_by' => $adminId, 'handled_at' => now(), 'updated_at' => now()]);
            $sid = $r->subject_id ? (int) $r->subject_id : null;
            if ($sid && in_array($result, ['NO_OUTREACH', 'DELIST'], true)) {
                DB::table('pd_holds')->insert(['subject_id' => $sid, 'kind' => $result, 'until' => Clock::now()->addDays((int) $days), 'reason' => '举报处理：'.mb_substr($note, 0, 200),
                    'ref' => 'report:'.$id, 'created_at' => now(), 'updated_at' => now()]);
                if ($result === 'DELIST') {
                    app(DirectoryService::class)->recompute($sid);
                }
            }
            if ($sid) {
                Bus::emit('report.resolved', 'report.resolved:'.$id, $sid, null, (int) $r->reporter_company_id, 'report', $id, [
                    'target' => $r->target_type, 'category' => $r->category, 'result_code' => $result, 'days' => $days,
                ]);
                if ($result === 'EXPEL_PROPOSAL') {
                    Bus::emit('coop.expel_proposed', 'coop.expel_proposed:'.$id, $sid, null, null, 'report', $id, ['note' => $note]);
                }
                if ($result !== 'REJECT') {
                    Bus::toPartner($sid, null, 'coop.report_result', ['report_id' => $id, 'result_code' => $result, 'days' => $days], ['inbox']);
                }
            }
            app(NotifyPort::class)->notify('coop.report_handled', [['company_id' => (int) $r->reporter_company_id, 'user_id' => (int) $r->reporter_user_id]],
                ['report_id' => $id, 'result_code' => $result], ['inbox']);
            app(NotifyPort::class)->resolveTodo('coop:report:'.$id);

            return ['id' => $id, 'status' => $result === 'REJECT' ? 'rejected' : 'resolved'];
        });
    }

    /** 平台解除自动暂停（复核通过） */
    public function liftAutoRestrict(int $subjectId, int $adminId): void
    {
        DB::table('pd_holds')->where('subject_id', $subjectId)->where('kind', 'NO_OUTREACH')->where('ref', 'auto')->update(['until' => now(), 'updated_at' => now()]);
        foreach ($this->partners->memberships($subjectId) as $m) {
            try {
                $this->partners->setFlag((int) $m['id'], 'OUTREACH_BLOCKED', false, '平台复核解除', $adminId);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        app(NotifyPort::class)->resolveTodo('coop:auto-restrict:'.$subjectId);
    }
}
