<?php

namespace App\Domain\Guide;

use App\Billing\QuotaException;
use App\Billing\UsageContext;
use App\Domain\Guide\Config\Caller;
use App\Domain\Guide\Config\CardService;
use App\Domain\Guide\Config\ConfigAgent;
use App\Domain\Guide\Config\Forbidden;
use App\Domain\Guide\Config\GuideFiles;
use App\Domain\Guide\Models\GuideAttachment;
use App\Domain\Guide\Models\GuideCard;
use App\Domain\Guide\Models\GuideEntry;
use App\Domain\Guide\Models\GuideGap;
use App\Domain\Guide\Models\GuideSession;
use App\Domain\Guide\Models\GuideTurn;
use App\Domain\PlatformContent\ContentException;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Insight\Agent\TurnCancelled;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 会话与轮次的生命周期：提问 → 跑 Agent → 落库 → 没答好的记进待办。 */
class GuideService
{
    public const QUESTION_MAX = 4000;

    public function __construct(private readonly GuideAgent $agent, private readonly GuideRetriever $retriever, private readonly ConfigAgent $config, private readonly CardService $cards, private readonly GuideFiles $files) {}

    /** 进程异常退出时轮次会停在 running：超过这么久没结束就按中断处理 */
    private const STALE_SECONDS = 600;

