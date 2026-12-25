<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 处罚规则执行（Z9 / D8、12 §3.10）。每条规则模式：
 *   AUTO        直接调 A 的 PartnerLifecycle；
 *   CONFIRM     进运营待办（Notifier::todo），运营确认后执行；FORCE_EXIT 需第二位管理员复核（清退双人）；
 *   NOTIFY_ONLY 只通知运营与伙伴，不执行。
 * 影子期 / 总开关 effects 关闭 / 冷启动保护 / 模型缓冲期 / 申诉中：分数类规则只记 SHADOW / NOTIFIED，不执行；
 * shadow_exempt 的规则（投诉裁定终局带出的状态处罚）不受影子期限制。
 */
class Rules
{
    public function __construct(private readonly Settings $settings) {}

    public function all(): array
    {
        return DB::table('ps_penalty_rules')->orderBy('id')->get()->map(fn ($r) => $this->view($r))->all();
    }

    public function view(object $r): array
    {
        return ['code' => $r->code, 'name' => $r->name, 'description' => $r->description, 'trigger' => S::arr($r->trigger), 'action' => $r->action,
            'flag' => $r->flag, 'expel' => (bool) $r->expel, 'mode' => $r->mode, 'shadow_exempt' => (bool) $r->shadow_exempt, 'enabled' => (bool) $r->enabled];
    }

    public function get(string $code): ?object
    {
        return DB::table('ps_penalty_rules')->where('code', $code)->first();
    }

