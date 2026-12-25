<?php

namespace App\Insight;

use App\Billing\ChargeScope;
use App\Billing\UsageContext;
use App\Domain\Generation\SystemCardSummary;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Insight\Agent\AnswerLinks;
use App\Insight\Agent\InsightAgent;
use App\Insight\Agent\TurnCancelled;
use App\Insight\Semantic\SemanticCardRepository;
use App\Insight\Tools\ToolContext;
use App\Models\AiGenSession;
use App\Models\AiInsightSession;
use App\Models\AiInsightTurn;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * AI 问数的应用服务：会话 / 轮次的生命周期，以及把一个问题交给 Agent 跑完并落库。
 */
class InsightService
{
    /** ai_insight_turns.scope_label 的列宽（迁移 2026_10_16_000003 放宽到 255） */
    public const SCOPE_LABEL_MAX = 250;

    /**
     * 显示在跑、但这么久没有动静，就当跑它的进程已经没了，同一个编号可以重新做。
     * 必须比一轮能活的最长时间长：只在有新内容时才更新时间，慢不等于没了。最长 = php-fpm 的
     * request_terminate_timeout（server/08-ai-service.sh 写的 1800 秒，到点进程被杀），再留 200 秒余地。改那个数要跟着改这里。
     */
    public const STALE_SECONDS = 2000;

    public function __construct(
        private readonly SemanticCardRepository $cards,
        private readonly InsightAgent $agent,
        private readonly SystemCardSummary $cardSummary,
    ) {}

    // ---------- 系统 ----------

    /**
     * 这家企业里能问数的系统：AI 托管且已发布的那些。
     *
     * @return list<array{system_app_id: int, name: string, session_id: int, forms: int, stale: int}>
     */
    public function systems(int $companyId): array
    {
        $sessions = AiGenSession::query()
            ->where('company_id', $companyId)
            ->where('target_system_app_id', '>', 0)
            ->where('published_blueprint_id', '>', 0)
            ->orderByDesc('id')
            ->get()
            ->unique('target_system_app_id')
            ->values();

        $counts = DB::table('ai_form_semantics')
            ->selectRaw('system_app_id, count(*) as forms, sum(case when stale then 1 else 0 end) as stale')
            ->where('company_id', $companyId)
            ->groupBy('system_app_id')
            ->get()
            ->keyBy('system_app_id');

        $out = [];
        foreach ($sessions as $s) {
            $row = $counts->get((int) $s->target_system_app_id);
            $out[] = [
                'system_app_id' => (int) $s->target_system_app_id,
                'name' => $this->systemName($s),
                'session_id' => (int) $s->id,
                'forms' => (int) ($row->forms ?? 0),
                'stale' => (int) ($row->stale ?? 0),
            ];
        }

        return $out;
    }

    public function managedSession(int $companyId, int $systemAppId): ?AiGenSession
    {
        return AiGenSession::query()
            ->where('company_id', $companyId)
            ->where('target_system_app_id', $systemAppId)
            ->orderByDesc('id')
            ->first();
    }

    /** 与「AI 系统设置」卡片同一个名字：产品编辑里填的 > 蓝图 app.name > 会话标题 */
    public function systemName(AiGenSession $session): string
    {
        return $this->cardSummary->displayName($session);
    }

    /**
     * 拿这套系统的语义卡；一张都没有时现场从蓝图生成一次。
     *
     * @return Collection<int, \App\Models\AiFormSemantic>
     */
    public function cardsFor(int $companyId, int $systemAppId): Collection
    {
        $cards = $this->cards->forSystem($companyId, $systemAppId);
        if ($cards->isNotEmpty()) {
            return $cards;
        }

        $session = $this->managedSession($companyId, $systemAppId);
        if ($session !== null) {
            $this->cards->syncFromSession($session);
        }

        return $this->cards->forSystem($companyId, $systemAppId);
    }

    // ---------- 会话 ----------