    /** 浏览器断开不影响作答：答完照样落库，页面重新连上就能看到；只有 cancel() 才停。 */
    /** @param list<int> $attachments 随这条消息发出的附件 */
    public function ask(GuideSession $session, string $question, callable $emit, string $mode = 'auto', ?Caller $by = null, array $attachments = []): GuideTurn
    {
        $question = Forbidden::mask(trim($question));
        if ($question === '' || mb_strlen($question) > self::QUESTION_MAX) {
            throw new ContentException(422, 'GUIDE_BAD_QUESTION', $question === '' ? '请输入问题' : '问题太长了，请控制在 '.self::QUESTION_MAX.' 字以内');
        }
        if ($this->retriever->count() === 0) {
            throw new ContentException(409, 'GUIDE_KB_EMPTY', '教程资料库还是空的，请先到「教程资料库」重建');
        }
        $limit = (int) config('guide.daily_turns', 200);
        if ($limit > 0 && GuideTurn::query()->where('user_id', $session->user_id)->where('created_at', '>=', now()->startOfDay())->count() >= $limit) {
            throw new ContentException(429, 'GUIDE_DAILY_LIMIT', "今天的提问次数已达上限（{$limit} 次），明天再来");
        }

        // R3 对话上下文：较早的问答整理成要点（$memo 拼在这一问后面），最近几轮原样带上
        ['history' => $history, 'memo' => $memo] = $session->turn_count > 0
            ? app(\App\Domain\Context\Conversation\ConversationContext::class)->guideHistory($session) : ['history' => [], 'memo' => ''];
        $turn = DB::transaction(function () use ($session, $question, $attachments): GuideTurn {
            $t = GuideTurn::query()->create(['session_id' => $session->id, 'company_id' => $session->company_id, 'user_id' => $session->user_id, 'question' => $question, 'status' => 'running']);
            $this->files->bind($t, $attachments);

            return $t;
        });
        $session->update(['last_active_at' => now(), 'title' => $session->title ?: mb_substr($question, 0, 40)]);
        $emit('turn', ['turn_id' => $turn->id, 'session_id' => $session->id]);

        $billing = UsageContext::current();
        if (! $billing->hasCompany()) {
            $billing->set((int) $session->company_id, (int) $session->user_id);
        }
        $billing->tag(UsageContext::SCENE_GUIDE, 'guide_turn', (int) $turn->id);

        // 停止或出错时，已经给用户看到的半截内容也要留下
        $partial = ['verdict' => null, 'answer_md' => ''];
        $send = $emit;
        $emit = static function (string $event, array $payload) use ($send, &$partial): void {
            match ($event) {
                'verdict' => $partial['verdict'] = $payload,
                'answer' => $partial['answer_md'] .= $payload['delta'],
                'answer_reset' => $partial = ['verdict' => null, 'answer_md' => ''],
                default => null,
            };
            $send($event, $payload);
        };
        $kept = static function () use (&$partial): array {
            return $partial['verdict'] === null ? [] : $partial + ['support' => $partial['verdict']['support']];
        };

        $started = microtime(true);
        $cancelKey = self::cancelKey((int) $turn->id);
        try {
            if ($attachments !== []) {
                $this->files->wait($turn, static function () use ($emit, $cancelKey, $started): void {
                    $emit('ping', ['elapsed' => (int) (microtime(true) - $started)]);
                    if (Cache::has($cancelKey)) {
                        throw new TurnCancelled;
                    }
                });
            }
            $reader = $this->files->reader($turn);
            $configure = $by === null || ! CardService::enabled() ? null
                : fn (callable $halt, callable $step): array => $this->config->run($by, $turn, $history, $reader, $emit, $halt, $step);
            $r = $this->agent->run($question, $history, $emit, static fn (): bool => Cache::has($cancelKey), $mode, $reader->prompt().$memo, $configure);
            if (($note = $reader->note()) !== '') {
                // 附件没读完由程序说，不靠模型自觉
                $r['answer'] .= $note;
                $emit('answer', ['delta' => $note]);
            }
            $reader->save();
            if (Cache::has($cancelKey)) {
                throw new TurnCancelled; // 刚好在答完的那一刻点了停止：以停止为准
            }
            $turn->update(['status' => 'done', 'support' => $r['verdict']['support'], 'verdict' => $r['verdict'], 'answer_md' => $r['answer'], 'steps' => $r['steps'], 'check' => $r['check'],
                'token_usage' => $r['usage']->toArray(), 'model' => $r['model'], 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);
            $session->update(['turn_count' => $session->turn_count + 1, 'last_active_at' => now()]);
            $ids = array_column($r['verdict']['refs'], 'entry_id');
            if ($ids !== []) {
                GuideEntry::query()->whereIn('id', $ids)->toBase()->increment('hits');
            }
            if ($r['verdict']['support'] === 'unknown') {
                $this->gap($turn, 'no_evidence');
            }
            if ($r['verdict']['mode'] === 'plan' && $r['verdict']['support'] !== 'unknown') {
                // 需求里查不到依据的那几件事也记进待办，资料库好补
                foreach ($r['verdict']['points'] as $p) {
                    if ($p['support'] === 'unknown') {
                        $this->gap($turn, 'no_evidence', '来自一次需求分析', true, $p['name']);
                    }
                }
            }
            $emit('done', ['turn' => $this->present($turn->refresh())]);
        } catch (TurnCancelled) {
            $turn->update($kept() + ['status' => 'cancelled', 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);
            $emit('cancelled', ['turn' => $this->present($turn->refresh())]);
        } catch (QuotaException $e) {
            $this->failed($turn, $e->getMessage(), $emit, $kept());
        } catch (DeepSeekException $e) {
            Log::warning('guide.model_failed', ['turn_id' => $turn->id, 'status' => $e->httpStatus, 'error' => $e->getMessage()]);
            $this->failed($turn, '模型服务暂时不可用，请稍后重试', $emit, $kept());
        } catch (\Throwable $e) {
            Log::error('guide.turn_failed', ['turn_id' => $turn->id, 'exception' => $e::class, 'error' => $e->getMessage()]);
            $this->failed($turn, '回答出错了，请稍后重试', $emit, $kept());
        } finally {
            Cache::forget($cancelKey);
        }

        return $turn->refresh();
    }

    public function cancel(GuideTurn $turn): GuideTurn
    {
        if ($turn->status === 'running') {
            Cache::put(self::cancelKey((int) $turn->id), true, self::STALE_SECONDS);
            $turn->update(['status' => 'cancelled']);
        }

        return $turn;
    }

    public function feedback(GuideTurn $turn, string $value, ?string $note): GuideTurn
    {
        $before = $turn->feedback;
        $turn->update(['feedback' => $value]);
        if ($value === 'down') {
            $this->gap($turn, 'down', $note, $before !== 'down');
        } elseif ($before === 'down') {
            // 改成「有帮助」：撤回刚才那次
            $row = GuideGap::query()->where('hash', self::questionHash($turn->question))->where('status', 'open')->where('reason', 'down')->first();
            $row !== null && $row->times > 1 ? $row->decrement('times') : $row?->delete();
        }

        return $turn;
    }

    /** 把卡住的轮次标成中断 */
    public function sweep(GuideTurn $t): GuideTurn
    {
        if ($t->status === 'running' && $t->created_at !== null && $t->created_at->lt(now()->subSeconds(self::STALE_SECONDS))) {
            $t->update(['status' => 'failed', 'error' => '回答中断了，请重新提问']);
        }

        return $t;
    }

    /** @return array<string, mixed> */
    public function present(GuideTurn $t): array
    {
        return $t->only(['id', 'session_id', 'question', 'status', 'support', 'verdict', 'answer_md', 'steps', 'check', 'duration_ms', 'feedback', 'error']) + ['created_at' => $t->created_at?->toIso8601String(),
            'cards' => GuideCard::query()->where('turn_id', $t->id)->orderBy('step')->get()->map(fn (GuideCard $c): array => $this->cards->present($c))->all(),
            'attachments' => GuideAttachment::query()->where('message_id', $t->id)->orderBy('id')->get(GuideAttachment::CARD_COLUMNS)->map(static fn (GuideAttachment $a): array => $a->toCard())->all()];
    }

    private function failed(GuideTurn $turn, string $message, callable $emit, array $kept): void
    {
        $turn->update($kept + ['status' => 'failed', 'error' => mb_substr($message, 0, 300)]);
        $emit('error', ['message' => $message, 'turn_id' => $turn->id]);
    }

    private static function questionHash(string $question): string
    {
        return hash('sha256', mb_strtolower((string) preg_replace('/[\s\p{P}]+/u', '', $question)));
    }

    private function gap(GuideTurn $turn, string $reason, ?string $note = null, bool $count = true, ?string $question = null): void
    {
        $question ??= $turn->question;
        $hash = self::questionHash($question);
        $note = $note === null ? null : trim(mb_substr($note, 0, 500));
        $row = GuideGap::query()->where('hash', $hash)->first();
        if ($row === null) {
            GuideGap::query()->create(['hash' => $hash, 'question' => $question, 'reason' => $reason, 'note' => $note ?: null, 'turn_id' => $turn->id, 'status' => 'open']);

            return;
        }
        $row->update(['times' => $row->times + ($count ? 1 : 0), 'reason' => $reason, 'turn_id' => $turn->id, 'note' => $note ?: $row->note, 'status' => $row->status === 'ignored' ? 'ignored' : 'open']);
    }

    /** @return list<array{question: string, support: ?string, verdict: ?array, answer: ?string}> */
    private function history(GuideSession $session): array
    {
        return GuideTurn::query()->where('session_id', $session->id)->where('status', 'done')->orderByDesc('id')->limit(5)->get()->reverse()->values()
            ->map(static fn (GuideTurn $t): array => ['question' => $t->question, 'support' => $t->support, 'verdict' => $t->verdict, 'answer' => $t->answer_md])->all();
    }

    private static function cancelKey(int $id): string
    {
        return 'ai-guide:cancel:'.$id;
    }
}
