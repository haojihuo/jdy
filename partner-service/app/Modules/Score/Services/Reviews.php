<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 评价（P4 §5.1、§5.2）。
 *   触发：委托审核通过（delegation.accepted / completed）、合作结束（coop.ended）、长期合作每满 180 天 → 待评价任务，30 天内可评，不默认好评。
 *   前置：真实服务记录（委托至少 1 次提交，或合作 ≥ 7 天且对话 ≥ 3 轮）。
 *   防刷：同企业对同伙伴 180 天内整体只算 1 份；关联企业权重 0、疑似 0.3。
 */
class Reviews
{
    public const TAGS_POS = ['上手快', '懂业务', '响应快'];
    public const TAGS_NEG = ['拖延', '推诿', '乱加价'];

    public function __construct(private readonly Settings $settings, private readonly Relations $relations) {}

    /** 建待评价任务（幂等：同触发同企业只一条） */
    public function openTask(object $link, string $triggerType, string $triggerRef): void
    {
        $days = (int) $this->settings->get('review_window_days', 30);
        DB::table('ps_review_tasks')->insertOrIgnore([
            'client_company_id' => $link->client_company_id, 'subject_id' => $link->subject_id, 'membership_id' => $link->membership_id, 'link_id' => $link->id,
            'trigger_type' => $triggerType, 'trigger_ref' => $triggerRef, 'due_at' => S::now()->addDays($days), 'status' => 'OPEN',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * 每日：过期待评价任务；长期合作每满 180 天开一次评价任务（P4 §3.1「合作中每 180 天可评一次」）。
     * trigger_ref 带 180 天序号，保证同一周期只开一条。
     */
    public function dailyTasks(): array
    {
        $expired = DB::table('ps_review_tasks')->where('status', 'OPEN')->where('due_at', '<', S::now())->update(['status' => 'EXPIRED', 'updated_at' => now()]);
        $opened = 0;
        DB::table('ps_service_links')->where('ref_type', 'COOP')->where('status', 'ACTIVE')->whereNotNull('started_at')
            ->where('started_at', '<=', S::now()->subDays(180))->orderBy('id')->chunk(500, function ($links) use (&$opened) {
                foreach ($links as $l) {
                    $k = intdiv((int) S::parse($l->started_at)->diffInDays(S::now()), 180);
                    $before = DB::table('ps_review_tasks')->count();
                    $this->openTask($l, 'COOP_PERIODIC', $l->ref_id.':'.$k);
                    $opened += DB::table('ps_review_tasks')->count() - $before;
                }
            });

        return ['expired' => $expired, 'opened' => $opened];
    }

    /** 真实服务记录校验 @return array{0:bool, 1:?string} */
    public function eligible(?object $link): array
    {
        if ($link === null) {
            return [false, '没有找到对应的合作或委托'];
        }
        if ($link->ref_type === 'DELEGATION') {
            return (int) $link->submissions >= 1 ? [true, null] : [false, '委托还没有任何提交，暂不能评价'];
        }
        $start = S::parse($link->started_at);
        $end = S::parse($link->ended_at) ?? S::now();
        if ($start === null || $start->diffInDays($end) < 7) {
            return [false, '合作满 7 天后才能评价'];
        }

        return ServiceLinks::rounds($link) >= 3 ? [true, null] : [false, '合作期间对话不足 3 轮，暂不能评价'];
    }

    public function taskView(object $t): array
    {
        $link = $t->link_id ? DB::table('ps_service_links')->where('id', $t->link_id)->first() : null;
        [$ok, $why] = $this->eligible($link);

        return [
            'id' => (int) $t->id, 'subject_id' => (int) $t->subject_id, 'partner_name' => S::subjectName((int) $t->subject_id),
            'membership_id' => $t->membership_id ? (int) $t->membership_id : null, 'trigger_type' => $t->trigger_type, 'trigger_ref' => $t->trigger_ref,
            'due_at' => S::iso($t->due_at), 'status' => $t->status, 'eligible' => $ok, 'ineligible_reason' => $why,
        ];
    }

    /** 能否评（企业超管、管理员，或合作 / 委托指定的对接人） */
    public static function canAct(string $companyRole, int $userId, ?object $link): bool
    {
        return in_array($companyRole, ['super_admin', 'admin'], true) || ($link !== null && (int) $link->contact_user_id === $userId && $userId > 0);
    }

    public function create(int $companyId, int $userId, string $companyRole, array $in): object
    {
        $task = null;
        if (! empty($in['task_id'])) {
            $task = DB::table('ps_review_tasks')->where('id', (int) $in['task_id'])->where('client_company_id', $companyId)->first();
        } elseif (! empty($in['target']) && preg_match('/^(coop|delegation):([\w\-]{1,64})$/', (string) $in['target'], $mm)) {
            $link = ServiceLinks::find($mm[1], $mm[2]);
            if ($link !== null && (int) $link->client_company_id === $companyId) {
                $task = DB::table('ps_review_tasks')->where('link_id', $link->id)->where('client_company_id', $companyId)->orderByDesc('id')->first();
            }
        }
        if ($task === null) {
            throw new PartnerException('NOT_ELIGIBLE', '没有待评价的服务记录（评价在委托验收通过、合作结束或长期合作满 180 天后开放）', 403);
        }
        if ($task->status !== 'OPEN') {
            throw PartnerException::stateConflict((string) $task->status, ['OPEN'], $task->status === 'DONE' ? '已经评价过了' : '评价已过期（触发后 30 天内可评）');
        }
        if (S::parse($task->due_at) < S::now()) {
            DB::table('ps_review_tasks')->where('id', $task->id)->update(['status' => 'EXPIRED', 'updated_at' => now()]);
            throw new PartnerException('REVIEW_WINDOW_CLOSED', '评价已过期（触发后 30 天内可评）', 409);
        }
        $link = $task->link_id ? DB::table('ps_service_links')->where('id', $task->link_id)->first() : null;
        if (! self::canAct($companyRole, $userId, $link)) {
            throw PartnerException::staffForbidden('只有企业超管、管理员或该合作 / 委托的对接人能评价');
        }
        [$ok, $why] = $this->eligible($link);
        if (! $ok) {
            throw new PartnerException('NOT_ELIGIBLE', (string) $why, 403);
        }
        $this->validateBody($in);
        $partnerCompany = DB::table('pt_subjects')->where('id', $task->subject_id)->value('company_id');
        if ($partnerCompany) {
            $this->relations->detect((int) $partnerCompany, $companyId);
        }
        $weight = $partnerCompany ? ($this->relations->relatedWeights((int) $partnerCompany)[$companyId] ?? 1.0) : 1.0;
        if ($partnerCompany && (int) $partnerCompany === $companyId) {
            $weight = 0.0; // 自己评自己
        }
        $stars = (int) $in['stars'];
        $id = DB::transaction(function () use ($task, $companyId, $userId, $in, $weight, $stars) {
            $id = DB::table('ps_reviews')->insertGetId([
                'subject_id' => $task->subject_id, 'membership_id' => $task->membership_id,
                'role_code' => $task->membership_id ? DB::table('pt_memberships')->where('id', $task->membership_id)->value('role_type_code') : null,
                'client_company_id' => $companyId, 'reviewer_user_id' => $userId, 'trigger_type' => $task->trigger_type, 'trigger_ref' => $task->trigger_ref,
                'stars' => $stars, 'dim_stars' => S::json($this->dimStars($in['dim_stars'] ?? [])), 'tags' => S::json(array_values((array) ($in['tags'] ?? []))),
                'content' => isset($in['content']) ? mb_substr((string) $in['content'], 0, 500) : null, 'images' => S::json(array_values((array) ($in['images'] ?? []))),
                'anonymous' => (bool) ($in['anonymous'] ?? false), 'recommend' => $stars === 5 && ! empty($in['recommend']),
                'weight' => $weight, 'counted' => true, 'status' => 'PUBLISHED', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ps_review_tasks')->where('id', $task->id)->update(['status' => 'DONE', 'review_id' => $id, 'updated_at' => now()]);
            // 低分事实（c2 差评率）
            DB::table('ps_facts')->insertOrIgnore([
                'event_uid' => 'review.low:'.$id, 'subject_id' => $task->subject_id, 'membership_id' => $task->membership_id, 'client_company_id' => $companyId,
                'fact_type' => 'REVIEW_LOW', 'ref_type' => 'review', 'ref_id' => (string) $id, 'value' => $stars <= 2 ? 100 : 0,
                'counted' => $weight > 0, 'discount_reason' => $weight > 0 ? null : 'RELATED', 'occurred_at' => now(), 'created_at' => now(),
            ]);

            return $id;
        });
        $r = DB::table('ps_reviews')->where('id', $id)->first();
        PartnerEvents::emit('partner.review.published', ['subject_id' => (int) $r->subject_id, 'membership_id' => $r->membership_id, 'review_id' => $id, 'stars' => $stars], 'partner.review.published:'.$id);
        if ($r->recommend && $weight > 0) {
            // PRAISE：同企业 180 天 1 次（event_uid 按 180 天分桶去重）
            $bucket = intdiv((int) floor(S::now()->getTimestamp() / 86400), 180);
            PartnerEvents::emit('review.praise', ['subject_id' => (int) $r->subject_id, 'membership_id' => $r->membership_id ? (int) $r->membership_id : null, 'ref_type' => 'review', 'ref_id' => (string) $id, 'client_company_id' => $companyId],
                'review.praise:'.$r->subject_id.':'.$companyId.':'.$bucket);
        }
        app(\App\Modules\Core\Services\Notifier::class)->notify('score.review_received', $this->partnerTo((int) $r->subject_id), ['title' => '收到一条新评价', 'content' => '企业给了 '.$stars.' 星评价，可以在「我的评分」里回复。', 'link' => 'partner-center_score?tab=reviews', 'ref' => 'review:'.$id]);

        return $r;
    }

    private function validateBody(array $in): void
    {
        $errors = [];
        $stars = (int) ($in['stars'] ?? 0);
        if ($stars < 1 || $stars > 5) {
            $errors['stars'][] = '星级 1–5';
        }
        foreach ((array) ($in['dim_stars'] ?? []) as $k => $v) {
            if ((int) $v < 1 || (int) $v > 5) {
                $errors['dim_stars'][] = '分项星级 1–5';
                break;
            }
        }
        if (mb_strlen((string) ($in['content'] ?? '')) > 500) {
            $errors['content'][] = '文字不超过 500 字';
        }
        if (count((array) ($in['images'] ?? [])) > 6) {
            $errors['images'][] = '图片最多 6 张';
        }
        $allowed = [...self::TAGS_POS, ...self::TAGS_NEG];
        foreach ((array) ($in['tags'] ?? []) as $t) {
            if (! in_array($t, $allowed, true)) {
                $errors['tags'][] = '不支持的标签：'.$t;
            }
        }
        if ($errors !== []) {
            throw PartnerException::validation($errors);
        }
    }

    private function dimStars(array $d): array
    {
        $out = [];
        foreach (['professional', 'response', 'quality', 'communication'] as $k) {
            if (isset($d[$k])) {
                $out[$k] = (int) $d[$k];
            }
        }

        return $out;
    }

    /** 发布后 30 天内可修改 1 次 */
    public function update(int $companyId, int $userId, string $role, int $id, array $in): object
    {
        $r = $this->own($companyId, $id);
        if (! self::canEdit($r, $role, $userId)) {
            throw PartnerException::staffForbidden('只有评价人本人或企业超管、管理员能修改评价');
        }
        if ((int) $r->edit_count >= 1 || S::parse($r->created_at)->addDays(30) < S::now()) {
            throw PartnerException::stateConflict('EDITED', [], '评价发布后 30 天内只能修改 1 次');
        }
        $this->validateBody($in);
        DB::table('ps_reviews')->where('id', $id)->update([
            'stars' => (int) $in['stars'], 'dim_stars' => S::json($this->dimStars($in['dim_stars'] ?? [])), 'tags' => S::json(array_values((array) ($in['tags'] ?? []))),
            'content' => isset($in['content']) ? mb_substr((string) $in['content'], 0, 500) : null, 'images' => S::json(array_values((array) ($in['images'] ?? []))),
            'anonymous' => (bool) ($in['anonymous'] ?? $r->anonymous), 'edit_count' => (int) $r->edit_count + 1, 'updated_at' => now(),
        ]);
        DB::table('ps_facts')->where('event_uid', 'review.low:'.$id)->update(['value' => (int) $in['stars'] <= 2 ? 100 : 0]);

        return DB::table('ps_reviews')->where('id', $id)->first();
    }

    /** 修改 / 追评：评价人本人或企业超管、管理员（与发布同口径；复核 R1 P1-2：原先追评不校验角色，任何成员都能替企业追评） */
    public static function canEdit(object $r, string $role, int $userId): bool
    {
        return in_array($role, ['super_admin', 'admin'], true) || ($userId > 0 && (int) $r->reviewer_user_id === $userId);
    }

    /** 90 天内可追评 1 次 */
    public function append(int $companyId, int $id, string $content, int $userId = 0, string $role = 'member'): object
    {
        $r = $this->own($companyId, $id);
        if (! self::canEdit($r, $role, $userId)) {
            throw PartnerException::staffForbidden('只有评价人本人或企业超管、管理员能追评');
        }
        if ($r->append_at !== null || S::parse($r->created_at)->addDays(90) < S::now()) {
            throw PartnerException::stateConflict('APPENDED', [], '评价发布后 90 天内只能追评 1 次');
        }
        if (trim($content) === '' || mb_strlen($content) > 500) {
            throw PartnerException::validation(['content' => ['追评 1–500 字']]);
        }
        DB::table('ps_reviews')->where('id', $id)->update(['append_content' => $content, 'append_at' => now(), 'updated_at' => now()]);

        return DB::table('ps_reviews')->where('id', $id)->first();
    }

    /** 伙伴回复：每条 1 次，7 天内可编辑 */
    public function reply(int $subjectId, int $id, string $content): object
    {
        $r = DB::table('ps_reviews')->where('id', $id)->where('subject_id', $subjectId)->first();
        if ($r === null) {
            throw PartnerException::notFound('评价不存在');
        }
        if ($r->reply_at !== null && S::parse($r->reply_at)->addDays(7) < S::now()) {
            throw PartnerException::stateConflict('REPLIED', [], '回复只能在 7 天内修改');
        }
        $content = trim($content);
        if ($content === '' || mb_strlen($content) > 500) {
            throw PartnerException::validation(['content' => ['回复 1–500 字']]);
        }
        DB::table('ps_reviews')->where('id', $id)->update(['reply' => $content, 'reply_at' => $r->reply_at ?? now(), 'updated_at' => now()]);

        return DB::table('ps_reviews')->where('id', $id)->first();
    }

    public function setHidden(int $id, bool $hidden, ?string $reason): object
    {
        $r = DB::table('ps_reviews')->where('id', $id)->first();
        if ($r === null) {
            throw PartnerException::notFound('评价不存在');
        }
        DB::table('ps_reviews')->where('id', $id)->update(['status' => $hidden ? 'HIDDEN' : 'PUBLISHED', 'counted' => ! $hidden, 'hidden_reason' => $hidden ? $reason : null, 'updated_at' => now()]);
        DB::table('ps_facts')->where('event_uid', 'review.low:'.$id)->update(['counted' => ! $hidden && (float) $r->weight > 0]);

        return DB::table('ps_reviews')->where('id', $id)->first();
    }

    private function own(int $companyId, int $id): object
    {
        $r = DB::table('ps_reviews')->where('id', $id)->where('client_company_id', $companyId)->first();
        if ($r === null) {
            throw PartnerException::notFound('评价不存在');
        }

        return $r;
    }

    /**
     * @param 'company'|'partner'|'admin'|'public' $as
     * @param array{0:string,1:int}|null $viewer 企业端 [角色, 用户]：can_edit / can_append 同时看权限
     */
    public function view(object $r, string $as, ?array $viewer = null): array
    {
        $anon = (bool) $r->anonymous && $as !== 'admin';
        // 匿名评价对伙伴端 / 公开页：触发来源（合作 id、委托 id、coopId:k）能直接反查出评价企业，一律不给；
        // 身份 id 也不给；时间只给到日（精确到秒的发布 / 追评时间可与合作结束、委托验收时间对上）。
        // 平台端（admin）与评价企业自己（company）照常可见。复核 R1 P1-3。
        $hide = $anon && in_array($as, ['partner', 'public'], true);
        $out = [
            'id' => (int) $r->id, 'subject_id' => (int) $r->subject_id, 'partner_name' => S::subjectName((int) $r->subject_id),
            'membership_id' => $hide ? null : ($r->membership_id ? (int) $r->membership_id : null), 'role_code' => $r->role_code,
            'client_company_id' => $anon ? 0 : (int) $r->client_company_id,
            'client_name' => $anon ? '某企业（匿名）' : S::companyName((int) $r->client_company_id),
            'trigger_type' => $hide ? null : $r->trigger_type, 'trigger_ref' => $hide ? null : $r->trigger_ref, 'stars' => (int) $r->stars,
            'dim_stars' => (object) S::arr($r->dim_stars), 'tags' => S::arr($r->tags), 'content' => $r->content, 'images' => S::arr($r->images),
            'anonymous' => (bool) $r->anonymous, 'status' => $r->status, 'edit_count' => (int) $r->edit_count,
            'append_content' => $r->append_content, 'append_at' => $hide ? self::day($r->append_at) : S::iso($r->append_at), 'reply' => $r->reply, 'reply_at' => S::iso($r->reply_at),
            'created_at' => $hide ? self::day($r->created_at) : S::iso($r->created_at),
        ];
        if ($as === 'company') {
            $out['client_company_id'] = (int) $r->client_company_id;
            $may = $viewer === null || self::canEdit($r, $viewer[0], $viewer[1]);
            $out['can_edit'] = $may && (int) $r->edit_count < 1 && S::parse($r->created_at)->addDays(30) >= S::now();
            $out['can_append'] = $may && $r->append_at === null && S::parse($r->created_at)->addDays(90) >= S::now();
        }
        if ($as === 'partner') {
            $out['can_reply'] = $r->reply_at === null || S::parse($r->reply_at)->addDays(7) >= S::now();
            $out['can_appeal'] = $r->status === 'PUBLISHED' && S::parse($r->created_at)->addDays(30) >= S::now()
                && ! DB::table('ps_appeals')->where('target_type', 'REVIEW')->where('target_id', (string) $r->id)->exists();
        }
        if ($as === 'admin' || $as === 'partner') {
            // 匿名评价的权重（0 / 0.3 = 关联企业）会把范围缩到伙伴自己的关联企业，伙伴端不给
            $out['weight'] = $hide ? null : (float) $r->weight;
            $out['counted'] = (bool) $r->counted;
        }

        return $out;
    }

    /** 只到日期（北京时间），不带时分秒 */
    private static function day(mixed $at): ?string
    {
        $d = S::parse($at);

        return $d?->toDateString();
    }

    /**
     * 聚合（评分 c1、企业端星级）：近 365 天、已发布且计分、权重 > 0；
     * 同企业 180 天一桶取平均、整桶只算 1 份，权重取桶内最小（关联降权优先）。
     *
     * @return array{shares:int, count:int, bayes:float, avg:?float}
     */
    public static function aggregate(int $sid, array $related, ?CarbonImmutable $now = null): array
    {
        $now ??= S::now();
        $rows = DB::table('ps_reviews')->where('subject_id', $sid)->where('status', 'PUBLISHED')->where('counted', true)
            ->where('created_at', '>=', $now->subDays(365))->get(['client_company_id', 'stars', 'weight', 'created_at']);
        $buckets = [];
        foreach ($rows as $r) {
            $w = min((float) $r->weight, (float) ($related[(int) $r->client_company_id] ?? 1.0));
            if ($w <= 0) {
                continue;
            }
            $k = $r->client_company_id.':'.intdiv((int) floor(S::parse($r->created_at)->getTimestamp() / 86400), 180);
            $buckets[$k]['s'][] = (int) $r->stars;
            $buckets[$k]['w'] = min($buckets[$k]['w'] ?? 1.0, $w);
        }
        $pairs = [];
        foreach ($buckets as $b) {
            $pairs[] = [$b['w'], array_sum($b['s']) / count($b['s'])];
        }
        $m = (float) (DB::table('ps_reviews')->where('status', 'PUBLISHED')->where('counted', true)->where('weight', '>', 0)->avg('stars') ?: 4.5);

        return [
            'shares' => count($pairs), 'count' => $rows->count(),
            'bayes' => round(Formula::bayesStars($pairs, 5, $m), 2),
            'avg' => $pairs === [] ? null : round(array_sum(array_column($pairs, 1)) / count($pairs), 2),
        ];
    }

    /** 伙伴通知收件人（企业主体按团队角色，自然人发本人） */
    public function partnerTo(int $sid): array
    {
        $s = DB::table('pt_subjects')->where('id', $sid)->first();
        if ($s === null) {
            return [];
        }
        if ($s->company_id === null) {
            return $s->user_id ? [['company_id' => 0, 'user_id' => (int) $s->user_id]] : [];
        }

        return [['company_id' => (int) $s->company_id, 'role' => 'SUPER_ADMIN'], ['company_id' => (int) $s->company_id, 'role' => 'PARTNER_ADMIN']];
    }
}
