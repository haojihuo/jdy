<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 标签（P4 §3）。规则标签按每日快照评估：满足立刻授予，连续 N 天（revoke_after_days）不满足才摘（迟滞，防闪烁）；
 * 人工标签必须有有效期（≤ max_valid_days，最长 365 天）和理由，到期前 15 天提醒运营复评；SYSTEM 标签随状态。
 * 规则 JSON：{op: AND|OR, conds: [{field, cmp, value} | {op, conds:[...]}]}，字段只能引用快照（见 fields()）。
 */
class Tags
{
    public function defs(bool $enabledOnly = false): array
    {
        return DB::table('ps_tag_defs')->when($enabledOnly, fn ($q) => $q->where('enabled', true))->orderByDesc('priority')->get()->all();
    }

    public function defView(object $d): array
    {
        return ['code' => $d->code, 'name' => $d->name, 'kind' => $d->kind, 'roles' => $d->roles ? S::arr($d->roles) : null, 'rule' => $d->rule ? S::arr($d->rule) : null,
            'visibility' => $d->visibility, 'priority' => (int) $d->priority, 'color' => $d->color, 'revoke_after_days' => (int) $d->revoke_after_days,
            'max_valid_days' => $d->max_valid_days !== null ? (int) $d->max_valid_days : null, 'description' => $d->description, 'enabled' => (bool) $d->enabled];
    }

