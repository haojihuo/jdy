<?php

namespace App\Domain\Generation\Publishing;

use App\Domain\CubeBuild\BoundSession;
use App\Domain\Generation\Approver\ApproverFix;
use App\Domain\Generation\Approver\ApproverGap;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\Review\ReviewService;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\Stage;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Publish\ImportFailure;
use App\Publish\PlanLimits;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 发布的真实状态：发没发过、发到哪一步、差什么、为什么、现在能点哪个按钮。
 *
 * 每次都从会话、运行记录、最新蓝图现查现算，不另存一份 —— 页面按钮、对话里的回答、给模型看的事实是同一份，
 * 不会出现「顶上写着部分发布，AI 说还没发布」。这里只读，不做任何发布动作。
 */
final class PublishFacts
{
    /** 还在理解需求 / 排目录，没有东西可发布 */
    public const NOT_BUILT = 'not_built';

    /** 流水线正在生成或重新检查 */
    public const BUILDING = 'building';

    /** 从没发布过，自检有必须改的 */
    public const BLOCKED = 'blocked';

    /** 从没发布过，可以发布 */
    public const READY = 'ready';

    public const PUBLISHING = 'publishing';

    public const SYNCING = 'syncing';

    /** 上次发布一开始就失败，什么都没建出来 */
    public const FAILED = 'failed';

    /** 建好了一部分，还没发布完 */
    public const HALF = 'half';

    /** 已发布，只差几张报表 */
    public const PUBLISHED_GAP = 'published_gap';

    public const PUBLISHED = 'published';

    /** 已发布，有改动没同步 */
    public const PUBLISHED_DIRTY = 'published_dirty';

    /** 上次同步停在半路 */
    public const SYNC_INCOMPLETE = 'sync_incomplete';

    public const ARCHIVED = 'archived';

    /** 已经在用的几种状态 */
    public const IN_USE = [self::PUBLISHED, self::PUBLISHED_GAP, self::PUBLISHED_DIRTY, self::SYNC_INCOMPLETE, self::SYNCING];

    /** 上一次动作没成，用户问「怎么了」「再试试」时多半说的就是它 */
    public const TROUBLE = [self::FAILED, self::HALF, self::PUBLISHED_GAP, self::SYNC_INCOMPLETE, self::BLOCKED];

    /** 同样的故障连着出现几次，就不再劝人继续点 */
    public const STREAK_LIMIT = 2;

    /** 一趟任务最长跑多久（同 ImportRunService）；过了还没收尾就是断了 */
    private const STALE_MINUTES = 35;

