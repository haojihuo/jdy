<?php

namespace App\Billing\Release;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;

/**
 * 规则版本（契约 67 §3、§4）。
 *  - 只管第一版规则生效以后到期的订阅，靠 effective_from 和到期时间比，不靠人记；
 *  - 天数按「到期那一刻生效的版本」取，之后的版本只能让日期变晚（取最大值）。
 */
final class ReleaseRules
{
    /** 连续这么多批真实清除顺利，才允许改成自动放行 */
    public const GOOD_BATCHES_FOR_AUTO = 3;

    /** @return list<object> 从旧到新 */
    private function all(): array
    {
        return DB::table('rel_rules')->orderBy('version')->get()
            ->each(static function (object $r): void {
                $r->config = array_replace(ReleaseConfig::DEFAULTS, (array) json_decode((string) $r->config, true));
            })->all();
    }

    public function active(): ?object
    {
        $all = $this->all();

        return $all === [] ? null : end($all);
    }

    /** 第一版规则的生效时间：早于它到期的一律不管；null = 还没有规则 */
    public function start(): ?string
    {
        return DB::table('rel_rules')->min('effective_from');
    }

    /** @return array{version: int, buffer_days: int, keep_days: int}|null 这个到期时间该按什么天数算；null = 不归规则管 */
    public function daysFor(string $expiredAt): ?array
    {
        $at = Day::at($expiredAt);
        $base = null;
        $later = [];
        foreach ($this->all() as $r) {
            if (Day::at($r->effective_from)->lte($at)) {
                $base = $r;
                $later = [];
            } elseif ($base !== null) {
                $later[] = $r;
            }
        }
        if ($base === null) {
            return null;
        }
        $max = static fn (string $k): int => max(array_map(static fn (object $r): int => (int) $r->config[$k], [$base, ...$later]));

        return ['version' => (int) $base->version, 'buffer_days' => $max('plan.buffer_days'), 'keep_days' => $max('plan.keep_days')];
    }

    /** 最近连续几批真实清除全部成功 */
    public function goodBatches(): int
    {
        $n = 0;
        foreach (DB::table('rel_batches')->where('kind', 'PURGE')->whereNotNull('approved_at')->where('status', '!=', 'APPROVED')->orderByDesc('id')->limit(20)->get() as $b) {
            $rep = (array) json_decode((string) $b->report, true);
            if ($b->status !== 'DONE' || ($rep['ok'] ?? null) !== true || (int) ($rep['purged'] ?? 0) < 1) {
                break;
            }
            $n++;
        }

        return $n;
    }

    /** @param array<string, mixed> $in @return array<string, mixed> 校验后的整份配置 */
    public function validated(array $in): array
    {
        $cfg = ReleaseConfig::normalize($in, $this->active()?->config ?? ReleaseConfig::DEFAULTS);
        if ($cfg['batch.approval'] === 'auto' && $this->goodBatches() < self::GOOD_BATCHES_FOR_AUTO) {
            throw BillingException::invalid('RELEASE_AUTO_NOT_ALLOWED', '要连续 '.self::GOOD_BATCHES_FOR_AUTO.' 批人工批准的清除都顺利，才能改成自动');
        }

        return $cfg;
    }

    /** @param array<string, mixed> $in @return array<string, mixed> 影响预览，不改任何东西 */
    public function preview(array $in): array
    {
        $cur = $this->active();
        $cfg = $this->validated($in);
        $items = [];
        $same = 0;
        foreach (DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', ['BUFFER', 'KEPT'])->orderBy('id')->get() as $c) {
            [$field, $new] = $this->target($c, $cfg);
            if ($new > $c->$field) {
                $items[] = ['company_id' => (int) $c->company_id, 'field' => $field, 'before' => substr((string) $c->$field, 0, 10), 'after' => $new];
            } else {
                $same++;
            }
        }

        return [
            'diff' => ReleaseConfig::diff($cur?->config ?? [], $cfg), 'later' => count($items), 'unchanged' => $same, 'items' => array_slice($items, 0, 100),
            'note' => $cur === null
                ? '第一版规则：只对批准以后到期的企业生效，以前到期的不处理'
                : count($items).' 家的日期会变晚，'.$same.' 家不变；没有任何一家会变早',
        ];
    }

    /** custops 双人批完后调。同一张单重放返回第一次的结果。 @param array<string, mixed> $in */
    public function apply(array $in, int $baseVersion, int $requestId, int $submittedBy, int $approvedBy, string $reason): object
    {
        Runtime::twoPersons($submittedBy, $approvedBy);

        return DB::transaction(function () use ($in, $baseVersion, $requestId, $submittedBy, $approvedBy, $reason): object {
            DB::table('rel_runtime')->where('id', 1)->lockForUpdate()->first(); // 串行
            $done = DB::table('rel_rules')->where('request_id', $requestId)->first();
            if ($done !== null) {
                return $done;
            }
            $cur = $this->active();
            if ((int) ($cur->version ?? 0) !== $baseVersion) {
                throw BillingException::conflict('STALE_VERSION', '规则在这期间改过了，请重新提交', ['version' => (int) ($cur->version ?? 0)]);
            }
            $cfg = $this->validated($in);
            // 生效时间 = 批准这一刻，不能倒退
            $from = Day::now();
            if ($cur !== null && Day::at($cur->effective_from)->gt($from)) {
                throw BillingException::conflict('RELEASE_CLOCK', '服务器时间比上一版规则还早，请先核对时间');
            }
            DB::table('rel_rules')->where('status', 'ACTIVE')->update(['status' => 'RETIRED', 'updated_at' => now()]);
            DB::table('rel_rules')->insert([
                'version' => $baseVersion + 1, 'config' => json_encode($cfg, JSON_UNESCAPED_UNICODE), 'effective_from' => now(), 'status' => 'ACTIVE',
                'request_id' => $requestId, 'submitted_by' => $submittedBy, 'approved_by' => $approvedBy, 'reason' => mb_substr($reason, 0, 500),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $moved = 0;
            foreach (DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', ['BUFFER', 'KEPT'])->lockForUpdate()->get() as $c) {
                [$field, $new] = $this->target($c, $cfg);
                // 只许变晚：条件写进更新语句
                $n = DB::table('rel_cases')->where('id', $c->id)->whereIn('status', ['BUFFER', 'KEPT'])->whereDate($field, '<', $new)
                    ->update([$field => $new, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
                if ($n === 1) {
                    $moved++;
                    Events::add((int) $c->id, 'DATE_LATER', $c->status, $c->status, ['field' => $field, 'before' => substr((string) $c->$field, 0, 10), 'after' => $new, 'rule_version' => $baseVersion + 1], 'user:'.$approvedBy);
                }
            }
            Events::add(0, 'RULE_ACTIVATED', null, null, ['version' => $baseVersion + 1, 'request_id' => $requestId, 'moved' => $moved], 'user:'.$approvedBy);

            return DB::table('rel_rules')->where('request_id', $requestId)->first();
        });
    }

    /** @param array<string, mixed> $cfg @return array{string, string} */
    private function target(object $c, array $cfg): array
    {
        return $c->status === 'BUFFER'
            ? ['due_on', Day::add((string) $c->expired_on, (int) $cfg['plan.buffer_days'])]
            : ['keep_until', Day::add(Day::of((string) $c->frozen_at), (int) $cfg['plan.keep_days'])];
    }
}