    public function saveDef(array $in, ?string $code = null): object
    {
        $code ??= strtoupper(trim((string) ($in['code'] ?? '')));
        $errors = [];
        if (! preg_match('/^[A-Z0-9_]{2,32}$/', $code)) {
            $errors['code'][] = '编码 2–32 位大写字母、数字、下划线';
        }
        if (trim((string) ($in['name'] ?? '')) === '') {
            $errors['name'][] = '名称必填';
        }
        $kind = in_array($in['kind'] ?? '', ['RULE', 'MANUAL', 'SYSTEM'], true) ? $in['kind'] : 'RULE';
        $max = isset($in['max_valid_days']) && $in['max_valid_days'] !== null ? (int) $in['max_valid_days'] : null;
        if ($kind === 'MANUAL' && ($max === null || $max < 1 || $max > 365)) {
            $errors['max_valid_days'][] = '人工标签必须设置最长有效天数（1–365）';
        }
        if ($kind !== 'MANUAL') {
            try {
                $this->evaluate((array) ($in['rule'] ?? []), []);
            } catch (\InvalidArgumentException $e) {
                $errors['rule'][] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            throw PartnerException::validation($errors);
        }
        DB::table('ps_tag_defs')->updateOrInsert(['code' => $code], [
            'name' => mb_substr((string) $in['name'], 0, 32), 'kind' => $kind, 'roles' => isset($in['roles']) && $in['roles'] ? S::json(array_values((array) $in['roles'])) : null,
            'rule' => $kind === 'MANUAL' ? null : S::json($in['rule'] ?? null), 'visibility' => in_array($in['visibility'] ?? '', ['PUBLIC', 'PARTNER', 'INTERNAL'], true) ? $in['visibility'] : 'PUBLIC',
            'priority' => (int) ($in['priority'] ?? 0), 'color' => $in['color'] ?? null, 'revoke_after_days' => max(0, (int) ($in['revoke_after_days'] ?? 0)),
            'max_valid_days' => $max, 'description' => isset($in['description']) ? mb_substr((string) $in['description'], 0, 255) : null,
            'enabled' => (bool) ($in['enabled'] ?? true), 'updated_at' => now(), 'created_at' => now(),
        ]);

        return DB::table('ps_tag_defs')->where('code', $code)->first();
    }

    /** 快照 → 规则可引用的字段 */
    public function fields(object $m, ?object $snap): array
    {
        $counts = $snap ? S::arr($snap->counts) : [];
        $f = [
            'total' => $snap ? (float) $snap->total : null, 'band' => $snap->band ?? null, 'base' => $snap ? (float) $snap->base : null,
            'days_since_active' => $m->activated_at ? (int) S::parse($m->activated_at)->diffInDays(S::now()) : 0,
            'plan_code' => $m->plan_code, 'role_code' => $m->role_type_code, 'flags' => S::arr($m->hold_flags), 'stars' => $counts['stars'] ?? null,
        ];
        foreach ($snap ? S::arr($snap->dims) : [] as $d) {
            $f['dims.'.$d['code']] = $d['score'];
        }
        foreach ($counts as $k => $v) {
            if (is_array($v)) {
                foreach ($v as $kk => $vv) {
                    $f[$k.'.'.$kk] = $vv;
                }
            } else {
                $f['counts.'.$k] = $v;
            }
        }
        foreach (DB::table('ps_metric_daily')->where('membership_id', $m->id)->where('stat_date', $snap->stat_date ?? '1970-01-01')->get() as $r) {
            $f['ind.'.$r->metric_code] = (float) $r->norm_value;
        }

        return $f;
    }

    /** 评估规则；字段缺失视为不满足。规则格式不对抛 InvalidArgumentException */
    public function evaluate(array $rule, array $fields): bool
    {
        $op = strtoupper((string) ($rule['op'] ?? 'AND'));
        if (! in_array($op, ['AND', 'OR'], true)) {
            throw new \InvalidArgumentException('op 只能是 AND / OR');
        }
        $conds = (array) ($rule['conds'] ?? []);
        if ($conds === []) {
            throw new \InvalidArgumentException('至少一个条件');
        }
        $results = [];
        foreach ($conds as $c) {
            if (isset($c['conds'])) {
                $results[] = $this->evaluate($c, $fields);

                continue;
            }
            $cmp = (string) ($c['cmp'] ?? '');
            if (! in_array($cmp, ['>=', '>', '<=', '<', '=', '!=', 'in'], true) || ! isset($c['field'])) {
                throw new \InvalidArgumentException('条件格式不对');
            }
            $v = $fields[$c['field']] ?? null;
            $t = $c['value'] ?? null;
            $results[] = $v !== null && match ($cmp) {
                '>=' => (float) $v >= (float) $t, '>' => (float) $v > (float) $t, '<=' => (float) $v <= (float) $t, '<' => (float) $v < (float) $t,
                '=' => is_numeric($v) && is_numeric($t) ? (float) $v == (float) $t : (string) $v === (string) $t,
                '!=' => is_numeric($v) && is_numeric($t) ? (float) $v != (float) $t : (string) $v !== (string) $t,
                'in' => is_array($v) ? array_intersect($v, (array) $t) !== [] : in_array((string) $v, array_map('strval', (array) $t), true),
            };
        }

        return $op === 'AND' ? ! in_array(false, $results, true) : in_array(true, $results, true);
    }

    /** 每日：规则 / 系统标签评估（含迟滞）、人工标签到期与提醒 @return array<string,int> */
    public function daily(ScoreEngine $engine): array
    {
        $n = ['granted' => 0, 'revoked' => 0, 'expired' => 0];
        $defs = array_filter($this->defs(true), fn ($d) => $d->kind !== 'MANUAL');
        $now = S::now();
        foreach ($engine->liveMemberships() as $m) {
            $snap = DB::table('ps_score_snapshots')->where('membership_id', $m->id)->orderByDesc('stat_date')->first();
            $fields = $this->fields($m, $snap);
            foreach ($defs as $d) {
                $roles = $d->roles ? S::arr($d->roles) : [];
                if ($roles !== [] && ! in_array($m->role_type_code, $roles, true)) {
                    continue;
                }
                try {
                    $ok = $this->evaluate(S::arr($d->rule), $fields);
                } catch (\InvalidArgumentException) {
                    continue;
                }
                $cur = DB::table('ps_partner_tags')->where('membership_id', $m->id)->where('tag_code', $d->code)->where('status', 'ACTIVE')->first();
                if ($ok && $cur === null) {
                    $this->grantRow((int) $m->subject_id, (int) $m->id, $d, $d->kind, null, '满足规则', null);
                    $n['granted']++;
                } elseif ($ok && $cur && $cur->unmet_since) {
                    DB::table('ps_partner_tags')->where('id', $cur->id)->update(['unmet_since' => null, 'updated_at' => now()]);
                } elseif (! $ok && $cur) {
                    $since = S::parse($cur->unmet_since) ?? $now;
                    if ($cur->unmet_since === null) {
                        DB::table('ps_partner_tags')->where('id', $cur->id)->update(['unmet_since' => $now, 'updated_at' => now()]);
                    }
                    // 连续 N 天不满足才摘（N = 0 当天摘）
                    if ($since->diffInDays($now) >= (int) $d->revoke_after_days) {
                        $this->revokeRow($cur, '连续 '.(int) $d->revoke_after_days.' 天不满足条件', null, 'EXPIRED');
                        $n['revoked']++;
                    }
                }
            }
        }
        foreach (DB::table('ps_partner_tags')->where('status', 'ACTIVE')->whereNotNull('expires_at')->where('expires_at', '<', $now)->get() as $t) {
            $this->revokeRow($t, '已到期', null, 'EXPIRED');
            $n['expired']++;
        }
        foreach (DB::table('ps_partner_tags')->where('status', 'ACTIVE')->where('source', 'MANUAL')->whereNull('remind_at')->where('expires_at', '<', $now->addDays(15))->get() as $t) {
            DB::table('ps_partner_tags')->where('id', $t->id)->update(['remind_at' => now()]);
            foreach (S::platformCompanies() as $pc) {
                app(Notifier::class)->todo('score.tag_review', $pc, null, '人工标签即将到期，请复评：'.S::subjectName((int) $t->subject_id).' · '.$t->tag_code, 'platform-manage_partner-score?tab=tags&subject_id='.$t->subject_id, S::iso($t->expires_at), 'score:tag:'.$t->id);
            }
        }

        return $n;
    }

    /** 人工授予：必须有有效期与理由 */
    public function grantManual(int $sid, ?int $mid, string $code, ?string $expiresAt, string $reason, int $userId): object
    {
        $d = DB::table('ps_tag_defs')->where('code', $code)->first();
        if ($d === null || $d->kind !== 'MANUAL') {
            throw PartnerException::validation(['tag_code' => ['只能授予人工标签']]);
        }
        $exp = S::parse($expiresAt);
        $max = min(365, (int) ($d->max_valid_days ?: 365));
        if ($exp === null || $exp <= S::now() || $exp > S::now()->addDays($max)->endOfDay()) {
            throw PartnerException::validation(['expires_at' => ['人工标签必须设置有效期，且不超过 '.$max.' 天']]);
        }
        if (trim($reason) === '') {
            throw PartnerException::validation(['reason' => ['必须填写授予理由']]);
        }
        if (! DB::table('pt_subjects')->where('id', $sid)->exists()) {
            throw PartnerException::notFound('伙伴不存在');
        }
        $existing = DB::table('ps_partner_tags')->where('subject_id', $sid)->where('tag_code', $code)->where('status', 'ACTIVE')->when($mid, fn ($q) => $q->where('membership_id', $mid))->first();
        if ($existing) {
            DB::table('ps_partner_tags')->where('id', $existing->id)->update(['expires_at' => $exp, 'reason' => $reason, 'operator_id' => $userId, 'remind_at' => null, 'updated_at' => now()]);

            return DB::table('ps_partner_tags')->where('id', $existing->id)->first();
        }

        return $this->grantRow($sid, $mid, $d, 'MANUAL', $exp, $reason, $userId);
    }

    public function revokeManual(int $sid, int $id, string $reason, int $userId): object
    {
        $t = DB::table('ps_partner_tags')->where('id', $id)->where('subject_id', $sid)->first();
        if ($t === null) {
            throw PartnerException::notFound('标签不存在');
        }
        if ($t->status !== 'ACTIVE') {
            throw PartnerException::stateConflict((string) $t->status, ['ACTIVE']);
        }
        if (trim($reason) === '') {
            throw PartnerException::validation(['reason' => ['必须填写摘除理由']]);
        }
        $this->revokeRow($t, $reason, $userId, 'REVOKED');

        return DB::table('ps_partner_tags')->where('id', $id)->first();
    }

    private function grantRow(int $sid, ?int $mid, object $d, string $source, mixed $expires, string $reason, ?int $userId): object
    {
        $id = DB::table('ps_partner_tags')->insertGetId([
            'subject_id' => $sid, 'membership_id' => $mid, 'tag_code' => $d->code, 'source' => $source, 'status' => 'ACTIVE', 'granted_at' => now(),
            'expires_at' => $expires, 'reason' => mb_substr($reason, 0, 255), 'operator_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        PartnerEvents::emit('partner.tag.granted', ['subject_id' => $sid, 'membership_id' => $mid, 'tag_code' => $d->code], 'partner.tag.granted:'.$id);
        if ($d->visibility !== 'INTERNAL') {
            app(Notifier::class)->notify('score.tag_granted', app(Reviews::class)->partnerTo($sid), ['title' => '获得标签「'.$d->name.'」', 'content' => (string) ($d->description ?? ''), 'link' => 'partner-center_score', 'ref' => 'tag:'.$id]);
        }

        return DB::table('ps_partner_tags')->where('id', $id)->first();
    }

    private function revokeRow(object $t, string $reason, ?int $userId, string $status): void
    {
        DB::table('ps_partner_tags')->where('id', $t->id)->update(['status' => $status, 'revoked_at' => now(), 'revoked_reason' => mb_substr($reason, 0, 255), 'operator_id' => $userId ?? $t->operator_id, 'updated_at' => now()]);
        PartnerEvents::emit('partner.tag.revoked', ['subject_id' => (int) $t->subject_id, 'membership_id' => $t->membership_id, 'tag_code' => $t->tag_code], 'partner.tag.revoked:'.$t->id);
        app(Notifier::class)->resolveTodo('score:tag:'.$t->id);
    }

    /**
     * 主体的标签。$visibility：PUBLIC（企业端）| PARTNER（伙伴本人：含「整改中」）| INTERNAL（平台）
     * @return list<array>
     */
    public function of(int $sid, string $visibility = 'PUBLIC', ?int $mid = null, bool $withHistory = false): array
    {
        $vis = match ($visibility) { 'PUBLIC' => ['PUBLIC'], 'PARTNER' => ['PUBLIC', 'PARTNER'], default => ['PUBLIC', 'PARTNER', 'INTERNAL'] };
        $defs = DB::table('ps_tag_defs')->get()->keyBy('code');
        $rows = DB::table('ps_partner_tags')->where('subject_id', $sid)
            ->when(! $withHistory, fn ($q) => $q->where('status', 'ACTIVE'))
            ->when($mid !== null, fn ($q) => $q->where(fn ($q2) => $q2->where('membership_id', $mid)->orWhereNull('membership_id')))
            ->orderByDesc('id')->get();
        $out = [];
        $seen = [];
        foreach ($rows as $t) {
            $d = $defs[$t->tag_code] ?? null;
            if ($d === null || ! in_array($d->visibility, $vis, true)) {
                continue;
            }
            if (! $withHistory) {
                if (isset($seen[$t->tag_code])) {
                    continue; // 多身份同一标签只展示一次
                }
                $seen[$t->tag_code] = true;
            }
            $out[] = ['id' => (int) $t->id, 'code' => $t->tag_code, 'name' => $d->name, 'kind' => $d->kind, 'visibility' => $d->visibility, 'color' => $d->color,
                'priority' => (int) $d->priority, 'status' => $t->status, 'granted_at' => S::iso($t->granted_at), 'expires_at' => S::iso($t->expires_at),
                'reason' => $visibility === 'PUBLIC' ? null : $t->reason, 'rule_text' => $d->description, 'membership_id' => $t->membership_id ? (int) $t->membership_id : null];
        }
        usort($out, fn ($a, $b) => $b['priority'] <=> $a['priority']);

        return $out;
    }

    /** 差一点能拿到的标签：列出不满足的条件 */
    public function gaps(object $m): array
    {
        $snap = DB::table('ps_score_snapshots')->where('membership_id', $m->id)->orderByDesc('stat_date')->first();
        $fields = $this->fields($m, $snap);
        $have = DB::table('ps_partner_tags')->where('membership_id', $m->id)->where('status', 'ACTIVE')->pluck('tag_code')->all();
        $out = [];
        foreach ($this->defs(true) as $d) {
            if ($d->kind !== 'RULE' || $d->visibility !== 'PUBLIC' || in_array($d->code, $have, true)) {
                continue;
            }
            $gaps = [];
            foreach ((array) (S::arr($d->rule)['conds'] ?? []) as $c) {
                if (isset($c['conds'])) {
                    continue;
                }
                try {
                    if (! $this->evaluate(['op' => 'AND', 'conds' => [$c]], $fields)) {
                        $cur = $fields[$c['field']] ?? null;
                        $gaps[] = $c['field'].' 需 '.$c['cmp'].' '.(is_array($c['value']) ? implode('/', $c['value']) : $c['value']).'（当前 '.(is_array($cur) ? implode('/', $cur) : ($cur ?? '无数据')).'）';
                    }
                } catch (\InvalidArgumentException) {
                }
            }
            if ($gaps !== []) {
                $out[] = ['code' => $d->code, 'name' => $d->name, 'gaps' => $gaps];
            }
        }

        return $out;
    }
}