    /**
     * 规则命中 → 生成建议并按模式处理。
     * @param bool $holdOnly 保护期 / 缓冲期 / 申诉中：只提醒
     */
    public function fire(object $rule, int $sid, ?int $mid, string $trigger, bool $holdOnly = false): ?object
    {
        if (! $rule->enabled) {
            return null;
        }
        $shadow = ! $rule->shadow_exempt && ($this->settings->inShadow() || ! $this->settings->use('effects'));
        $status = match (true) {
            $shadow => 'SHADOW',
            $holdOnly && ! $rule->shadow_exempt => 'NOTIFIED',
            $rule->mode === 'AUTO' => 'EXECUTED',
            $rule->mode === 'NOTIFY_ONLY' => 'NOTIFIED',
            default => 'OPEN',
        };
        $openKey = 'm'.($mid ?? 's'.$sid).':'.$rule->code;
        $prev = DB::table('ps_suggestions')->where('open_key', $openKey)->first();
        if ($prev !== null) {
            // 影子期 / 只提醒的旧记录在条件升级（影子期结束、保护期结束）后让位，否则影子期一过规则就再也触发不了
            if (in_array($prev->status, ['SHADOW', 'NOTIFIED'], true) && $prev->status !== $status) {
                DB::table('ps_suggestions')->where('id', $prev->id)->update(['open_key' => null, 'updated_at' => now()]);
            } else {
                return null; // 同一身份同一规则已有未结建议
            }
        }
        $id = DB::table('ps_suggestions')->insertGetId([
            'subject_id' => $sid, 'membership_id' => $mid, 'rule_code' => $rule->code, 'action' => $rule->action, 'trigger' => mb_substr($trigger, 0, 255),
            'mode' => $rule->mode, 'status' => $status, 'open_key' => in_array($status, ['EXECUTED'], true) ? null : $openKey,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $s = DB::table('ps_suggestions')->where('id', $id)->first();
        PartnerEvents::emit('partner.suggestion.created', ['subject_id' => $sid, 'membership_id' => $mid, 'rule_code' => $rule->code, 'action' => $rule->action, 'status' => $status], 'partner.suggestion.created:'.$id);
        $name = S::subjectName($sid);
        if ($status === 'EXECUTED') {
            $this->execute($rule, $sid, $mid, '自动执行：'.$rule->name.'（'.$trigger.'）', null);
        } elseif ($status === 'OPEN') {
            foreach (S::platformCompanies() as $pc) {
                app(Notifier::class)->todo('score.suggestion', $pc, null, '处罚建议待确认：'.$name.' · '.$rule->name, 'platform-manage_partner-score?tab=suggestions&id='.$id, null, 'score:suggestion:'.$id);
            }
        } elseif ($status === 'NOTIFIED') {
            foreach (S::platformCompanies() as $pc) {
                app(Notifier::class)->notify('score.suggestion_notice', [['company_id' => $pc, 'role' => 'SUPER_ADMIN']], ['title' => '处罚提醒：'.$name.' · '.$rule->name, 'content' => $trigger.($holdOnly ? '（保护期 / 缓冲期 / 申诉中，只提醒不执行）' : ''), 'link' => 'platform-manage_partner-score?tab=suggestions', 'ref' => 'suggestion:'.$id]);
            }
        }

        return $s;
    }

    /** 运营确认（清退、冻结：第一人确认 → CONFIRMED，第二人复核才执行） */
    public function confirm(int $id, int $userId, ?string $note): object
    {
        $s = DB::table('ps_suggestions')->where('id', $id)->first();
        if ($s === null) {
            throw PartnerException::notFound('建议不存在');
        }
        if (! in_array($s->status, ['OPEN', 'CONFIRMED', 'NOTIFIED', 'SHADOW'], true)) {
            throw PartnerException::stateConflict((string) $s->status, ['OPEN', 'CONFIRMED']);
        }
        $rule = $this->get((string) $s->rule_code);
        if ($rule === null) {
            throw PartnerException::notFound('规则不存在');
        }
        if ($s->status === 'SHADOW' && $this->settings->inShadow() && ! $rule->shadow_exempt) {
            throw PartnerException::stateConflict('SHADOW', ['OPEN'], '影子期内分数类处罚不执行');
        }
        if ($rule->action === 'FORCE_EXIT' || ($rule->action === 'SET_FLAG' && \App\Modules\Core\Services\NewPages::live() && in_array($rule->flag, \App\Modules\Core\Services\Rules::DUAL_FLAGS, true))) {
            if ($s->status !== 'CONFIRMED') {
                DB::table('ps_suggestions')->where('id', $id)->update(['status' => 'CONFIRMED', 'confirmed_by' => $userId, 'note' => $note, 'updated_at' => now()]);

                return DB::table('ps_suggestions')->where('id', $id)->first();
            }
            \App\Modules\Core\Services\DualReview::assertReviewers((int) $s->confirmed_by, $userId, false); // 同一个人、同一员工的另一个账号都不行
        }
        $this->execute($rule, (int) $s->subject_id, $s->membership_id ? (int) $s->membership_id : null, $rule->name.'（'.$s->trigger.'）'.($note ? '：'.$note : ''), $userId);
        DB::table('ps_suggestions')->where('id', $id)->update(['status' => 'EXECUTED', 'handled_by' => $userId, 'open_key' => null, 'note' => $note ?? $s->note, 'updated_at' => now()]);
        app(Notifier::class)->resolveTodo('score:suggestion:'.$id);

        return DB::table('ps_suggestions')->where('id', $id)->first();
    }

    public function dismiss(int $id, int $userId, ?string $note): object
    {
        $s = DB::table('ps_suggestions')->where('id', $id)->first();
        if ($s === null) {
            throw PartnerException::notFound('建议不存在');
        }
        if (in_array($s->status, ['EXECUTED', 'DISMISSED'], true)) {
            throw PartnerException::stateConflict((string) $s->status, ['OPEN', 'CONFIRMED', 'NOTIFIED', 'SHADOW']);
        }
        DB::table('ps_suggestions')->where('id', $id)->update(['status' => 'DISMISSED', 'handled_by' => $userId, 'open_key' => null, 'note' => $note, 'updated_at' => now()]);
        app(Notifier::class)->resolveTodo('score:suggestion:'.$id);

        return DB::table('ps_suggestions')->where('id', $id)->first();
    }

    /** 条件不再满足：关掉未处理的建议（不包括已确认待复核的） */
    public function clearOpen(?int $mid, int $sid, string $ruleCode): void
    {
        $key = 'm'.($mid ?? 's'.$sid).':'.$ruleCode;
        $s = DB::table('ps_suggestions')->where('open_key', $key)->whereIn('status', ['OPEN', 'SHADOW', 'NOTIFIED'])->first();
        if ($s) {
            DB::table('ps_suggestions')->where('id', $s->id)->update(['status' => 'DISMISSED', 'open_key' => null, 'note' => '条件已不满足，自动关闭', 'updated_at' => now()]);
            app(Notifier::class)->resolveTodo('score:suggestion:'.$s->id);
        }
    }

    /** 调 A 的生命周期（只有 A 改状态 / 标记） */
    public function execute(object $rule, int $sid, ?int $mid, string $reason, ?int $operatorId): void
    {
        $mids = $mid !== null ? [$mid] : DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', ScoreEngine::LIVE)->pluck('id')->map(fn ($x) => (int) $x)->all();
        $lc = app(PartnerLifecycle::class);
        foreach ($mids as $id) {
            match ($rule->action) {
                'SET_FLAG' => $lc->setFlag($id, (string) $rule->flag, true, $reason, $operatorId),
                'CLEAR_FLAG' => $lc->setFlag($id, (string) $rule->flag, false, $reason, $operatorId),
                'FORCE_EXIT' => $lc->forceExit($id, $reason, (bool) $rule->expel),
                default => null,
            };
        }
    }

    /** 事件型规则（投诉裁定终局带出的状态处罚）：RESTRICT / FREEZE / EXPEL_REVIEW */
    public function fireEvent(string $event, int $sid, ?int $mid, string $trigger): ?object
    {
        $rule = DB::table('ps_penalty_rules')->where('enabled', true)->get()->first(fn ($r) => (S::arr($r->trigger)['kind'] ?? '') === 'EVENT' && (S::arr($r->trigger)['event'] ?? '') === $event);

        return $rule ? $this->fire($rule, $sid, $mid, $trigger) : null;
    }

    /**
     * 日结后评估分数类规则（BAND / BELOW / RECOVER）。
     * @return int 新建议数
     */
    public function evaluateDaily(ScoreEngine $engine): int
    {
        $n = 0;
        $rules = DB::table('ps_penalty_rules')->where('enabled', true)->get()->filter(fn ($r) => in_array(S::arr($r->trigger)['kind'] ?? '', ['BAND', 'BELOW', 'RECOVER'], true));
        if ($rules->isEmpty()) {
            return 0;
        }
        $bufferDays = (int) $this->settings->get('model_buffer_days', 30);
        foreach ($engine->liveMemberships() as $m) {
            $snaps = DB::table('ps_score_snapshots')->where('membership_id', $m->id)->orderByDesc('stat_date')->limit(120)->get(['total', 'band', 'protected', 'stat_date']);
            if ($snaps->isEmpty()) {
                continue;
            }
            $cur = DB::table('ps_score_current')->where('membership_id', $m->id)->first();
            $flags = S::arr($m->hold_flags);
            // 保护：冷启动保护期、模型新版本缓冲期、处罚申诉中 → 只提醒
            $model = app(Models::class)->active((string) $m->role_type_code);
            $inBuffer = $model->effective_at && S::parse($model->effective_at)->addDays($bufferDays) > S::now() && (int) $model->version > 1;
            $hold = (bool) ($cur->protected ?? false) || $inBuffer || in_array('PENALTY_APPEALING', $flags, true);
            foreach ($rules as $rule) {
                $t = S::arr($rule->trigger);
                $days = max(1, (int) ($t['days'] ?? 1));
                $match = fn ($s) => match ($t['kind']) {
                    'BAND' => $s->band === ($t['band'] ?? 'D'),
                    'BELOW' => (float) $s->total < (float) ($t['below'] ?? 0),
                    'RECOVER' => in_array($s->band, array_slice(['S', 'A', 'B', 'C'], 0, array_search($t['band'] ?? 'C', ['S', 'A', 'B', 'C'], true) + 1), true),
                };
                $streak = 0;
                foreach ($snaps as $s) {
                    if (! $match($s)) {
                        break;
                    }
                    $streak++;
                }
                $hit = $streak >= $days;
                if ($t['kind'] === 'RECOVER') {
                    // 只有带着对应标记的才谈得上「恢复」
                    $hit = $hit && $rule->flag && in_array($rule->flag, $flags, true);
                }
                if (! $hit) {
                    $this->clearOpen((int) $m->id, (int) $m->subject_id, (string) $rule->code);

                    continue;
                }
                if ($rule->action === 'SET_FLAG' && $rule->flag && in_array($rule->flag, $flags, true)) {
                    continue; // 已经有这个标记
                }
                $desc = match ($t['kind']) {
                    'BAND' => $t['band'].' 档连续 '.$streak.' 天',
                    'BELOW' => '总分低于 '.$t['below'].' 连续 '.$streak.' 天',
                    default => '回到 '.$t['band'].' 档以上连续 '.$streak.' 天',
                };
                if ($this->fire($rule, (int) $m->subject_id, (int) $m->id, $desc, $hold && $t['kind'] !== 'RECOVER')) {
                    $n++;
                }
            }
        }

        return $n;
    }

    public function suggestionView(object $s): array
    {
        return ['id' => (int) $s->id, 'subject_id' => (int) $s->subject_id, 'partner_name' => S::subjectName((int) $s->subject_id),
            'membership_id' => $s->membership_id ? (int) $s->membership_id : null, 'rule_code' => $s->rule_code, 'action' => $s->action, 'trigger' => $s->trigger,
            'mode' => $s->mode, 'status' => $s->status, 'confirmed_by' => $s->confirmed_by ? (int) $s->confirmed_by : null,
            'handled_by' => $s->handled_by ? (int) $s->handled_by : null, 'note' => $s->note, 'created_at' => S::iso($s->created_at)];
    }
}
