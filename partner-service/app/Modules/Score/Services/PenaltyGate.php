<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Services\DualReview;
use App\Modules\Score\Support\Defaults;
use App\Modules\Score\Support\S;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 处罚规则、评分设置改严要两个人（契约 61 §8）。自动处罚不经过人，改成「自动」或调低自动的门槛等于绕开人工冻结的双人审批。
 * 只改松、关掉自动：一个人就行，照旧记审计。说不清是严是松的（换标记、换档位）按改严处理。
 */
final class PenaltyGate
{
    private const RULE_KEYS = ['mode', 'enabled', 'shadow_exempt', 'expel', 'flag', 'trigger'];

    public function __construct(private readonly Settings $settings, private readonly DualReview $review) {}

    public static function register(): void
    {
        DualReview::executor('SCORE_RULE', static fn (array $p, object $req): array => app(self::class)->applyRule($p));
        DualReview::executor('SCORE_SETTINGS', static fn (array $p, object $req): array => app(self::class)->applySettings($p, (int) $req->requested_by));
    }

    /** 改完以后会自动处罚，并且比改之前更容易触发 */
    public function ruleTightens(object $row, array $upd): bool
    {
        $old = $this->rule($row);
        $new = $this->rule((object) ($upd + (array) $row));
        if (! $this->auto($new)) {
            return false;
        }
        if (! $this->auto($old)) {
            return true;
        }
        if ($new['flag'] !== $old['flag'] || ($new['expel'] && ! $old['expel']) || ($new['shadow_exempt'] && ! $old['shadow_exempt'])) {
            return true;
        }
        [$a, $b] = [$old['trigger'], $new['trigger']];
        if ($row->action === 'CLEAR_FLAG') {
            return $a != $b; // 自动解除限制：解除冻结本来也要两个人
        }

        return ($b['band'] ?? 'D') !== ($a['band'] ?? 'D') || ($b['event'] ?? '') !== ($a['event'] ?? '')
            || (float) ($b['below'] ?? 0) > (float) ($a['below'] ?? 0) || max(1, (int) ($b['days'] ?? 1)) < max(1, (int) ($a['days'] ?? 1));
    }

    public function requestRule(Request $r, object $row, array $upd): int
    {
        return $this->review->request($r, 'SCORE_RULE', 'score_rule', (string) $row->code, ['code' => $row->code, 'name' => $row->name, 'before' => $this->rule($row), 'changes' => $upd], (string) $r->input('reason', ''));
    }

    private function applyRule(array $p): array
    {
        DB::transaction(function () use ($p): void {
            $row = DB::table('ps_penalty_rules')->where('code', $p['code'])->lockForUpdate()->first();
            $row !== null && $done = $this->rule($row) == $this->rule((object) ($p['changes'] + (array) $row));
            if (! empty($done)) {
                return; // 两个人同时批准，另一个已经改好了
            }
            if ($row === null || $this->rule($row) != $p['before']) {
                throw new RuntimeException('等待批准期间这条规则又被改过，没有执行，请重新提交');
            }
            DB::table('ps_penalty_rules')->where('code', $p['code'])->update($p['changes'] + ['updated_at' => now()]);
        });

        return ['code' => $p['code'], 'changes' => $p['changes']];
    }

    /** 有自动规则在用时：打开处罚总开关、提前结束影子期、缩短新模型缓冲期，都会让自动处罚更早发生 */
    public function settingsTighten(array $in): bool
    {
        $auto = DB::table('ps_penalty_rules')->where('enabled', true)->where('mode', 'AUTO')->get(['action', 'shadow_exempt']);
        if ($auto->every(static fn ($r) => (bool) $r->shadow_exempt)) {
            return false;
        }
        $old = $this->settings->all();
        $new = $this->merged($in);
        $end = static function (array $s): int {
            $days = (int) $s['shadow_days'];

            return $days <= 0 ? 0 : (S::parse($s['shadow_started_at']) ?? S::now())->addDays($days)->getTimestamp();
        };

        return (! empty($new['uses']['effects']) && empty($old['uses']['effects']))
            || ($end($old) > S::now()->getTimestamp() && $end($new) < $end($old))
            || (int) $new['model_buffer_days'] < (int) $old['model_buffer_days'];
    }

    public function requestSettings(Request $r, array $in): int
    {
        $in = array_intersect_key($in, Defaults::settings());

        return $this->review->request($r, 'SCORE_SETTINGS', 'score_settings', 'global', ['before' => array_intersect_key($this->settings->all(), $in), 'changes' => $in], (string) $r->input('reason', ''));
    }

    private function applySettings(array $p, int $by): array
    {
        $this->settings->flush();
        if ($this->merged($p['changes']) == $this->settings->all()) {
            return ['changes' => $p['changes']]; // 两个人同时批准，另一个已经改好了
        }
        if (array_intersect_key($this->settings->all(), $p['changes']) != $p['before']) {
            throw new RuntimeException('等待批准期间设置又被改过，没有执行，请重新提交');
        }
        $this->settings->put($p['changes'], $by);

        return ['changes' => $p['changes']];
    }

    /** 和 Settings::all 的合并方式一致 */
    private function merged(array $in): array
    {
        $def = Defaults::settings();
        $out = $this->settings->all();
        foreach (array_intersect_key($in, $def) as $k => $v) {
            $out[$k] = is_array($def[$k]) && is_array($v) ? array_replace($def[$k], $v) : $v;
        }

        return $out;
    }

    private function auto(array $r): bool
    {
        return $r['enabled'] && $r['mode'] === 'AUTO';
    }

    private function rule(object $row): array
    {
        $out = array_intersect_key((array) $row, array_flip(self::RULE_KEYS));
        foreach (['enabled', 'shadow_exempt', 'expel'] as $k) {
            $out[$k] = (bool) $out[$k];
        }
        $out['trigger'] = S::arr($row->trigger);

        return $out;
    }
}
