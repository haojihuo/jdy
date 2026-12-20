<?php

namespace App\Page\Assistant;

use App\Billing\AiService;
use App\Billing\PageBilling;
use App\Billing\QuotaDenied;
use App\Llm\ModelGateway;
use App\Models\AssistEvent;
use App\Models\AssistMessage;
use App\Models\AssistRun;
use App\Models\AssistShot;
use App\Models\AssistThread;
use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Assistant\Shot\ShotTaker;
use App\Page\Platform\CompanyClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 页面助手对外的那一面（接口在 AssistantController，约定在 docs/assistant-api.md）。
 * 这里的操作都是马上回的：收下一句话就排一轮任务，干活在后台进程里（Runner）。
 *
 * 调用方（控制器）已经核对过：页面是本企业的、调用的人有设计权限、这家企业在名单里。
 * 页面、任务、事件都按企业隔离（模型上的 BelongsToCompany），别的企业的号在这里查不到。
 */
final class Assistant
{
    public function __construct(
        private readonly EventLog $events,
        private readonly ModelGateway $gateway,
        private readonly AiService $ai,
        private readonly CompanyClient $company,
        private readonly Tools $tools,
        private readonly RunCloser $closer,
        private readonly Prompt $prompt,
        private readonly PageBilling $billing,
        private readonly \App\Page\Admin\AssistAccess $access,
    ) {}

    /** 这家企业在不在开放范围里（平台后台 X5：pg_settings 的 assist_access，没配用 .env 的 PAGE_AI_COMPANIES） */
    public function opened(int $companyId): bool
    {
        return $this->access->allows($companyId);
    }

