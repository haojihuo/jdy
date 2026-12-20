<?php

namespace App\Modules\Delegation\Http\Controllers;

use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\ReviewComments;
use App\Modules\Delegation\Support\Scope;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 三端控制器共用：开关、委托会话拦截、分页、时间线 / 人员 / 会话的形状。
 */
trait Concerns
{
    /**
     * 所有企业端 / 伙伴端接口的第一道门：
     *  - 委托功能开关（Z11）关着一律 FEATURE_DISABLED；
     *  - 委托会话（网关盖了 X-Delegate-Id）不能调委托管理接口——否则伙伴员工拿着进入客户企业的 token
     *    就能以「客户企业成员」身份看 / 改委托单（越权）。
     */
    protected function gate(Request $r): void
    {
        if (! (bool) config('partner.delegation_enabled', false)) {
            throw PartnerException::featureDisabled('delegation');
        }
        if ($r->attributes->get('delegate_id') || $r->attributes->get('real_user_id')) {
            throw new PartnerException('DELEGATE_SESSION_FORBIDDEN', '委托会话不能管理委托单，请退出委托模式后再操作', 403);
        }
    }

    protected function companyId(Request $r): int
    {
        return (int) $r->attributes->get('company_id');
    }

    protected function userId(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }

    /** @return array{0:int, 1:int} */
    protected function paging(Request $r, int $max = 100): array
    {
        return [max(1, (int) $r->query('page', 1)), max(1, min($max, (int) $r->query('page_size', $r->query('size', 20))))];
    }

    protected function timeline(object $d): array
    {
        $names = $this->staffNames($d);

        return DB::table('dlg_events')->where('delegation_id', $d->id)->orderBy('seq')->limit(1000)->get()->map(fn ($e) => [
            'seq' => (int) $e->seq, 'event' => (string) $e->event, 'actor_side' => $e->actor_side,
            'actor_name' => $e->actor_user_id ? ($names[(int) $e->actor_user_id] ?? null) : ($e->actor_side === 'system' ? '系统' : null),
            'from_status' => $e->from_status, 'to_status' => $e->to_status, 'payload' => Clock::decode($e->payload_json),
            'created_at' => DelegationService::iso($e->created_at),
        ])->all();
    }

    protected function staff(object $d): array
    {
        return DB::table('dlg_staff')->where('delegation_id', $d->id)->orderBy('side')->orderBy('id')->get()->map(fn ($s) => [
            'user_id' => (int) $s->user_id, 'name' => $s->display_name, 'mobile_tail' => null, 'role' => (string) $s->role,
            'side' => (string) $s->side, 'status' => (string) $s->status, 'first_entered_at' => DelegationService::iso($s->first_entered_at),
        ])->all();
    }

    protected function sessions(object $d): array
    {
        $names = $this->staffNames($d);

        return DB::table('dlg_sessions')->where('delegation_id', $d->id)->orderByDesc('id')->limit(500)->get()->map(fn ($s) => [
            'id' => (int) $s->id, 'user_id' => (int) $s->user_id, 'user_name' => $names[(int) $s->user_id] ?? null, 'target_kind' => (string) $s->target_kind,
            'ip' => $s->ip, 'ua' => $s->ua, 'issued_at' => DelegationService::iso($s->issued_at), 'last_seen_at' => DelegationService::iso($s->last_seen_at),
            'expires_at' => DelegationService::iso($s->expires_at), 'revoked_at' => DelegationService::iso($s->revoked_at), 'revoke_reason' => $s->revoke_reason,
        ])->all();
    }

    /** @return array<int, ?string> */
    private function staffNames(object $d): array
    {
        $out = [];
        foreach (DB::table('dlg_staff')->where('delegation_id', $d->id)->get(['user_id', 'display_name']) as $s) {
            $out[(int) $s->user_id] = $s->display_name;
        }

        return $out;
    }

    /**
     * 提交记录。comments 原样给（兼容旧前端），另给统一后的 comment（总体意见）/ comment_items（逐对象意见），伙伴侧和企业侧都按这两个字段展示。
     * 带上委托单时，数据维护类再给 data_summary：这一轮（上一次提交之后到这次提交）网关登记成功的数据变更条数，
     * 企业审核数据维护委托时据此核对（这类委托没有沙箱差异，P0-1）。
     */
    protected function submissionShape(object $s, ?object $d = null): array
    {
        $raw = $s->comments_json !== null ? json_decode((string) $s->comments_json, true) : null;
        $c = ReviewComments::split($raw);
        $out = [
            'id' => (int) $s->id, 'round' => (int) $s->round, 'status' => (string) $s->status, 'partner_note' => $s->partner_note,
            'diff_id' => $s->diff_id ?? null,
            'lint' => Clock::decode($s->lint_json), 'summary' => $s->summary_json !== null ? Clock::decode($s->summary_json) : null,
            'reviewer_user_id' => $s->reviewer_user_id !== null ? (int) $s->reviewer_user_id : null,
            'comments' => $raw,
            'comment' => $c['comment'] !== '' ? $c['comment'] : null,
            'comment_items' => (object) $c['items'],
            'created_at' => DelegationService::iso($s->created_at), 'reviewed_at' => DelegationService::iso($s->reviewed_at),
        ];
        if ($d !== null && Scope::hasData(Clock::decode($d->types))) {
            $out['data_summary'] = $this->dataSummary($s);
        }

        return $out;
    }

    /** @return array{create:int, update:int, delete:int, total:int, rolled_back:int} */
    private function dataSummary(object $s): array
    {
        $prev = DB::table('dlg_submissions')->where('delegation_id', $s->delegation_id)->where('id', '<', $s->id)->orderByDesc('id')->value('created_at');
        $q = DB::table('dlg_data_changes')->where('delegation_id', $s->delegation_id)->where('status', 'applied')->where('created_at', '<=', $s->created_at);
        if ($prev !== null) {
            $q->where('created_at', '>', $prev);
        }
        $by = (clone $q)->select('op', DB::raw('count(*) as c'))->groupBy('op')->pluck('c', 'op')->all();
        $out = ['create' => (int) ($by['create'] ?? 0), 'update' => (int) ($by['update'] ?? 0), 'delete' => (int) ($by['delete'] ?? 0)];

        return $out + ['total' => array_sum($out), 'rolled_back' => (clone $q)->whereNotNull('rolled_back_at')->count()];
    }

    protected function reason(Request $r, bool $required = true): string
    {
        $v = trim((string) $r->input('reason', ''));
        if ($required && $v === '') {
            throw PartnerException::validation(['reason' => ['请填写原因']]);
        }

        return mb_substr($v, 0, 255);
    }
}
