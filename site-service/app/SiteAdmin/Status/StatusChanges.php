<?php

namespace App\SiteAdmin\Status;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteAdmin\Support\AdminJson;
use App\SiteAdmin\Support\OpsStepUp;
use App\SiteAdmin\Support\SiteBridge;
use Illuminate\Support\Facades\DB;

/**
 * 下线 / 恢复双审单（L3；X4 同形接口，product/admin-handoff/X4-双审组件.md §1.2 的 8 条规则逐条做到）：
 *   1. 提交人不能复核自己的（user_id / 员工号 / Y1 SameStaff）→ 403 TWO_PERSON_REQUIRED
 *   2. 拒绝必须写原因 → 422 REASON_REQUIRED
 *   3. 撤回只能本人 → 403 NOT_REQUESTER
 *   4. 不是 pending → 409 CHANGE_NOT_PENDING；不存在 → 404 CHANGE_NOT_FOUND
 *   5. 同一站点同时只能有一张 pending → 409 CHANGE_PENDING；复核时站点状态指纹变了 → 409 STALE_VERSION（单子保持 pending）
 *   6. 复核前站点照旧；approve 与落地（S1 SiteLifecycle）同一事务
 *   7. 四个动作都写审计（SiteAudit → log-service，side=platform，level 3，客户「平台操作记录」可见）
 *   8. 错误体 {code, message}
 * 发起与复核都要 2FA（OpsStepUp）；待审超过 site_admin.change_ttl_hours 自动作废（列表时顺手标 expired）。
 */
final class StatusChanges
{
    public const ACTIONS = ['offline' => '下线', 'restore' => '恢复'];

    public function __construct(private readonly SiteBridge $bridge) {}

    public static function baseState(Site $site): string
    {
        return ($site->offline ? 'off' : 'on').'|'.$site->status.'|'.(int) $site->published_version_id.'|'.($site->maintenance ? 'm' : '-');
    }

