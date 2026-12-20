<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 即时奖惩事件（P4 §1.2、§1.5）：分值按写入时的模型版本冻结；30 天累计上限；平台故障窗口内的超时类事件自动作废；
 * 主体级事件（scope = PARTNER）membership_id 为空，计入该主体所有身份。
 */
class ScoreEvents
{
    public function __construct(private readonly Models $models, private readonly ScoreEngine $engine) {}

    /** 事件归到哪个身份：显式 membership_id > 角色编码 > 唯一在世身份 > null（主体级） */
    public function resolveMembership(int $sid, ?int $mid, ?string $roleCode): ?object
    {
        if ($mid) {
            $m = DB::table('pt_memberships')->where('id', $mid)->where('subject_id', $sid)->first();
            if ($m) {
                return $m;
            }
        }
        $q = DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', ScoreEngine::LIVE);
        if ($roleCode) {
            $m = (clone $q)->where('role_type_code', $roleCode)->orderByDesc('id')->first();
            if ($m) {
                return $m;
            }
        }
        $all = $q->get();

        return $all->count() === 1 ? $all->first() : null;
    }

    /**
     * 按事件类型写一条奖惩。$factor：部分成立按一半等。
     * @return object|null 写入的行；类型关闭 / 分值 0 / 超上限 / 已存在时返回 null 或已有行
     */
    public function record(string $uid, int $sid, ?object $m, string $typeCode, array $opt = []): ?object
    {
        $exists = DB::table('ps_score_events')->where('event_uid', $uid)->first();
        if ($exists) {
            return $exists;
        }
        $roleCode = $m->role_type_code ?? (string) (DB::table('pt_memberships')->where('subject_id', $sid)->value('role_type_code') ?? '*');
        $model = $this->models->active((string) $roleCode);
        $types = $this->models->eventTypes($model);
        $t = $types[$typeCode] ?? null;
        if ($t === null || ! $t['enabled']) {
            return null;
        }
        $points = array_key_exists('points', $opt) ? (float) $opt['points'] : (float) $t['points'] * (float) ($opt['factor'] ?? 1);
        if (abs($points) < 0.005) {
            return null;
        }
        $subjectLevel = $t['scope'] === 'PARTNER' || $m === null;
        $now = S::now();
        $status = $opt['status'] ?? 'ACTIVE';
        $revokedReason = null;
        if ($t['incident_exempt'] && $this->inIncident(S::parse($opt['occurred_at'] ?? null) ?? $now)) {
            $status = 'REVOKED';
            $revokedReason = '平台故障窗口内，自动作废';
        }
        if ($t['cap_30d'] !== null && $status !== 'REVOKED') {
            $used = (float) DB::table('ps_score_events')->where('subject_id', $sid)->where('type_code', $typeCode)
                ->whereIn('status', ['ACTIVE', 'APPEALING'])->where('created_at', '>=', $now->subDays(30))
                ->when(! $subjectLevel, fn ($q) => $q->where('membership_id', $m->id))->sum(DB::raw('ABS(points)'));
            $left = (float) $t['cap_30d'] - $used;
            if ($left <= 0.004) {
                return null;
            }
            $points = $points > 0 ? min($points, $left) : max($points, -$left);
        }
        $full = (int) ($opt['full_days'] ?? $t['full_days']);
        $decay = (int) ($opt['decay_days'] ?? $t['decay_days']);
        $id = DB::table('ps_score_events')->insertGetId([
            'event_uid' => mb_substr($uid, 0, 160), 'subject_id' => $sid, 'membership_id' => $subjectLevel ? null : $m->id,
            'role_code' => $subjectLevel ? null : $m->role_type_code, 'type_code' => $typeCode, 'type_name' => (string) $t['name'], 'points' => round($points, 2),
            'full_until' => $now->addDays($full), 'decay_until' => $now->addDays($full + $decay), 'status' => $status,
            'appealable' => (bool) $t['appealable'], 'appeal_due_at' => $t['appealable'] ? ($opt['appeal_due_at'] ?? $now->addDays(15)) : null,
            'source_ref_type' => $opt['ref_type'] ?? null, 'source_ref_id' => isset($opt['ref_id']) ? (string) $opt['ref_id'] : null,
            'model_version' => (int) $model->version, 'reason' => isset($opt['reason']) ? mb_substr((string) $opt['reason'], 0, 500) : null,
            'created_by' => $opt['created_by'] ?? null, 'revoked_reason' => $revokedReason, 'revoked_at' => $revokedReason ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->afterChange($sid, $subjectLevel ? null : (int) $m->id, 'EVENT', (string) $id);

        return DB::table('ps_score_events')->where('id', $id)->first();
    }

    public function revoke(int $id, string $reason, ?int $userId = null): object
    {
        $e = DB::table('ps_score_events')->where('id', $id)->first();
        if ($e === null) {
            throw PartnerException::notFound('奖惩事件不存在');
        }
        if ($e->status === 'REVOKED') {
            return $e;
        }
        DB::table('ps_score_events')->where('id', $id)->update(['status' => 'REVOKED', 'revoked_reason' => mb_substr($reason, 0, 255), 'revoked_at' => now(), 'updated_at' => now()]);
        $this->afterChange((int) $e->subject_id, $e->membership_id ? (int) $e->membership_id : null, 'REVOKE', (string) $id);

        return DB::table('ps_score_events')->where('id', $id)->first();
    }

    public function setStatus(int $id, string $status): void
    {
        $e = DB::table('ps_score_events')->where('id', $id)->first();
        if ($e && $e->status !== 'REVOKED') {
            DB::table('ps_score_events')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
            $this->afterChange((int) $e->subject_id, $e->membership_id ? (int) $e->membership_id : null, 'EVENT', (string) $id);
        }
    }

    /** 平台手工加 / 减分：|值| ≥ 5 进 PENDING_APPROVAL，需另一位管理员批准（P4 §1.5） */
    public function manual(int $mid, float $points, string $reason, int $userId, ?int $full = null, ?int $decay = null): object
    {
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        if ($m === null) {
            throw PartnerException::notFound('身份不存在');
        }
        if (abs($points) < 0.01 || abs($points) > 50 || trim($reason) === '') {
            throw PartnerException::validation(['points' => ['分值 0.01–50，且必须写原因']]);
        }
        if (abs($points) >= 5) {
            \App\Modules\Core\Services\DualReview::assertStaff($userId);
        }
        $now = S::now();
        $model = $this->models->active((string) $m->role_type_code);
        $full ??= 90;
        $decay ??= 90;
        $id = DB::table('ps_score_events')->insertGetId([
            'event_uid' => 'manual:'.$mid.':'.$now->getTimestamp().':'.mt_rand(1000, 9999), 'subject_id' => $m->subject_id, 'membership_id' => $mid, 'role_code' => $m->role_type_code,
            'type_code' => 'MANUAL_ADJUST', 'type_name' => '平台手工调整', 'points' => round($points, 2), 'full_until' => $now->addDays($full), 'decay_until' => $now->addDays($full + $decay),
            'status' => abs($points) >= 5 ? 'PENDING_APPROVAL' : 'ACTIVE', 'appealable' => true, 'appeal_due_at' => $now->addDays(15),
            'source_ref_type' => 'manual', 'model_version' => (int) $model->version, 'reason' => mb_substr($reason, 0, 500), 'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (abs($points) < 5) {
            $this->afterChange((int) $m->subject_id, $mid, 'EVENT', (string) $id);
        }

        return DB::table('ps_score_events')->where('id', $id)->first();
    }

    public function approve(int $id, int $userId): object
    {
        $e = DB::table('ps_score_events')->where('id', $id)->first();
        if ($e === null) {
            throw PartnerException::notFound('奖惩事件不存在');
        }
        if ($e->status !== 'PENDING_APPROVAL') {
            throw PartnerException::stateConflict((string) $e->status, ['PENDING_APPROVAL']);
        }
        \App\Modules\Core\Services\DualReview::assertTwoPeople((int) $e->created_by, $userId);
        DB::table('ps_score_events')->where('id', $id)->update(['status' => 'ACTIVE', 'approved_by' => $userId, 'updated_at' => now()]);
        $this->afterChange((int) $e->subject_id, $e->membership_id ? (int) $e->membership_id : null, 'EVENT', (string) $id);

        return DB::table('ps_score_events')->where('id', $id)->first();
    }

    public function view(object $e): array
    {
        $now = S::now();
        $f = in_array($e->status, ['ACTIVE', 'APPEALING'], true) ? ScoreEngine::decayOf($e, $now) : 0;

        return [
            'id' => (int) $e->id, 'membership_id' => $e->membership_id ? (int) $e->membership_id : null, 'type_code' => $e->type_code, 'type_name' => $e->type_name,
            'points' => (float) $e->points, 'current_points' => round((float) $e->points * $f, 2), 'full_until' => S::iso($e->full_until), 'decay_until' => S::iso($e->decay_until),
            'status' => $e->status, 'reason' => $e->reason, 'source_ref_type' => $e->source_ref_type, 'source_ref_id' => $e->source_ref_id,
            'model_version' => $e->model_version !== null ? (int) $e->model_version : null, 'appealable' => (bool) $e->appealable,
            'appeal_due_at' => S::iso($e->appeal_due_at), 'created_by' => $e->created_by !== null ? (int) $e->created_by : null, 'created_at' => S::iso($e->created_at),
        ];
    }

    private function inIncident(\Carbon\CarbonImmutable $at): bool
    {
        return DB::table('ps_incident_windows')->where('start_at', '<=', $at)->where('end_at', '>=', $at)->exists();
    }

    private function afterChange(int $sid, ?int $mid, string $cause, string $ref): void
    {
        $mid !== null ? $this->engine->refresh($mid, $cause, $ref) : $this->engine->refreshSubject($sid, $cause, $ref);
    }
}