    /** 这家企业能不能用。能用回 null，不能用回一句给人看的原因 */
    public function disabledReason(int $companyId): ?string
    {
        $closed = $this->access->reasonFor($companyId);
        if ($closed !== null) {
            return $closed;
        }
        if (! $this->gateway->configured()) {
            return '页面助手还没有配置好（服务器上没有模型密钥）。';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function state(Page $page, int $userId): array
    {
        $reason = $this->disabledReason($page->company_id);
        $thread = AssistThread::query()->where('page_id', $page->id)->first();
        $active = $this->active($page);
        $last = $active ?? AssistRun::query()->where('page_id', $page->id)->orderByDesc('id')->first();

        return [
            'enabled' => $reason === null,
            'reason' => $reason,
            'status' => $active?->publicStatus() ?? 'idle',
            'run_id' => $active?->id,
            'model' => $active?->model ?? $this->gateway->specAt($this->gateway->startIndex())?->id,
            'fallback_in_use' => (bool) ($active?->fallback_in_use ?? false),
            'activity' => $this->activity($active),
            'cursor' => (int) ($thread?->last_rev ?? 0),
            'usage' => [
                'calls' => (int) ($thread?->calls ?? 0),
                'input_tokens' => (int) ($thread?->input_tokens ?? 0),
                'output_tokens' => (int) ($thread?->output_tokens ?? 0),
                'points' => round((float) ($thread?->points ?? 0), 1),
            ],
            'run_usage' => $last === null ? null : [
                'run_id' => $last->id,
                'rounds' => $last->rounds,
                'calls' => $last->calls,
                'input_tokens' => $last->input_tokens,
                'output_tokens' => $last->output_tokens,
                'points' => round($last->points, 1),
                'work_seconds' => intdiv($last->work_ms, 1000),
                'screenshots' => $last->screenshots,
            ],
            'consent' => ['external_ai' => $reason === null && $this->ai->dataAllowed($page->company_id, $userId)],
            'limits' => [
                'max_rounds' => (int) config('assistant.max_rounds'),
                'max_work_seconds' => (int) config('assistant.max_work_seconds'),
                'max_screenshots' => $this->tools->canShoot() ? (int) config('assistant.max_screenshots') : 0,
                'max_message_chars' => (int) config('assistant.max_message_chars'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function thread(Page $page, int $after): array
    {
        $got = $this->events->since($page->id, $after);
        $active = $this->active($page);

        return [
            'events' => $got['events'],
            'cursor' => $got['cursor'],
            'last_seq' => $got['cursor'],
            'status' => $active?->publicStatus() ?? 'idle',
            'run_id' => $active?->id,
            'activity' => $this->activity($active),
            'fallback_in_use' => (bool) ($active?->fallback_in_use ?? false),
        ];
    }

    /**
     * 用户说了一句话。没有任务 → 开一轮；在等回答 → 当成回答；在等确认方案 → 当成修改意见；在干活 → 409。
     *
     * $options（只有内部接口按需求书生成时传，契约 17 · A9）：
     *   auto         true = 自动模式：没有人在线，问题按需求书自行决定、方案自动确认（Tools 里处理）
     *   auto_publish true = 做完且编译通过的版本自动发布（RunCloser 里处理）
     *   ref / delegate  记进任务状态（来源、委托归属）
     *
     * @param  array{auto?: bool, auto_publish?: bool, ref?: string|null, delegate?: array<string, int>|null}  $options
     * @return array{run_id: int, status: string, cursor: int}
     *
     * @throws AssistantError
     */
    public function send(Page $page, int $userId, string $text, array $options = []): array
    {
        $text = trim($text);
        $auto = (bool) ($options['auto'] ?? false);
        $active = $this->active($page);
        if ($active !== null && $auto) {
            // 自动模式不往别人正在做的一轮里插话
            throw new AssistantError('ASSISTANT_BUSY', '这个页面的助手正在干活（可能有人在手动做），等它停下来再生成。', 409);
        }
        if ($active !== null) {
            if ($active->status === AssistRun::WAITING_USER) {
                $this->say($page, $active->id, $userId, $text);
                $this->settle($page, fn (AssistRun $run): bool => $this->answerAll($run, $text));

                return $this->receipt($page);
            }
            if ($active->status === AssistRun::WAITING_PLAN) {
                $plan = $this->pendingPlan($active);
                if ($plan !== null) {
                    $this->say($page, $active->id, $userId, $text);
                    $this->decide($page, $plan, 'revise', $text);

                    return $this->receipt($page);
                }
            }
            throw new AssistantError('ASSISTANT_BUSY', '助手正在干活，等它停下来再说。', 409);
        }
        if (! $this->gateway->configured()) {
            throw new AssistantError('ASSISTANT_NOT_CONFIGURED', '页面助手还没有配置好（服务器上没有模型密钥）。', 503);
        }
        try {
            $this->ai->assertAvailable($page->company_id);
        } catch (QuotaDenied $e) {
            throw new AssistantError($e->errorCode, $e->getMessage(), $e->status, $e->data);
        }
        // 套餐：同时运行的 AI 任务槽位 + 预留一次「页面助手运行」。不够 / 满了 / billing 不可用都直接拒（大任务 fail-closed），
        // 回包原样给前端（BillingDenied 自带渲染）
        // 委托归属只认内部接口（按需求书生成）带来的，手动做页面的请求不会有（网关不许委托会话进页面接口）
        $billing = $this->billing->startAssist($page->company_id, $page->id, $userId, $auto && is_array($options['delegate'] ?? null) ? $options['delegate'] : null);

        $current = $page->current_version_id ? PageVersion::query()->where('page_id', $page->id)->find($page->current_version_id) : null;
        // 上一轮没做完（失败、被停）而且草稿改过：接着那份草稿做，不从页面当前版本重来
        $prev = AssistRun::query()->where('page_id', $page->id)->orderByDesc('id')->first();
        $carry = $prev !== null && in_array($prev->status, [AssistRun::FAILED, AssistRun::STOPPED], true)
            && ! empty($prev->state['changed']) && ! empty($prev->state['dirty']) && is_string($prev->state['source'] ?? null);
        $manifest = $carry ? ($prev->state['manifest'] ?? null) : $current?->manifest;
        $source = $carry ? $prev->state['source'] : $current?->source;
        $history = Prompt::history(
            AssistEvent::query()->where('page_id', $page->id)->whereIn('type', ['user_message', 'done', 'error'])->orderByDesc('seq')->limit(12)->get()->reverse()
        );

        try {
            $run = AssistRun::query()->create([
                'page_id' => $page->id,
                'system_id' => $page->system_id,
                'column_id' => $page->column_id,
                'user_id' => $userId,
                'status' => AssistRun::QUEUED,
                'active_page_id' => $page->id,
                'model_index' => $this->gateway->startIndex(),
                'state' => [
                    'manifest' => is_array($manifest) ? $manifest : null,
                    'source' => is_string($source) ? $source : null,
                    // 页面当前版本读了哪些表：再读别的要先有确认过的方案
                    'base_from' => Tools::fromKeys($current?->manifest),
                    'plan_accepted' => $carry && ! empty($prev->state['plan_accepted']),
                    'dirty' => $carry || ($current !== null && $current->build_status !== PageVersion::OK),
                    'changed' => $carry,
                    'built_version_id' => 0,
                    'ask' => mb_substr($text, 0, 200),
                    'billing' => $billing,
                ] + ($auto ? [
                    'auto' => true,
                    'auto_publish' => (bool) ($options['auto_publish'] ?? false),
                    'origin_ref' => isset($options['ref']) ? mb_substr((string) $options['ref'], 0, 120) : null,
                    'delegate' => $options['delegate'] ?? null,
                ] : []),
            ]);
        } catch (QueryException) {
            $this->billing->abortAssist($page->company_id, $billing, $userId);
            // 两个请求同时来：唯一索引（一个页面一轮在办的任务）拦住后面那个
            throw new AssistantError('ASSISTANT_BUSY', '助手正在干活，等它停下来再说。', 409);
        }
        $this->say($page, $run->id, $userId, $text);
        AssistMessage::query()->create([
            'run_id' => $run->id,
            'seq' => 1,
            'role' => 'user',
            'payload' => ['role' => 'user', 'content' => $this->prompt->opening(
                $page, $current, is_array($manifest) ? $manifest : null, is_string($source) ? $source : null,
                $carry ? '（上一轮没做完留下的草稿，还没有编译通过）' : '', $history, $text
            )],
            'created_at' => now(),
        ]);

        return $this->receipt($page);
    }

    /**
     * 回答一个问题。
     *
     * @return array{status: string, pending: int, cursor: int}
     *
     * @throws AssistantError
     */
    public function answer(Page $page, string $questionId, ?string $optionId, ?string $text): array
    {
        $text = trim((string) $text);
        $this->settle($page, function (AssistRun $run) use ($page, $questionId, $optionId, $text): bool {
            $event = $run->status === AssistRun::WAITING_USER ? $this->events->byRef($page->id, $questionId) : null;
            $p = $event?->payload ?? [];
            if ($event === null || $event->type !== 'question' || $event->run_id !== $run->id || ($p['answered'] ?? null) !== null) {
                throw new AssistantError('ASSISTANT_NOT_WAITING', '这个问题现在不用回答了（已经答过，或者任务已经结束）。', 409);
            }
            $label = null;
            foreach ((array) ($p['options'] ?? []) as $o) {
                if ($optionId !== null && ($o['id'] ?? null) === $optionId) {
                    $label = (string) $o['label'];
                }
            }
            if ($optionId !== null && $optionId !== '' && $label === null) {
                throw new AssistantError('VALIDATION_FAILED', '没有这个选项。', 422);
            }
            if ($label === null && ($text === '' || ! ($p['allow_text'] ?? true))) {
                throw new AssistantError('VALIDATION_FAILED', $text === '' ? '选一个选项，或者写一句回答。' : '这个问题只能从选项里选。', 422);
            }
            if (! ($p['allow_text'] ?? true)) {
                $text = '';
            }
            $said = $label !== null ? "用户选了：{$label}".($text !== '' ? "\n用户补充：{$text}" : '') : "用户的回答：{$text}";
            $this->events->patch($event, ['answered' => ['option_id' => $label !== null ? $optionId : null, 'text' => $text, 'at' => self::now()]]);

            return $this->fill($run, $questionId, $said, $label ?? mb_substr($text, 0, 60));
        });
        $run = AssistRun::query()->where('page_id', $page->id)->orderByDesc('id')->first();
        $pending = count(array_filter((array) ($run?->state['calls'] ?? []), fn (array $c): bool => ($c['wait'] ?? null) === 'ask' && ($c['result'] ?? null) === null));

        return ['status' => $run?->publicStatus() ?? 'idle', 'pending' => $pending, 'cursor' => $this->cursor($page)];
    }

    /**
     * 确认方案，或者打回去改。
     *
     * @return array{status: string, cursor: int}
     *
     * @throws AssistantError
     */
    public function decide(Page $page, string $planId, string $decision, ?string $feedback): array
    {
        $feedback = trim((string) $feedback);
        $this->settle($page, function (AssistRun $run) use ($page, $planId, $decision, $feedback): bool {
            $event = $run->status === AssistRun::WAITING_PLAN ? $this->events->byRef($page->id, $planId) : null;
            if ($event === null || $event->type !== 'plan' || $event->run_id !== $run->id || ($event->payload['status'] ?? '') !== 'pending') {
                throw new AssistantError('ASSISTANT_NOT_WAITING', '这份方案现在不用确认了（已经定过，或者任务已经结束）。', 409);
            }
            if ($decision === 'accept') {
                $this->events->patch($event, ['status' => 'accepted']);
                $state = $run->state ?? [];
                $state['plan_accepted'] = true;
                $run->state = $state;

                return $this->fill($run, $planId, '用户确认了方案。照这个方案做：save_manifest → write_page → build → ……', '你确认了方案');
            }
            if ($feedback === '') {
                throw new AssistantError('VALIDATION_FAILED', '要改哪里，写一句。', 422);
            }
            $this->events->patch($event, ['status' => 'revised', 'feedback' => mb_substr($feedback, 0, 2000)]);

            return $this->fill($run, $planId, "用户没有确认，要改：{$feedback}\n照这个意见改方案，改完再用 propose_plan 交一次。", '你提了修改意见');
        });

        return ['status' => $this->active($page)?->publicStatus() ?? 'idle', 'cursor' => $this->cursor($page)];
    }

    /**
     * 停下来。等人的、排队的马上停；正在干活的做个记号，后台进程几秒内看到就停。
     *
     * @return array{status: string, cursor: int}
     */
    public function stop(Page $page): array
    {
        DB::transaction(function () use ($page): void {
            $run = AssistRun::query()->where('active_page_id', $page->id)->lockForUpdate()->first();
            if ($run === null) {
                return;
            }
            $lost = $run->status === AssistRun::RUNNING
                && ($run->heartbeat_at === null || $run->heartbeat_at->lt(now()->subSeconds((int) config('assistant.worker.lost_after'))));
            if ($run->status !== AssistRun::RUNNING || $lost) {
                $this->closer->close($run, AssistRun::STOPPED);
            } else {
                $run->stop_requested = true;
                $run->save();
            }
        });

        return ['status' => $this->active($page)?->publicStatus() ?? 'idle', 'cursor' => $this->cursor($page)];
    }

    /**
     * 清空对话。版本不动；模型调用的记账（pg_assist_calls）留着。
     *
     * @return array{status: string, cursor: int}
     *
     * @throws AssistantError
     */
    public function reset(Page $page): array
    {
        if ($this->active($page) !== null) {
            throw new AssistantError('ASSISTANT_BUSY', '助手还有任务没结束，先停下来再清空。', 409);
        }
        $this->purge($page->id);

        return ['status' => 'idle', 'cursor' => 0];
    }

    /** 删掉一个页面的助手数据（清空对话、删页面时）。游标从 0 重新开始 */
    public function purge(int $pageId): void
    {
        $runIds = AssistRun::query()->where('page_id', $pageId)->pluck('id')->all();
        ShotTaker::purge($pageId);
        DB::transaction(function () use ($pageId, $runIds): void {
            AssistEvent::query()->where('page_id', $pageId)->delete();
            if ($runIds !== []) {
                AssistMessage::query()->whereIn('run_id', $runIds)->delete();
            }
            AssistRun::query()->where('page_id', $pageId)->delete();
            AssistThread::query()->where('page_id', $pageId)->delete();
        });
    }

    /** @return array<string, mixed>|null */
    public function shot(Page $page, int $id): ?array
    {
        $shot = AssistShot::query()->where('page_id', $page->id)->find($id);
        $png = $shot !== null ? @file_get_contents(ShotTaker::path($shot)) : false;
        if ($shot === null || ! is_string($png) || $png === '') {
            return null;
        }

        return [
            'id' => $shot->id,
            'mime' => 'image/png',
            'width' => $shot->width,
            'height' => $shot->height,
            'bytes' => strlen($png),
            'version_id' => $shot->version_id,
            'data_mode' => $shot->data_mode,
            'data' => base64_encode($png),
        ];
    }

    // ------------------------------------------------------------------

    private function active(Page $page): ?AssistRun
    {
        return AssistRun::query()->where('active_page_id', $page->id)->first();
    }

    private function cursor(Page $page): int
    {
        return (int) AssistThread::query()->where('page_id', $page->id)->value('last_rev');
    }

    /** @return array{run_id: int, status: string, cursor: int} */
    private function receipt(Page $page): array
    {
        $run = $this->active($page) ?? AssistRun::query()->where('page_id', $page->id)->orderByDesc('id')->first();

        return ['run_id' => (int) $run?->id, 'status' => $run?->publicStatus() ?? 'idle', 'cursor' => $this->cursor($page)];
    }

    private function say(Page $page, int $runId, int $userId, string $text): void
    {
        $this->events->append($page->id, $runId, 'user_message', [
            'text' => $text,
            'user_id' => $userId,
            'user_name' => $this->company->viewer($userId)['name'],
        ]);
    }

    /** @return array<string, mixed>|null */
    private function activity(?AssistRun $run): ?array
    {
        if ($run === null) {
            return null;
        }
        if ($run->status === AssistRun::QUEUED) {
            $a = ['kind' => 'queued', 'label' => '排队中', 'since' => ($run->updated_at ?? now())->toIso8601String()];
        } elseif ($run->status === AssistRun::RUNNING && is_array($run->activity)) {
            $a = $run->activity;
        } else {
            return null;
        }
        $since = \Illuminate\Support\Carbon::parse($a['since']);

        return [
            'kind' => (string) $a['kind'],
            'label' => (string) $a['label'],
            'since' => $since->copy()->timezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
            'seconds' => max(0, (int) $since->diffInSeconds(now())),
        ];
    }

    /**
     * 在等人的任务上动一下（回答、确认、打回）。锁住任务那一行做：两个请求同时来不会各改各的。
     * $change 回 true = 动过了，接下来看还等不等：都有结果了就回到排队，让后台进程接着做。
     *
     * @param  callable(AssistRun): bool  $change
     */
    private function settle(Page $page, callable $change): void
    {
        DB::transaction(function () use ($page, $change): void {
            $run = AssistRun::query()->where('active_page_id', $page->id)->lockForUpdate()->first();
            if ($run === null || ! in_array($run->status, [AssistRun::WAITING_USER, AssistRun::WAITING_PLAN], true)) {
                throw new AssistantError('ASSISTANT_NOT_WAITING', '助手现在没有在等你。', 409);
            }
            if (! $change($run)) {
                return;
            }
            $run->status = Runner::waitingStatus((array) ($run->state['calls'] ?? [])) ?? AssistRun::QUEUED;
            if ($run->status === AssistRun::QUEUED) {
                $run->heartbeat_at = null;
                $run->worker = null;
            }
            $run->save();
        });
    }

    /** 把人的回答填到等着的那个工具调用上 */
    private function fill(AssistRun $run, string $ref, string $result, string $detail): bool
    {
        $state = $run->state ?? [];
        $hit = false;
        foreach ((array) ($state['calls'] ?? []) as $i => $call) {
            if (($call['ref'] ?? null) === $ref && ($call['result'] ?? null) === null) {
                $state['calls'][$i]['result'] = $result;
                $hit = true;
                $step = isset($call['step']) ? $this->events->byRef($run->page_id, (string) $call['step']) : null;
                if ($step !== null) {
                    $this->events->patch($step, ['status' => 'ok', 'detail' => mb_substr($detail, 0, 300)]);
                }
            }
        }
        $run->state = $state;

        return $hit;
    }

    /** 等回答时用户直接打了一句话：算作对所有没答的问题的回答 */
    private function answerAll(AssistRun $run, string $text): bool
    {
        $hit = false;
        foreach ((array) ($run->state['calls'] ?? []) as $call) {
            if (($call['wait'] ?? null) !== 'ask' || ($call['result'] ?? null) !== null) {
                continue;
            }
            $event = $this->events->byRef($run->page_id, (string) $call['ref']);
            if ($event !== null) {
                $this->events->patch($event, ['answered' => ['option_id' => null, 'text' => $text, 'at' => self::now()]]);
            }
            $hit = $this->fill($run, (string) $call['ref'], "用户的回答：{$text}", mb_substr($text, 0, 60)) || $hit;
        }

        return $hit;
    }

    private function pendingPlan(AssistRun $run): ?string
    {
        foreach ((array) ($run->state['calls'] ?? []) as $call) {
            if (($call['wait'] ?? null) === 'plan' && ($call['result'] ?? null) === null) {
                return (string) $call['ref'];
            }
        }

        return null;
    }

    private static function now(): string
    {
        return now()->timezone('Asia/Shanghai')->format('Y-m-d H:i:s');
    }
}
