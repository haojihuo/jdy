<?php

namespace App\Domain\Generation\Review;

use App\Domain\CubeBuild\BoundSession;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Publishing\PublishFacts;
use App\Domain\Generation\Publishing\SkipBroken;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 检查器的外层：现查现算、同类合并、「不用管」、一键修。
 *
 * 结果不存（改完蓝图自然就变），只存客户点过「不用管」的键。
 */
class ReviewService
{
    /** 同一条规则在几张单上都有时合成一条 */
    private const MERGE_FROM = 3;

    /** 先说会出事的，再说省事的 */
    private const ORDER = ['approver_self', 'approver_empty', 'no_approval', 'guessed_empty', 'step_skip', 'step_unfilled', 'step_unsure', 'no_rollback', 'tier_empty', 'tier_order', 'next_step', 'no_ending', 'alone', 'carry_none', 'carry_more', 'due_date'];

    private const KEEP_DISMISSED = 400;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly BlueprintEdit $edit,
    ) {}

    /** 给会话接口用：还没生成好、算不出来都返回 null，不影响别的 */
    public static function forClient(AiGenSession $session): ?array
    {
        try {
            return self::of($session);
        } catch (Throwable $e) {
            Log::warning('ai.review.failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** @return array{items: list<array<string, mixed>>, total: int, dismissed: int}|null */
    public static function of(AiGenSession $session): ?array
    {
        if (! self::ready($session)) {
            return null;
        }
        $off = self::dismissed($session);
        $all = FlowReview::check(Blueprint::fromArray($session->latestBlueprint()?->blueprint_json));
        $live = array_values(array_filter($all, static fn (array $f): bool => ! isset($off[$f['key']])));
        $items = self::present($live);

        $todo = self::todo($session);
        $left = array_values(array_filter($todo, static fn (array $i): bool => ! isset($off[$i['key']])));
        $items = [...$left, ...$items];

        return ['items' => $items, 'total' => count($items), 'dismissed' => count($all) - count($live) + count($todo) - count($left)];
    }

    // ---------- 发布时先不建的 ----------

    /** @return list<array<string, mixed>> 发布时先没建、到现在也没补上的 */
    public static function skipped(AiGenSession $session, ?Blueprint $bp = null): array
    {
        $list = array_values(array_filter((array) (($session->review_json ?? [])['skipped'] ?? []), 'is_array'));
        if ($list === []) {
            return [];
        }
        $bp ??= Blueprint::fromArray($session->latestBlueprint()?->blueprint_json);

        return array_values(array_filter($list, static fn (array $i): bool => ! SkipBroken::present($bp, $i)));
    }

    /** @return list<array<string, mixed>> */
    private static function todo(AiGenSession $session): array
    {
        return array_map(static function (array $i): array {
            $key = 'skipped:'.substr(sha1($i['kind'].'|'.$i['id']), 0, 12);

            return [
                'key' => $key, 'keys' => [$key], 'rule' => 'skipped', 'group' => 'todo',
                'text' => SkipBroken::label($i).'发布时先没建：'.$i['reason'],
                'confirm' => false,
                'places' => $i['form'] === '' ? [] : [['form' => $i['form'], 'name' => $i['form_name'], 'field' => '']],
                'fix' => ['type' => 'ask', 'label' => '补上', 'ask' => SkipBroken::ask($i)],
            ];
        }, self::skipped($session));
    }

    /**
     * 「先发布，有问题的先不建」的第一步：重新算哪些能跳、拿掉、存成新的一版、重新自检。
     * 不在这里发布——发布照旧由人点了走原来的接口，那边的几道检查一道不少。
     *
     * @return array{removed: list<string>, record: AiGenBlueprint|null}
     *
     * @throws StageConflictException
     */
    public function skipBroken(AiGenSession $session, ?int $userId): array
    {
        $facts = PublishFacts::of($session);
        if ($facts === null || $facts['skippable'] === []) {
            throw new StageConflictException('现在没有可以先不建的内容，请先把自检里要改的改好。', 422);
        }
        $this->edit->assertIdle($session);

        $bp = $this->blueprints->latest($session);
        $prints = array_count_values(array_map(static fn (array $p): string => (string) ($p['__columnKey'] ?? ''), $bp->printTemplates()));
        $items = array_map(static fn (array $i): array => $i + ['only' => ($prints[$i['form']] ?? 0) === 1], SkipBroken::plan($bp));
        $ids = array_column($items, 'id');

        $saved = $this->edit->save($session, SkipBroken::strip($bp), $userId);
        $this->store($session, static fn (array $r): array => ['skipped' => array_slice([
            ...array_values(array_filter((array) ($r['skipped'] ?? []), static fn ($o): bool => is_array($o) && ! in_array($o['id'] ?? '', $ids, true))),
            ...$items,
        ], -50)] + $r);

        $say = "这几样有问题，先不建，别的照常：\n"
            .implode("\n", array_map(static fn (array $i): string => '- '.SkipBroken::label($i).'：'.$i['reason'], $items))
            ."\n以后想补，在检查建议里点「补上」。";
        $this->sessions->recordMessage($session, $session->stage, 'system', $say)
            ->update(['blueprint_id' => $saved->id, 'payload_json' => ['card' => 'publish_skip', 'by' => $userId]]);

        return ['removed' => array_map(SkipBroken::label(...), $items), 'record' => $saved];
    }

    /** 工作台建的、已经生成好的才查；正在生成时查到的都是半成品 */
    private static function ready(AiGenSession $session): bool
    {
        return $session->isStudio()
            && in_array($session->phaseOrDerived(), [SessionPhase::Ready, SessionPhase::Published], true)
            && ! BoundSession::bound((int) $session->company_id, (int) $session->id);
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    private static function present(array $findings): array
    {
        $by = [];
        foreach ($findings as $f) {
            $by[$f['rule']][] = $f;
        }
        $out = [];
        foreach (self::ORDER as $rule) {
            $list = $by[$rule] ?? [];
            $merge = count($list) >= ($rule === 'due_date' ? 2 : self::MERGE_FROM) && self::mergedText($rule, []) !== '';
            foreach ($merge ? [$list] : array_map(static fn (array $f): array => [$f], $list) as $group) {
                $first = $group[0];
                $fix = $first['fix'];
                if ($fix !== null) {
                    $fix = ['type' => $fix['type'], 'label' => $fix['label'].(count($group) > 1 && $fix['type'] === 'program' ? '（'.count($group).' 处）' : '')]
                        + ($fix['type'] === 'program'
                            ? ['preview' => array_map(static fn (array $f): string => '「'.$f['form_name'].'」：'.$f['fix']['preview'], $group)]
                            : ['ask' => $fix['ask']]);
                }
                $names = array_values(array_unique(array_column($group, 'form_name')));
                $out[] = [
                    'key' => $merge ? $rule.':all' : $first['key'],
                    'keys' => array_column($group, 'key'),
                    'rule' => $rule,
                    'group' => $first['group'],
                    'text' => $merge ? self::mergedText($rule, $names) : $first['text'],
                    'confirm' => $first['confirm'],
                    // 点一下跳过去看：合并的给前几张
                    'places' => array_map(static fn (array $f): array => ['form' => $f['form'], 'name' => $f['form_name'], 'field' => $f['other'] === '' ? $f['field'] : ''],
                        array_slice(array_values(array_column($group, null, 'form')), 0, 6)),
                    'fix' => $fix,
                ];
            }
        }

        return $out;
    }

    private static function mergedText(string $rule, array $names): string
    {
        $n = count($names);
        $which = '「'.implode('」「', array_slice($names, 0, 3)).'」'.($n > 3 ? "等 {$n} 张单" : '');

        return match ($rule) {
            'approver_self' => "{$which}的审批人可以是提交人自己，等于自己批自己的单。",
            'approver_empty' => "{$which}的审批人可以不填，空着提交这一步可能没人批。",
            'step_skip' => "{$which}有审批步骤找不到审批人时会直接跳过，等于没人审就通过。",
            'step_unfilled' => "{$which}有该审批人填的内容，但审批时改不了。",
            'no_rollback' => "{$which}的审批不能退回，单子填错了只能拒绝，提单的人要重新填一张。",
            'carry_none', 'carry_more' => "{$which}选了关联的数据以后，同名的内容还要手填，其实可以自动带出来。",
            'due_date' => "{$which}有到期、截止这类日子，快到时没有提醒，要靠人自己记得看。",
            default => '',
        };
    }

    // ---------- 不用管 ----------

    /** @return array<string, true> */
    private static function dismissed(AiGenSession $session): array
    {
        return array_fill_keys(array_map('strval', (array) (($session->review_json ?? [])['dismissed'] ?? [])), true);
    }

    /** @param list<string> $keys */
    public function dismiss(AiGenSession $session, array $keys): void
    {
        $this->store($session, static fn (array $r): array => ['dismissed' => array_slice(array_values(array_unique([...(array) ($r['dismissed'] ?? []), ...$keys])), -self::KEEP_DISMISSED)] + $r);
    }

    public function restore(AiGenSession $session): void
    {
        $this->store($session, static fn (array $r): array => ['dismissed' => []] + $r);
    }

    /** 行锁里读改写：两个人同时点，后写的不能把前一个的冲掉 */
    private function store(AiGenSession $session, callable $change): void
    {
        DB::transaction(static function () use ($session, $change): void {
            $row = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();
            $row?->update(['review_json' => $change((array) ($row->review_json ?? []))]);
        });
        $session->refresh();
    }

    // ---------- 一键修 ----------

    /**
     * 程序改，不调模型。改的内容按最新蓝图现算，浏览器只说「修哪几条」。
     *
     * @param  list<string>  $keys
     * @return array{fixed: int, record: AiGenBlueprint|null}
     *
     * @throws StageConflictException
     */
    public function fix(AiGenSession $session, array $keys, ?int $userId): array
    {
        if (! self::ready($session)) {
            throw StageConflictException::modifyNotAllowed($session->phaseOrDerived()->label());
        }
        $this->edit->assertIdle($session);

        $record = $this->blueprints->latestRecord($session);
        $bp = Blueprint::fromArray($record?->blueprint_json);
        $done = [];
        foreach ($keys as $key) {
            // 前一条修完，后一条的依据可能变了，每条都重新找
            $finding = array_column(FlowReview::check($bp), null, 'key')[$key] ?? null;
            if ($finding === null || ($finding['fix']['type'] ?? '') !== 'program') {
                continue;
            }
            $next = ReviewFixes::apply($bp, $finding);
            if (isset(array_column(FlowReview::check($next), null, 'key')[$key])) {
                continue;
            }
            $bp = $next;
            $done[] = '「'.$finding['form_name'].'」：'.$finding['fix']['preview'];
        }
        if ($done === []) {
            return ['fixed' => 0, 'record' => null];
        }

        $published = $session->phaseOrDerived()->isPublished();
        $saved = $this->edit->save($session, $bp, $userId);

        $say = '改好了 '.count($done)." 处：\n".implode("\n", array_map(static fn (string $d): string => '- '.$d, array_slice($done, 0, 8)))
            .(count($done) > 8 ? "\n- 还有 ".(count($done) - 8).' 处同样的改动' : '')
            .($published ? "\n\n正在用的系统还没变，点「同步到系统」才会生效。" : '');
        $this->sessions->recordMessage($session, $session->stage, 'system', $say)
            ->update(['blueprint_id' => $saved->id, 'payload_json' => ['card' => 'review_fix']]);

        return ['fixed' => count($done), 'record' => $saved];
    }
}