    /** @return array<string, mixed> ReviewChange */
    public function submit(Site $site, string $action, string $reason, SiteActor $actor, ?string $name, ?int $staffId): array
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new SiteException(422, 'VALIDATION_FAILED', '动作只能是下线（offline）或恢复（restore）');
        }
        $reason = AdminJson::text($reason);
        if (mb_strlen($reason) < 4) {
            throw new SiteException(422, 'REASON_REQUIRED', '请写明原因（4–500 字）');
        }
        if ($action === 'offline' && $site->offline) {
            throw new SiteException(409, 'SITE_ALREADY_OFFLINE', '站点已经是下线状态');
        }
        if ($action === 'restore' && ! $site->offline) {
            throw new SiteException(409, 'SITE_NOT_OFFLINE', '站点没有被平台下线，无需恢复');
        }
        OpsStepUp::assertStaff(null, $actor->userId);

        $id = DB::transaction(function () use ($site, $action, $reason, $actor, $name, $staffId): int {
            $this->expireOld();
            $busy = DB::table('site_admin_changes')->where('site_id', $site->id)->where('status', 'pending')->lockForUpdate()->exists();
            if ($busy) {
                throw new SiteException(409, 'CHANGE_PENDING', '这个站点已有一张待复核的下线 / 恢复单，请先处理');
            }

            return (int) DB::table('site_admin_changes')->insertGetId([
                'site_id' => $site->id,
                'company_id' => $site->company_id,
                'action' => $action,
                'status' => 'pending',
                'reason' => $reason,
                'base_state' => self::baseState($site),
                'requested_by' => $actor->userId,
                'requested_by_staff_id' => $staffId,
                'requested_by_name' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        SiteAudit::record($actor, 'admin.'.$action.'.change_submit', $site, ['change_id' => $id, 'reason' => $reason], 'success', 3);

        return $this->present($this->row($id), $actor->userId, $staffId);
    }

    /** @return array{items: list<array<string, mixed>>, pending_count: int} */
    public function list(string $status, int $limit, ?int $siteId, int $viewerUserId, ?int $viewerStaffId): array
    {
        $this->expireOld();
        $q = DB::table('site_admin_changes');
        if ($status === 'pending') {
            $q->where('status', 'pending');
        } elseif ($status === 'history') {
            $q->where('status', '!=', 'pending');
        }
        if ($siteId !== null && $siteId > 0) {
            $q->where('site_id', $siteId);
        }
        $rows = $q->orderByDesc('id')->limit(min(200, max(1, $limit)))->get();
        $pendingQ = DB::table('site_admin_changes')->where('status', 'pending');
        if ($siteId !== null && $siteId > 0) {
            $pendingQ->where('site_id', $siteId);
        }

        return [
            'items' => $rows->map(fn ($r) => $this->present($r, $viewerUserId, $viewerStaffId))->all(),
            'pending_count' => (int) $pendingQ->count(),
        ];
    }

    public function pendingForSite(int $siteId): ?array
    {
        $r = DB::table('site_admin_changes')->where('site_id', $siteId)->where('status', 'pending')->orderByDesc('id')->first();

        return $r === null ? null : $this->present($r, 0, null);
    }

    /** @return array<string, mixed> */
    public function approve(int $id, SiteActor $actor, ?string $name, ?int $staffId, string $note): array
    {
        $note = AdminJson::text($note);
        $result = DB::transaction(function () use ($id, $actor, $name, $staffId, $note): array {
            $c = DB::table('site_admin_changes')->where('id', $id)->lockForUpdate()->first();
            $this->assertPending($c);
            if (OpsStepUp::samePerson((int) $c->requested_by, $c->requested_by_staff_id !== null ? (int) $c->requested_by_staff_id : null, $actor->userId, $staffId)) {
                throw new SiteException(403, 'TWO_PERSON_REQUIRED', '不能复核自己提交的单子，请另一位平台员工复核');
            }
            OpsStepUp::assertStaff((int) $c->requested_by, $actor->userId);
            /** @var Site|null $site */
            $site = Site::query()->whereKey($c->site_id)->lockForUpdate()->first();
            if ($site === null) {
                throw new SiteException(404, 'SITE_NOT_FOUND', '站点已不存在');
            }
            if (self::baseState($site) !== (string) $c->base_state) {
                throw new SiteException(409, 'STALE_VERSION', '提交后站点状态已经变了，请拒绝这张单后由提交人重新发起');
            }
            if ($c->action === 'offline') {
                $this->bridge->takeOffline($site, (string) $c->reason, $actor);
                $msg = '已下线';
            } else {
                $this->bridge->restore($site, (string) $c->reason, $actor);
                $msg = '已恢复';
            }
            DB::table('site_admin_changes')->where('id', $id)->update([
                'status' => 'approved',
                'reviewed_by' => $actor->userId,
                'reviewed_by_staff_id' => $staffId,
                'reviewed_by_name' => $name,
                'reviewed_at' => now(),
                'review_note' => $note !== '' ? $note : null,
                'result' => $msg,
                'updated_at' => now(),
            ]);

            return [$site, $c, $msg];
        });
        [$site, $c, $msg] = $result;
        SiteAudit::record($actor, 'admin.'.$c->action.'.change_approve', $site, ['change_id' => $id, 'reason' => (string) $c->reason, 'result' => $msg], 'success', 3);

        return $this->present($this->row($id), $actor->userId, $staffId);
    }

    /** @return array<string, mixed> */
    public function reject(int $id, SiteActor $actor, ?string $name, ?int $staffId, string $reason): array
    {
        $reason = AdminJson::text($reason);
        if ($reason === '') {
            throw new SiteException(422, 'REASON_REQUIRED', '拒绝必须写原因');
        }
        $c = DB::transaction(function () use ($id, $actor, $name, $staffId, $reason) {
            $c = DB::table('site_admin_changes')->where('id', $id)->lockForUpdate()->first();
            $this->assertPending($c);
            DB::table('site_admin_changes')->where('id', $id)->update([
                'status' => 'rejected', 'reviewed_by' => $actor->userId, 'reviewed_by_staff_id' => $staffId, 'reviewed_by_name' => $name,
                'reviewed_at' => now(), 'review_note' => $reason, 'updated_at' => now(),
            ]);

            return $c;
        });
        SiteAudit::record($actor, 'admin.'.$c->action.'.change_reject', Site::query()->find($c->site_id), ['change_id' => $id, 'reason' => $reason], 'success', 3);

        return $this->present($this->row($id), $actor->userId, $staffId);
    }

    /** @return array<string, mixed> */
    public function withdraw(int $id, SiteActor $actor, ?int $staffId, string $reason): array
    {
        $reason = AdminJson::text($reason);
        $c = DB::transaction(function () use ($id, $actor, $staffId, $reason) {
            $c = DB::table('site_admin_changes')->where('id', $id)->lockForUpdate()->first();
            $this->assertPending($c);
            $mine = (int) $c->requested_by === $actor->userId
                || ($staffId !== null && $c->requested_by_staff_id !== null && (int) $c->requested_by_staff_id === $staffId);
            if (! $mine) {
                throw new SiteException(403, 'NOT_REQUESTER', '只能撤回自己提交的单子');
            }
            DB::table('site_admin_changes')->where('id', $id)->update([
                'status' => 'withdrawn', 'review_note' => $reason !== '' ? $reason : null, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);

            return $c;
        });
        SiteAudit::record($actor, 'admin.'.$c->action.'.change_withdraw', Site::query()->find($c->site_id), ['change_id' => $id], 'success', 1);

        return $this->present($this->row($id), $actor->userId, $staffId);
    }

    private function assertPending(?object $c): void
    {
        if ($c === null) {
            throw new SiteException(404, 'CHANGE_NOT_FOUND', '没有这张单');
        }
        if ($c->status !== 'pending') {
            throw new SiteException(409, 'CHANGE_NOT_PENDING', '这张单已经处理过了');
        }
        $ttl = (int) config('site_admin.change_ttl_hours', 72);
        if (now()->subHours($ttl)->greaterThan($c->created_at)) {
            DB::table('site_admin_changes')->where('id', $c->id)->where('status', 'pending')->update(['status' => 'expired', 'updated_at' => now()]);
            throw new SiteException(409, 'CHANGE_NOT_PENDING', "这张单超过 {$ttl} 小时没人复核，已作废，请重新发起");
        }
    }

    private function expireOld(): void
    {
        $ttl = (int) config('site_admin.change_ttl_hours', 72);
        DB::table('site_admin_changes')->where('status', 'pending')->where('created_at', '<', now()->subHours($ttl))
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }

    private function row(int $id): object
    {
        $r = DB::table('site_admin_changes')->where('id', $id)->first();
        if ($r === null) {
            throw new SiteException(404, 'CHANGE_NOT_FOUND', '没有这张单');
        }

        return $r;
    }

    /** @return array<string, mixed> X4 ReviewChange */
    public function present(object $c, int $viewerUserId, ?int $viewerStaffId): array
    {
        $site = Site::query()->find($c->site_id);
        $label = $site !== null ? ((string) (($site->settings['info']['company'] ?? null) ?: ($site->settings['brand']['name'] ?? null) ?: $site->slug)) : '站点 #'.$c->site_id;
        $mine = $viewerUserId > 0 && ((int) $c->requested_by === $viewerUserId
            || ($viewerStaffId !== null && $c->requested_by_staff_id !== null && (int) $c->requested_by_staff_id === $viewerStaffId));
        $pending = $c->status === 'pending';
        $act = self::ACTIONS[$c->action] ?? $c->action;

        return [
            'id' => (int) $c->id,
            'status' => (string) $c->status === 'expired' ? 'withdrawn' : (string) $c->status,
            'title' => "官网{$act}：{$label}",
            'summary' => '企业 #'.$c->company_id.($site !== null ? '，地址 '.$site->slug : ''),
            'effect' => $c->action === 'offline'
                ? '通过后立即下线：公开地址显示「维护中」，数据不删；客户后台能看到下线原因。'
                : '通过后恢复：已发布的版本重新上线（企业停用 / 欠费的仍显示维护中）。',
            'subject' => ['type' => 'site', 'id' => (int) $c->site_id, 'label' => $label],
            'note' => (string) $c->reason,
            'requested_by' => (int) $c->requested_by,
            'requested_by_name' => $c->requested_by_name,
            'requested_at' => AdminJson::iso($c->created_at),
            'requested_by_me' => $mine,
            'reviewed_by' => $c->reviewed_by !== null ? (int) $c->reviewed_by : null,
            'reviewed_by_name' => $c->reviewed_by_name,
            'reviewed_at' => AdminJson::iso($c->reviewed_at),
            'review_note' => $c->status === 'expired' ? '超时未复核，已作废' : $c->review_note,
            'diff' => $pending ? [
                ['key' => 'offline', 'label' => '平台下线', 'kind' => 'value', 'before' => $c->action === 'offline' ? '否' : '是', 'after' => $c->action === 'offline' ? '是' : '否'],
            ] : [],
            'actions' => ['approve' => $pending && ! $mine, 'reject' => $pending && ! $mine, 'withdraw' => $pending && $mine],
            'meta' => ['site_id' => (int) $c->site_id, 'company_id' => (int) $c->company_id, 'action' => (string) $c->action, 'result' => $c->result],
        ];
    }
}