    /** 给页面用：算不出来时返回 null，不影响会话接口 */
    public static function forClient(AiGenSession $session): ?array
    {
        try {
            return self::of($session);
        } catch (Throwable $e) {
            Log::warning('ai.publish_facts.failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null 不是工作台会话、或绑定了手建系统（不从这里发布）时为 null
     */
    public static function of(AiGenSession $session): ?array
    {
        if (! $session->isStudio() || BoundSession::bound((int) $session->company_id, (int) $session->id)) {
            return null;
        }

        $record = $session->latestBlueprint();
        $blueprint = Blueprint::fromArray($record?->blueprint_json);
        $phase = $session->phaseOrDerived();
        $import = self::lastRun($session, AiGenImportRun::KIND_IMPORT);
        $sync = self::lastRun($session, AiGenImportRun::KIND_SYNC);
        $gap = PublishGap::of($session);
        $issues = array_values(array_filter($blueprint->precheckIssues(), 'is_array'));
        $errors = array_values(array_filter($issues, static fn (array $i): bool => ($i['level'] ?? '') === 'error'));
        $dirty = $phase->isPublished() && $session->published_blueprint_id !== null
            && (int) $record?->id !== (int) $session->published_blueprint_id;
        $checking = $phase === SessionPhase::Generating || $phase === SessionPhase::Outlined
            || ($phase->isPublished() && $dirty && $errors === [] && ! $session->stage->isAtOrAfter(Stage::Import));

        $state = match (true) {
            $phase->isArchived() => self::ARCHIVED,
            self::alive($import) => self::PUBLISHING,
            self::alive($sync) => self::SYNCING,
            $phase->isPublished() && $sync?->status === ImportRunStatus::Incomplete => self::SYNC_INCOMPLETE,
            $phase->isPublished() && $dirty => self::PUBLISHED_DIRTY,
            $phase->isPublished() && $gap !== null => self::PUBLISHED_GAP,
            $phase->isPublished() => self::PUBLISHED,
            $gap !== null || self::diedMidway($import) => self::HALF,
            in_array($phase, [SessionPhase::Drafting, SessionPhase::Clarified], true) => self::NOT_BUILT,
            $checking => self::BUILDING,
            $errors !== [] || $phase === SessionPhase::NeedsFix => self::BLOCKED,
            $import?->status === ImportRunStatus::Failed => self::FAILED,
            default => self::READY,
        };

        // 上一趟同步推的就是现在这一版却没推完：改动还没到系统里
        $syncFailed = $state === self::PUBLISHED_DIRTY && $sync !== null && (int) $sync->blueprint_id === (int) $record?->id
            && $sync->status->isFinished() && $sync->status !== ImportRunStatus::Succeeded;
        $run = $syncFailed || $state === self::SYNC_INCOMPLETE || $state === self::SYNCING ? $sync : $import;
        $streak = self::streak($import);

        $facts = [
            'state' => $state,
            'built' => $gap['built'] ?? [],
            'missing' => array_values(array_map(static fn (array $m): string => (string) $m['text'], $gap['missing'] ?? [])),
            'items' => self::items($gap['items'] ?? []),
            'gap_via' => (string) ($gap['via'] ?? ''),
            // 还没建的里面，照现在的套餐建不了的：发布之前先说
            'plan_short' => $phase->isArchived() ? [] : PlanLimits::forecast($blueprint, (int) $session->company_id, app(ImportRunService::class)->latestIdMap($session)),
            'cause' => self::cause($gap),
            'streak' => $state === self::HALF ? $streak : 0,
            'checking' => $checking,
            'errors' => count($errors),
            'warnings' => count($issues) - count($errors),
            'first_errors' => array_map(static fn (array $i): string => (string) ($i['message'] ?? ''), array_slice($errors, 0, 5)),
            // 能先不建的那几样；从没发布过才给，已经在用的系统里「拿掉」等于删掉正在用的东西
            'skippable' => in_array($state, [self::BLOCKED, self::FAILED, self::READY], true) ? array_map(self::skipView(...), SkipBroken::plan($blueprint)) : [],
            'skipped' => array_map(self::skipView(...), ReviewService::skipped($session, $blueprint)),
            // 没有审批人的步骤：页面上给「选人 / 管理员审批 / 去掉」，打字也能答
            'approver_gaps' => $gaps = ApproverFix::gaps($session, $blueprint),
            // 同一份，页面三个按钮用的形状（和发布被拦时返回的 steps 一样）
            'approver_steps' => ApproverGap::choices($blueprint, $gaps),
            'unpublished' => $dirty,
            'sync_failed' => $syncFailed,
            'app_id' => (int) $session->target_system_app_id > 0 ? (int) $session->target_system_app_id : ($gap['app_id'] ?? null),
            'last_run' => $run === null ? null : [
                'id' => (int) $run->id,
                'kind' => (string) ($run->kind ?? AiGenImportRun::KIND_IMPORT),
                'status' => $run->status->value,
                'finished_at' => $run->finished_at?->toIso8601String(),
            ],
        ];
        $facts['actions'] = self::actions($facts);
        $facts['headline'] = PublishReply::headline($facts);

        return $facts;
    }

    /** 套餐挡下的一条都不少，其余的最多 8 条 */
    private static function items(array $items): array
    {
        $plan = array_filter($items, static fn (array $i): bool => $i['plan'] ?? false);

        return [...array_values($plan), ...array_slice(array_values(array_diff_key($items, $plan)), 0, 8)];
    }

    /** @return list<array{key: string, label: string}> 现在真能点的按钮；没有就是现在点什么都没用 */
    private static function actions(array $facts): array
    {
        $fix = [['key' => 'fix', 'label' => '让 AI 修一遍']];
        $blocked = $facts['errors'] > 0;
        if ($facts['skippable'] !== []) {
            array_unshift($fix, ['key' => 'publish_skip', 'label' => '先发布，有问题的先不建']);
        }

        return match ($facts['state']) {
            self::READY, self::FAILED => $blocked ? $fix : [['key' => 'publish', 'label' => '发布']],
            self::BLOCKED => $fix,
            self::HALF => match (true) {
                $blocked => $fix,
                $facts['checking'] => [],
                default => [['key' => 'resume', 'label' => '继续发布']],
            },
            self::PUBLISHED_GAP => [['key' => $facts['gap_via'] === 'sync' ? 'sync' : 'resume', 'label' => $facts['cause'] === 'plan' ? '补上没建的' : '补齐报表']],
            self::PUBLISHED_DIRTY => match (true) {
                $blocked => $fix,
                $facts['checking'] => [],
                default => [['key' => 'sync', 'label' => '同步到系统']],
            },
            self::SYNC_INCOMPLETE => [['key' => 'sync', 'label' => '重试同步']],
            default => [],
        };
    }

    /** @return array{name: string, reason: string} */
    private static function skipView(array $item): array
    {
        return ['name' => SkipBroken::label($item), 'reason' => (string) $item['reason']];
    }

    private static function lastRun(AiGenSession $session, string $kind): ?AiGenImportRun
    {
        return $session->importRuns()->where('kind', $kind)->orderByDesc('id')->first();
    }

    private static function alive(?AiGenImportRun $run): bool
    {
        return $run !== null && ! $run->status->isFinished()
            && $run->started_at !== null && $run->started_at->gt(now()->subMinutes(self::STALE_MINUTES));
    }

    /** 任务断了、没来得及收尾：建过东西的按「没发布完」说 */
    private static function diedMidway(?AiGenImportRun $run): bool
    {
        return $run !== null && ! $run->status->isFinished() && ! self::alive($run) && (int) $run->target_system_app_id > 0;
    }

    /** platform = 平台故障；design = 有几项被退回，要改；quota / empty = 报表的额度或数据；'' = 不知道 */
    private static function cause(?array $gap): string
    {
        return match ($gap['reason'] ?? '') {
            'downstream_unavailable' => 'platform',
            'needs_fix' => 'design',
            'plan' => 'plan',
            'data_factory_quota' => 'quota',
            'data_flow_source_empty' => 'empty',
            'data_factory_mixed' => 'quota_empty',
            'publish_stopped' => array_filter($gap['items'] ?? [], static fn (array $i): bool => $i['kind'] === ImportFailure::KIND_NEEDS_FIX) !== [] ? 'design' : 'platform',
            default => '',
        };
    }

    private static function streak(?AiGenImportRun $run): int
    {
        return (int) ((is_array($run?->progress_json) ? $run->progress_json : [])['streak']['count'] ?? 0);
    }

    /**
     * 这一趟收尾时算：和上一趟失败得一模一样（同样的几项、都是平台故障）就加一，换了样或成了就清零。
     *
     * @param  array<int, mixed>  $errors
     * @return array{sig: string, count: int}|null
     */
    public static function nextStreak(AiGenImportRun $run, ImportRunStatus $status, array $errors): ?array
    {
        if (! in_array($status, [ImportRunStatus::Failed, ImportRunStatus::PartiallySucceeded], true)) {
            return null;
        }
        $keys = [];
        foreach ($errors as $e) {
            if (! is_array($e)) {
                continue;
            }
            $kind = ImportFailure::kindOf($e);
            if ($kind === ImportFailure::KIND_NEEDS_FIX) {
                return null;
            }
            if ($kind === ImportFailure::KIND_RETRYABLE) {
                $keys[] = ($e['step'] ?? '').'|'.($e['object_key'] ?? '');
            }
        }
        if ($keys === []) {
            return null;
        }
        sort($keys);
        $sig = md5(implode("\n", $keys));
        $last = (is_array($run->progress_json) ? $run->progress_json : [])['streak'] ?? null;

        return ['sig' => $sig, 'count' => (is_array($last) && ($last['sig'] ?? '') === $sig ? (int) $last['count'] : 0) + 1];
    }

    /** 给模型看的一小段事实：回答、改动说明都以它为准 */
    public static function forPrompt(AiGenSession $session): string
    {
        $facts = self::forClient($session);

        return $facts === null ? '' : $facts['headline']
            .' 发布和同步只能由用户点按钮：不要说你来发布、已经帮他发布，也不要问他要不要你发布。';
    }
}