    public function createSession(int $companyId, int $userId, int $systemAppId, ?string $title = null): AiInsightSession
    {
        $this->assertSystem($companyId, $systemAppId);

        return AiInsightSession::query()->create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'system_app_id' => $systemAppId,
            'title' => $title !== null && trim($title) !== '' ? mb_substr(trim($title), 0, 100) : '新对话',
            'turn_count' => 0,
            'last_active_at' => now(),
        ]);
    }

    /** @return Collection<int, AiInsightSession> */
    public function sessions(int $companyId, int $userId, ?int $systemAppId = null, int $limit = 50): Collection
    {
        $query = AiInsightSession::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->orderByDesc('last_active_at')
            ->limit($limit);

        if ($systemAppId !== null && $systemAppId > 0) {
            $query->where('system_app_id', $systemAppId);
        }

        return $query->get();
    }

    public function findSession(int $companyId, int $userId, int $sessionId): ?AiInsightSession
    {
        return AiInsightSession::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('id', $sessionId)
            ->first();
    }

    public function deleteSession(AiInsightSession $session): void
    {
        $session->turns()->delete();
        $session->delete();
        \App\Domain\Context\Conversation\ConversationContext::forget(\App\Domain\Context\Conversation\ConversationContext::KIND_INSIGHT, (int) $session->company_id, (int) $session->id);
    }

    /** @return Collection<int, AiInsightTurn> */
    public function turns(AiInsightSession $session, int $limit = 100): Collection
    {
        return $session->turns()->orderBy('id')->limit($limit)->get();
    }

    public function findTurn(AiInsightSession $session, int $turnId): ?AiInsightTurn
    {
        return $session->turns()->where('id', $turnId)->first();
    }

    /** 这一问（前端给的编号）在这个会话里收过没有 */
    public function findByClient(AiInsightSession $session, ?string $clientId): ?AiInsightTurn
    {
        return $clientId === null || $clientId === '' ? null : $session->turns()->where('client_id', $clientId)->first();
    }

    /**
     * PlanGate 用：这个编号收过，而且只要把原来那一轮还回去（在跑、跑完、人停掉的）。
     * 上次失败了的不算：要重新做，照常限流、判额、冻结。
     */
    public static function received(int $companyId, int $userId, int $sessionId, string $clientId): bool
    {
        $turn = $clientId === '' ? null : AiInsightTurn::query()
            ->where('session_id', $sessionId)->where('client_id', $clientId)
            ->where('company_id', $companyId)->where('user_id', $userId)->first();

        return $turn !== null && ! self::redoable($turn);
    }

    /** 这个编号在这个会话里已经用在另一句话上：不能把旧答案当新答案给出去 */
    public function numberTaken(AiInsightSession $session, string $question, ?string $clientId): bool
    {
        $turn = $this->findByClient($session, $clientId);

        return $turn !== null && $turn->question !== self::stored($question);
    }

    private static function stored(string $question): string
    {
        return mb_substr(trim($question), 0, 2000);
    }

    /** 可以用原来的编号重新做：上次失败了，或者显示在跑、但很久没有动静（跑它的进程已经没了） */
    private static function redoable(AiInsightTurn $turn): bool
    {
        return $turn->status === AiInsightTurn::STATUS_FAILED
            || ($turn->status === AiInsightTurn::STATUS_RUNNING && $turn->updated_at !== null && $turn->updated_at->lt(now()->subSeconds(self::STALE_SECONDS)));
    }

    /** 抢到重新做的资格：两个请求同时来，只有一个能把它改回「在跑」 */
    private function reopen(AiInsightTurn $turn): bool
    {
        $won = AiInsightTurn::query()->whereKey($turn->id)
            ->where(static fn ($q) => $q->where('status', AiInsightTurn::STATUS_FAILED)
                ->orWhere(static fn ($r) => $r->where('status', AiInsightTurn::STATUS_RUNNING)->where('updated_at', '<', now()->subSeconds(self::STALE_SECONDS))))
            ->update(['status' => AiInsightTurn::STATUS_RUNNING] + array_fill_keys(
                ['error', 'reasoning', 'answer_md', 'steps', 'evidence', 'verification', 'intent', 'follow_ups', 'messages', 'token_usage', 'scope_label'], null)) === 1;
        $turn->refresh();
        if ($won) {
            Cache::forget(self::cancelKey((int) $turn->id));
        }

        return $won;
    }

    // ---------- 提问 ----------

    /**
     * 跑一轮问答。$emit 收 Agent 的流式事件；返回落库后的轮次。
     * 带 $clientId 时，同一会话里同一个编号只跑一次：第二次来只还原来那一轮，不调模型、不新增记录、不等它跑完。
     * 上次失败了的，还用那一条记录重新做；失败那次用掉的点数会退掉。
     * $mayRun = false：闸门已经按「只还原来那一轮」放行（没限流、没冻结点数），这里绝不开工。
     *
     * @param  callable(string, array): void  $emit
     */
    public function ask(AiInsightSession $session, string $question, callable $emit, ?callable $clientGone = null, ?string $clientId = null, bool $mayRun = true): AiInsightTurn
    {
        $question = trim($question);
        if ($question === '') {
            throw new \InvalidArgumentException('问题不能为空。');
        }

        $clientId = $clientId !== null && trim($clientId) !== '' ? trim($clientId) : null;
        $turn = $this->findByClient($session, $clientId);
        if ($turn !== null && $turn->question !== self::stored($question)) {
            throw new \InvalidArgumentException('这个编号已经用在另一个问题上，请重新提问。');
        }
        if ($turn !== null && ! ($mayRun && self::redoable($turn) && $this->reopen($turn))) {
            return $this->replay($turn, $emit);
        }
        if ($turn === null) {
            if (! $mayRun) {
                throw new \RuntimeException('没有找到这一问，请重新提问。');
            }
            $turn = $this->start($session, $question, $clientId);
            if ($turn->replayed) {
                return $this->replay($turn, $emit);
            }
        }

        $emit('turn', ['turn_id' => $turn->id, 'session_id' => $session->id]);

        // 记账：这一轮的模型调用都挂到这个 turn 上（命令行冒烟没有请求上下文时也补上企业）
        $billing = UsageContext::current();
        if (! $billing->hasCompany()) {
            $billing->set((int) $session->company_id, (int) $session->user_id);
        }
        $billing->tag(UsageContext::SCENE_INSIGHT, 'insight_turn', (int) $turn->id);

        // 取消：用户点「停止」会打 cancel 接口写一个标记；浏览器直接关掉则靠 SSE 连接断开
        $turnId = (int) $turn->id;
        $isCancelled = static fn (): bool => Cache::has(self::cancelKey($turnId)) || ($clientGone !== null && $clientGone());

        // 边跑边落库：意图一出来就存；步骤每变一次存一次；思考 / 回答按 2 秒节流存。
        // SSE 被 CDN / 代理掐断时，前端轮询 GET turn 还能把进度接上，而不是等到最后一刻才有东西。
        $outerEmit = $emit;
        $progressSteps = [];
        $progressReasoning = '';
        $progressAnswer = '';
        $progressFlushedAt = 0.0;
        $emit = static function (string $event, array $payload) use ($outerEmit, $turn, &$progressSteps, &$progressReasoning, &$progressAnswer, &$progressFlushedAt): void {
            $patch = null;
            switch ($event) {
                case 'intent':
                    if (is_string($payload['kind'] ?? null)) {
                        $patch = ['intent' => $payload['kind']];
                    }
                    break;
                case 'step':
                    $idx = (int) ($payload['index'] ?? count($progressSteps) + 1);
                    $progressSteps[$idx] = $payload;
                    ksort($progressSteps);
                    $patch = ['steps' => array_values($progressSteps)];
                    break;
                case 'thinking':
                    $progressReasoning .= (string) ($payload['delta'] ?? '');
                    break;
                case 'answer':
                    $progressAnswer .= (string) ($payload['delta'] ?? '');
                    break;
                case 'answer_reset':
                    $progressAnswer = '';
                    $patch = ['answer_md' => null];
                    break;
            }
            $now = microtime(true);
            if ($patch !== null || ($now - $progressFlushedAt >= 2.0 && in_array($event, ['thinking', 'answer', 'ping'], true))) {
                $progressFlushedAt = $now;
                $turn->update(($patch ?? []) + [
                    'reasoning' => $progressReasoning !== '' ? $progressReasoning : null,
                    'answer_md' => $progressAnswer !== '' ? AnswerLinks::strip($progressAnswer) : null,
                ]);
            }
            $outerEmit($event, $payload);
        };

        try {
            $managed = $this->managedSession((int) $session->company_id, (int) $session->system_app_id);
            $cards = $this->cardsFor((int) $session->company_id, (int) $session->system_app_id);

            if ($cards->isEmpty()) {
                throw new \RuntimeException('这套系统还没有可查询的表单（尚未发布或语义卡未生成）。');
            }

            $ctx = ToolContext::make(
                (int) $session->company_id,
                (int) $session->user_id,
                (int) $session->system_app_id,
                $managed !== null ? $this->systemName($managed) : '业务系统',
                $cards,
            );

            // 带编号的：没做成（含结果没存下来）就把这次用掉的退掉，好让同一个编号重新做时不收两次。
            // 人点停止不算没做成，用掉多少照旧算
            $stopped = ChargeScope::guard(function () use ($question, $ctx, $session, $emit, $isCancelled, $turn): ?TurnCancelled {
                try {
                    $result = $this->agent->run($question, $ctx, $this->history($session), $emit, ['is_cancelled' => $isCancelled]);
                } catch (TurnCancelled $e) {
                    return $e;
                }

                $turn->update([
                    'status' => AiInsightTurn::STATUS_DONE,
                    'reasoning' => $result['reasoning'],
                    'answer_md' => $result['answer'],
                    'steps' => $result['steps'],
                    'evidence' => $this->evidenceFrom($result['steps']),
                    'verification' => $result['verification'] ?? null,
                    'intent' => $result['intent']['kind'] ?? null,
                    'follow_ups' => $result['follow_ups'] ?? [],
                    'messages' => $result['messages'],
                    'token_usage' => $result['usage']->toArray(),
                    'duration_ms' => $result['duration_ms'],
                    'scope_label' => $this->scopeSummary($ctx),
                ]);

                return null;
            }, $clientId !== null);
            if ($stopped !== null) {
                throw $stopped;
            }
            Cache::forget(self::cancelKey($turnId));

            $session->update([
                'turn_count' => (int) $session->turn_count + 1,
                'last_active_at' => now(),
                'title' => (int) $session->turn_count === 0 ? mb_substr($question, 0, 40) : $session->title,
            ]);

            $emit('done', ['turn' => $this->presentTurn($turn->refresh())]);
        } catch (TurnCancelled $e) {
            // 停在半路：已经查到的步骤和已经写出来的半截回答都留着，不再调模型
            $turn->update([
                'status' => AiInsightTurn::STATUS_CANCELLED,
                'reasoning' => $e->reasoning,
                'answer_md' => $e->partialAnswer !== '' ? $e->partialAnswer : null,
                'steps' => $e->steps,
                'evidence' => $this->evidenceFrom($e->steps),
                'token_usage' => $e->usage?->toArray(),
                'duration_ms' => $e->durationMs,
                'scope_label' => isset($ctx) ? $this->scopeSummary($ctx) : null,
                'error' => null,
            ]);
            Cache::forget(self::cancelKey($turnId));
            $session->update(['last_active_at' => now()]);
            $emit('cancelled', ['turn' => $this->presentTurn($turn->refresh())]);
        } catch (\App\Billing\QuotaException $e) {
            // 额度用完 / 套餐不含 AI：文案本来就是写给用户看的，原样给
            $turn->update(['status' => AiInsightTurn::STATUS_FAILED, 'error' => $e->getMessage(), 'steps' => []]);
            $emit('error', ['message' => $e->getMessage(), 'code' => $e->errorCode, 'turn_id' => $turn->id]);
        } catch (DeepSeekException $e) {
            /*
             * 错误事件只回通用文案（审计 Z-047）：异常原文可能带上游报文、SQL、内部地址，
             * 以前直接推给浏览器并存进轮次的 error 字段（轮次接口也会返回）。原文只进日志。
             */
            \Illuminate\Support\Facades\Log::warning('ai.insight.model_failed', ['turn_id' => $turn->id, 'status' => $e->httpStatus, 'error' => $e->getMessage()]);
            $message = '模型服务暂时不可用，请稍后重试';
            $turn->update(['status' => AiInsightTurn::STATUS_FAILED, 'error' => $message, 'steps' => []]);
            $emit('error', ['message' => $message, 'turn_id' => $turn->id]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ai.insight.turn_failed', ['turn_id' => $turn->id, 'exception' => $e::class, 'error' => $e->getMessage()]);
            $message = '问数出错了，请稍后重试';
            $turn->update(['status' => AiInsightTurn::STATUS_FAILED, 'error' => $message]);
            $emit('error', ['message' => $message, 'turn_id' => $turn->id]);
        }

        return $turn->refresh();
    }

    private function start(AiInsightSession $session, string $question, ?string $clientId): AiInsightTurn
    {
        $this->assertDailyQuota($session);
        try {
            return AiInsightTurn::query()->create([
                'session_id' => $session->id,
                'company_id' => $session->company_id,
                'user_id' => $session->user_id,
                'client_id' => $clientId,
                'question' => self::stored($question),
                'status' => AiInsightTurn::STATUS_RUNNING,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // 两个请求同时到：另一个已经开始了
            $turn = $this->findByClient($session, $clientId) ?? throw $e;
            if ($turn->question !== self::stored($question)) {
                throw new \InvalidArgumentException('这个编号已经用在另一个问题上，请重新提问。');
            }
            $turn->replayed = true;

            return $turn;
        }
    }

    /** 同一个编号又来了：把原来那一轮还回去 */
    private function replay(AiInsightTurn $turn, callable $emit): AiInsightTurn
    {
        $turn->replayed = true;
        $emit('turn', ['turn_id' => $turn->id, 'session_id' => $turn->session_id]);
        // 还在跑的只给编号，不在这里等：每等一个就占住一个后台进程。页面拿着编号每 2 秒查一次；已经结束的直接给结果
        if ($turn->status === AiInsightTurn::STATUS_DONE) {
            $emit('done', ['turn' => $this->presentTurn($turn)]);
        } elseif ($turn->status === AiInsightTurn::STATUS_CANCELLED) {
            $emit('cancelled', ['turn' => $this->presentTurn($turn)]);
        } elseif ($turn->status === AiInsightTurn::STATUS_FAILED) {
            $emit('error', ['message' => (string) ($turn->error ?: '问数出错了，请稍后重试'), 'turn_id' => $turn->id]);
        }

        return $turn;
    }

    /**
     * 用户点「停止」：写取消标记（Agent 在下一个检查点停下来、把已有的步骤和半截回答落库），
     * 同时先把状态置成 cancelled —— 跑这轮的进程若已经不在了（php-fpm reload 之类），轮次也不会一直卡在 running。
     */
    public function cancel(AiInsightTurn $turn): AiInsightTurn
    {
        if ($turn->status !== AiInsightTurn::STATUS_RUNNING) {
            return $turn;
        }
        Cache::put(self::cancelKey((int) $turn->id), true, 600);
        $turn->update(['status' => AiInsightTurn::STATUS_CANCELLED, 'error' => null]);

        return $turn->refresh();
    }

    public static function cancelKey(int $turnId): string
    {
        return 'ai-insight:cancel:'.$turnId;
    }

    /** @return array<string, mixed> */
    public function presentTurn(AiInsightTurn $turn): array
    {
        return [
            'id' => $turn->id,
            'session_id' => $turn->session_id,
            'client_id' => $turn->client_id,
            'question' => $turn->question,
            'status' => $turn->status,
            'reasoning' => $turn->reasoning,
            // 读出时也过一遍：修复前存下的老回答里模型写的链接、图片同样不给出去（RT4-5）
            'answer_md' => $turn->answer_md !== null ? AnswerLinks::strip((string) $turn->answer_md) : null,
            'steps' => $turn->steps ?? [],
            'evidence' => $turn->evidence ?? [],
            'verification' => $turn->verification,
            'intent' => $turn->intent,
            'follow_ups' => $turn->follow_ups ?? [],
            'scope_label' => $turn->scope_label,
            'duration_ms' => $turn->duration_ms,
            'token_usage' => $turn->token_usage,
            'error' => $turn->error,
            'created_at' => $turn->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentSession(AiInsightSession $session): array
    {
        return [
            'id' => $session->id,
            'system_app_id' => $session->system_app_id,
            'title' => $session->title,
            'turn_count' => $session->turn_count,
            'last_active_at' => $session->last_active_at?->toIso8601String(),
            'created_at' => $session->created_at?->toIso8601String(),
        ];
    }

    // ---------- 内部 ----------

    /** @return list<array<string, mixed>> */
    private function history(AiInsightSession $session): array
    {
        // R3 对话上下文：较早的轮次整理成要点放在最前面，最近几轮原样带上（见 ConversationContext::insightHistory）
        return app(\App\Domain\Context\Conversation\ConversationContext::class)->insightHistory($session);
    }

    /**
     * 「依据」：只留成功的取数步骤与它们的参数摘要。
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private function evidenceFrom(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            if (($step['status'] ?? '') !== 'done' || in_array($step['tool'] ?? '', ['list_forms', 'describe_form', 'resolve_time'], true)) {
                continue;
            }
            $out[] = [
                'tool' => $step['tool'],
                'title' => $step['title'] ?? '',
                'args' => $step['args'] ?? [],
                'summary' => $step['summary'] ?? null,
            ];
        }

        return $out;
    }

    private function scopeSummary(ToolContext $ctx): ?string
    {
        $labels = [];
        foreach ($ctx->steps() as $step) {
            $key = $step['args']['form_key'] ?? null;
            if (! is_string($key)) {
                continue;
            }
            $card = $ctx->card($key);
            if ($card === null) {
                continue;
            }
            $labels[$card->name] = $ctx->accessFor($card)->label();
        }
        if ($labels === []) {
            return null;
        }

        // 一轮里常常查好几张表、范围却都一样；按范围归并，避免「表 A：全部数据；表 B：全部数据；…」撑爆字段
        $distinct = array_unique(array_values($labels));
        if (count($distinct) === 1) {
            $summary = count($labels) === 1
                ? array_key_first($labels).'：'.$distinct[0]
                : $distinct[0].'（'.count($labels).' 张表）';
        } else {
            $summary = implode('；', array_map(static fn (string $name, string $label): string => $name.'：'.$label, array_keys($labels), $labels));
        }

        return mb_substr($summary, 0, self::SCOPE_LABEL_MAX);
    }

    private function assertSystem(int $companyId, int $systemAppId): void
    {
        if ($this->managedSession($companyId, $systemAppId) === null) {
            throw new \InvalidArgumentException('这个系统不是 AI 托管的系统，暂不支持问数。');
        }
    }

    private function assertDailyQuota(AiInsightSession $session): void
    {
        $limit = (int) config('deepseek.insight_daily_turns', 200);
        if ($limit <= 0) {
            return;
        }

        $used = AiInsightTurn::query()
            ->where('company_id', $session->company_id)
            ->where('user_id', $session->user_id)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($used >= $limit) {
            throw new \RuntimeException('今天的提问次数已达上限（'.$limit.' 次），明天再来吧。');
        }
    }
}
