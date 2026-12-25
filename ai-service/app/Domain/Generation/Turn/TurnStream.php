<?php

namespace App\Domain\Generation\Turn;

use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 一个回合的事件流写端。
 *
 * 「回合」= 用户按一下按钮或发一句话之后，AI 从开始干活到给出结果的整段过程。
 * 回合期间发生的一切（状态行、深度思考、JSON 逐字打印、每张表单完成、最后说的话）
 * 都从这里写进 ai_gen_turn_events，由 TurnController::stream 尾随着推给浏览器。
 *
 * 写得省一点：thinking / json 的增量按 300ms 或 200 字合并成一行；状态行与深度思考
 * 同时落成 ai_gen_messages（kind=status / thinking），回合结束后对话流回放时还能看到；
 * 结束时把 delta 行清掉，表不会越长越大。
 */
final class TurnStream
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const EV_BEGIN = 'begin';

    public const EV_STATUS = 'status';

    public const EV_THINKING = 'thinking_delta';

    public const EV_JSON_START = 'json_start';

    public const EV_JSON = 'json_delta';

    public const EV_JSON_END = 'json_end';

    public const EV_ITEM = 'item_done';

    public const EV_PROGRESS = 'progress';

    public const EV_SAY = 'say';

    public const EV_CARD = 'card';

    public const EV_AGENT = 'agent';

    /** agent 事件的角色与状态 */
    public const AGENT_LEAD = 'lead';

    public const AGENT_MEMBER = 'member';

    public const AGENT_WORKING = 'working';

    public const AGENT_DONE = 'done';

    public const EV_DONE = 'done';

    public const EV_FAILED = 'failed';

    /** 增量多久合并写一次 */
    private const FLUSH_MS = 300;

    /** 攒到多少字就先写一次 */
    private const FLUSH_CHARS = 200;

    /** 直播期间思考消息最多隔这么久落一次库（每次都是整段重写，跟着每 300ms 的增量写太费） */
    private const THINKING_PERSIST_MS = 2000;

    /** 一个回合最多显示多少字真实思考 */
    private const REASONING_MAX_CHARS = 12000;

    /** 没打开深度思考时，模型写的「我在想什么」一次只留一两句、整个回合也有上限 */
    private const BRIEF_SENTENCES = 2;

    /** 软上限：到了就不再开新的一句，已经开始的那句说完 */
    private const BRIEF_CHARS = 120;

    private const BRIEF_TURN_CHARS = 360;

    /** 硬上限：一句话实在太长，退到最近的逗号处用句号收尾 */
    private const BRIEF_HARD_CHARS = 300;

    /** 心跳超过这个间隔没动，就当跑回合的进程已经死了 */
    public const STALE_AFTER_SECONDS = 10 * 60;

    /** 没有别的状态行可挂括注时，「模型排队中」单独占的那一行 */
    public const MODEL_WAIT_KEY = 'model_wait';

    private int $seq;

    private float $lastFlushAt;

    /** @var array<string, array{event: string, key: string|null, scope: string|null, text: string}> */
    private array $pending = [];

    /** @var array<string, string> scope → 已累计的思考文本 */
    private array $thinking = [];

    /** @var array<string, string> scope → 显示名 */
    private array $thinkingLabels = [];

    /** @var array<string, bool> scope → 下一段增量前要先空一行 */
    private array $breakBefore = [];

    /** @var array<int, array{key: string, text: string, state: string}> */
    private array $statusLines = [];

    /** @var array<string, string> key → 加括注前的原文 */
    private array $statusBase = [];

    private float $lastBeatAt = 0.0;

    private float $thinkingPersistedAt = 0.0;

    /** 第一段 / 最近一段思考推出的时刻，用来算「思考用时」 */
    private ?float $thinkingStartedAt = null;

    private float $thinkingLastAt = 0.0;

    /** 接着写上一个进程的思考时，它已经用掉的秒数 */
    private int $thinkingSecondsBefore = 0;

    /** @var array<string, bool> 哪些 scope 这次调用已经推过真实思考（'*' = 整个调用） */
    private array $reasoned = [];

    private int $reasoningChars = 0;

    /** F4（HK4 N3）：这一回合推过模型真实思考（深度思考）；落库时写进 payload.deep，前端据此决定标题叫不叫「深度思考」 */
    private bool $deep = false;

    /** F4（HK4 N3）：模型写在结果开头的思考不放（目录阶段改目录：没开深度思考，那段多是「他是想…我直接删掉就行」的自语） */
    private bool $quietModelThinking = false;

    /** @var array<string, array{chars: int, sentences: int}> 没打开深度思考时各 scope 这次调用已经放出去多少 */
    private array $brief = [];

    private int $briefChars = 0;

    /**
     * F5（HK5 H2）：没开深度思考时，模型写在结果开头的那段先按句攒着，凑够一句再过 ReasoningRelay::briefAllowed，
     * 整句放或整句丢（「他想在驾驶舱上加一张…我直接改就行」这类不放）。
     *
     * @var array<string, array{text: string, scope: ?string, label: ?string, whole?: true}>
     */
    private array $briefHold = [];

    /**
     * 简述里已经过关、但整句还没说完的部分（分号隔开的长句）：凑齐一整句才放，界面上不会留半句。
     *
     * @var array<string, string>
     */
    private array $briefOpen = [];

    /** @var array<string, true> 这一句太长、已经收尾，剩下的到句号为止都不要 */
    private array $briefSkip = [];

    /** @var array<string, array<string, mixed>> 这一回合出过场的专家（expert_id + scope 认同一条），随状态行落库 */
    private array $agents = [];

    /**
     * 思考去重（scope → 状态）。同一回合里模型被调好几次（判意图、改系统、校验没过再修），每次都把
     * 差不多同一段「我理解您要……」写一遍。新的一段开头和前面某段对得上时先压着，写出不一样的内容才放出去；
     * 一直对得上直到这段结束，就整段不发。
     *
     * @var array<string, array{seen: list<string>, cur: string, held: bool, sep: string}>
     */
    private array $paragraphs = [];

    private ?int $statusMessageId = null;

    private ?int $thinkingMessageId = null;

    private bool $closed = false;

    private function __construct(
        private AiGenSession $session,
        public readonly string $id,
        public readonly string $kind,
        int $seq,
    ) {
        $this->seq = $seq;
        $this->lastFlushAt = microtime(true);
    }

    // ---------- 生命周期 ----------

    /**
     * 开一个新回合。会覆盖会话上还挂着的旧回合 —— 调用方应先用 isRunning 判断。
     *
     * @param  array<string, mixed>  $meta  前端据此决定画什么（例如 label）
     */
    public static function begin(AiGenSession $session, string $kind, array $meta = []): self
    {
        $id = strtolower((string) Str::ulid());

        $session->update([
            'turn_json' => [
                'id' => $id,
                'kind' => $kind,
                'status' => self::RUNNING,
                'stage' => $session->stage->value,
                'started_at' => Carbon::now()->toIso8601String(),
                'finished_at' => null,
                'last_seq' => 0,
                'first_event_id' => null,
                'last_event_id' => 0,
                'meta' => $meta,
                'message' => null,
            ],
            'heartbeat_at' => Carbon::now(),
        ]);

        $stream = new self($session, $id, $kind, 0);
        $stream->emit(self::EV_BEGIN, ['kind' => $kind] + $meta);

        return $stream;
    }

    /**
     * 接着会话上正在跑的回合写。控制器开回合、worker 接着写，用的就是这个。
     */
    public static function resume(AiGenSession $session): ?self
    {
        $turn = $session->turn_json;

        if (! is_array($turn) || ($turn['status'] ?? '') !== self::RUNNING) {
            return null;
        }

        $seq = (int) (AiGenTurnEvent::query()->where('turn_id', (string) $turn['id'])->max('seq') ?? 0);

        $stream = new self($session, (string) $turn['id'], (string) ($turn['kind'] ?? ''), $seq);
        $stream->restoreFromEvents();

        return $stream;
    }

    /** @return array<string, mixed>|null */
    public static function current(AiGenSession $session): ?array
    {
        $turn = $session->turn_json;

        return is_array($turn) ? $turn : null;
    }

    public static function isRunning(AiGenSession $session): bool
    {
        $turn = self::current($session);

        return $turn !== null && ($turn['status'] ?? '') === self::RUNNING;
    }

    /** 回合还在 running，但心跳早就停了（进程被 kill / worker 超时） */
    public static function isStale(AiGenSession $session): bool
    {
        if (! self::isRunning($session)) {
            return false;
        }

        $beat = $session->heartbeat_at ?? $session->updated_at;

        return $beat === null || $beat->diffInSeconds(Carbon::now()) >= self::STALE_AFTER_SECONDS;
    }

    /** 失联的回合：标成失败并补一条 failed 事件，让尾随中的浏览器能收到结局 */
    public static function healStale(AiGenSession $session, string $reason = '生成进程失联，请重试'): bool
    {
        if (! self::isStale($session)) {
            return false;
        }

        $stream = self::resume($session);

        if ($stream === null) {
            return false;
        }

        $stream->fail($reason);

        // 进程被强杀时，会话锁要再过几分钟才过期、状态还停在「生成中」，紧接着的重发会被悄悄跳过或报「正在生成」
        // （锁见 Jobs\Concerns\SessionMutex）。已经判定失联，就把这两样一起放开
        AiGenSession::query()->whereKey($session->id)->where('status', SessionStatus::Generating->value)
            ->update(['status' => SessionStatus::Active->value]);
        try {
            Cache::lock('ai_gen:job:'.$session->id)->forceRelease();
        } catch (Throwable $e) {
            Log::warning('ai.turn.release_lock_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
        }
        $session->refresh();

        return true;
    }

    /** 给 API 的形状 */
    public static function present(AiGenSession $session): ?array
    {
        $turn = self::current($session);

        if ($turn === null) {
            return null;
        }

        return [
            'id' => (string) ($turn['id'] ?? ''),
            'kind' => (string) ($turn['kind'] ?? ''),
            'status' => (string) ($turn['status'] ?? ''),
            'stage' => (string) ($turn['stage'] ?? ''),
            'label' => (string) ($turn['meta']['label'] ?? ''),
            'message' => $turn['message'] ?? null,
            'started_at' => $turn['started_at'] ?? null,
            'finished_at' => $turn['finished_at'] ?? null,
            'first_event_id' => (int) ($turn['first_event_id'] ?? 0),
            'last_event_id' => (int) ($turn['last_event_id'] ?? 0),
            'alive' => self::isRunning($session) && ! self::isStale($session),
        ];
    }

    public function session(): AiGenSession
    {
        return $this->session;
    }

    /** 开回合时塞进去的元信息（例如控制器先落好的用户发言 id） */
    public function meta(string $key): mixed
    {
        $turn = $this->session->turn_json;

        return is_array($turn) ? ($turn['meta'][$key] ?? null) : null;
    }

    // ---------- 事件 ----------

    /**
     * 状态行。同一个 key 再次调用是更新（例如从「正在…」变成「…完成」）；
     * 新 key 以 running 出现时，前一条还在 running 的自动算完成。
     */
    public function status(string $key, string $text, string $state = 'running'): void
    {
        $found = false;
        // 调用方主动换了文案，之前加的括注就作废
        unset($this->statusBase[$key]);

        foreach ($this->statusLines as $i => $line) {
            if ($line['key'] === $key) {
                $this->statusLines[$i]['text'] = $text;
                $this->statusLines[$i]['state'] = $state;
                $found = true;
            } elseif ($state === 'running' && $line['state'] === 'running') {
                $this->statusLines[$i]['state'] = 'done';
            }
        }

        if (! $found) {
            $this->statusLines[] = ['key' => $key, 'text' => $text, 'state' => $state];
        }

        $this->persistStatus();
        $this->emit(self::EV_STATUS, ['key' => $key, 'text' => $text, 'state' => $state]);
    }

    /** 把某条状态行标成完成，可顺带换文案 */
    public function statusDone(string $key, ?string $text = null): void
    {
        foreach ($this->statusLines as $line) {
            if ($line['key'] === $key) {
                $this->status($key, $text ?? $line['text'], 'done');

                return;
            }
        }

        if ($text !== null) {
            $this->status($key, $text, 'done');
        }
    }

    /**
     * 给当前正在跑的那条状态行加（或去掉）一句括注，比如「（模型排队中，请稍候）」。
     * 不新开状态行，免得把正在跑的那条误标成完成。
     */
    public function hint(?string $hint): void
    {
        foreach (array_reverse($this->statusLines, true) as $line) {
            if ($line['state'] !== 'running' || $line['key'] === self::MODEL_WAIT_KEY) {
                continue;
            }

            $key = $line['key'];
            $base = $this->statusBase[$key] ?? $line['text'];
            $text = $hint === null ? $base : $base.'（'.$hint.'）';

            if ($text !== $line['text']) {
                $this->status($key, $text, 'running');
            }

            // status() 会清掉记录，这里补回去，下次还能还原成原文
            $this->statusBase[$key] = $base;

            return;
        }

        // 没有正在跑的状态行可挂（上一条已经标完成、模型调用本身没有状态行）：单独起一行
        if ($hint !== null) {
            $this->status(self::MODEL_WAIT_KEY, $hint);

            return;
        }

        foreach ($this->statusLines as $line) {
            if ($line['key'] === self::MODEL_WAIT_KEY && $line['state'] === 'running') {
                $this->status(self::MODEL_WAIT_KEY, '模型已开始输出', 'done');

                return;
            }
        }
    }

    /**
     * 只续心跳，不发事件。模型排队、长时间没有增量可发时调用，免得被当成进程失联。
     */
    public function heartbeat(): void
    {
        if ($this->closed || microtime(true) - $this->lastBeatAt < 5) {
            return;
        }

        $this->lastBeatAt = microtime(true);
        $this->session->heartbeat_at = Carbon::now();
        AiGenSession::query()->whereKey($this->session->id)->update(['heartbeat_at' => Carbon::now()]);
    }

    /**
     * 模型写在结果开头的那段思考（不是 reasoning）的一小段。scope 用来区分并行的多条思考（专家模式一模块一条）。
     *
     * 用户打开了深度思考、且已经推过真实思考时，这段只是复述，不再显示；没打开时只放出一两句。
     * 老会话没有这个设置（deepThink() = null），照旧全放。
     */
    public function thinkingDelta(string $text, ?string $scope = null, ?string $scopeLabel = null): void
    {
        $scopeKey = $scope ?? '';

        if ($this->quietModelThinking || isset($this->reasoned['*']) || isset($this->reasoned[$scopeKey])) {
            return;
        }

        // F5（HK5 H2）：没开深度思考时按句过滤再只放一两句；没选过的老会话（null）不截短，但自言自语照样滤掉
        if (ModelScope::deepThink() !== true) {
            $this->holdBrief($scopeKey, $scope, $scopeLabel, $text);

            return;
        }

        $this->pushThinking($text, $scope, $scopeLabel);
    }

    /** @var array<string, array<string, true>> 这一回合各范围已经放出去的句子（去重用） */
    private array $saidSentences = [];

    /** F5（HK5 H2）：按句攒，凑够一句再判断 */
    private function holdBrief(string $scopeKey, ?string $scope, ?string $scopeLabel, string $text): void
    {
        if (ModelScope::deepThink() === false) {
            $this->holdSentences($scopeKey, $scope, $scopeLabel, $text);

            return;
        }

        $hold = $this->briefHold[$scopeKey] ?? ['text' => '', 'scope' => $scope, 'label' => $scopeLabel];
        $hold['text'] .= $text;
        $hold['label'] = $scopeLabel ?? $hold['label'];

        while (preg_match('/^(.*?(?:[。！？；!?]+[”」』）]*|\n+))/su', $hold['text'], $m) === 1) {
            $hold['text'] = substr($hold['text'], strlen($m[1]));
            $this->releaseBrief($scopeKey, $hold['scope'], $hold['label'], $m[1]);
        }

        if (mb_strlen($hold['text']) >= 160) {
            $this->releaseBrief($scopeKey, $hold['scope'], $hold['label'], $hold['text']);
            $hold['text'] = '';
        }

        $this->briefHold[$scopeKey] = $hold;
    }

    /**
     * 没开深度思考：一次放一整句。怎么分块流进来都一样 —— 句号后面还要再看到一个字才算说完
     * （后引号、连着的标点归上一句），太长的一句在固定的字数处收尾，不看这一块来了多少字。
     */
    private function holdSentences(string $scopeKey, ?string $scope, ?string $scopeLabel, string $text): void
    {
        // whole：收尾时（已经出了 ModelScope）还认得这段要按整句放
        $hold = $this->briefHold[$scopeKey] ?? ['text' => '', 'scope' => $scope, 'label' => $scopeLabel, 'whole' => true];
        $hold['text'] .= $text;
        $hold['label'] = $scopeLabel ?? $hold['label'];

        while (true) {
            $ended = preg_match('/^(.*?(?:[。！？；!?]++[”」』）]*+|\n++))(?=.)/su', $hold['text'], $m) === 1;
            $piece = $ended ? $m[1] : $hold['text'];
            if ($ended) {
                $hold['text'] = substr($hold['text'], strlen($piece));
            } elseif (mb_strlen($piece) <= self::BRIEF_HARD_CHARS || preg_match('/(?:[。！？；!?][”」』）]*|\n)$/u', $piece) === 1) {
                break;
            } else {
                // 三百字还没说完一句：先收尾，剩下的到句号为止都不要
                $hold['text'] = '';
            }
            $this->releaseSentence($scopeKey, $hold['scope'], $hold['label'], $piece);
            if (! $ended) {
                $this->briefSkip[$scopeKey] = true;
            }
        }

        $this->briefHold[$scopeKey] = $hold;
    }

    private function releaseSentence(string $scopeKey, ?string $scope, ?string $scopeLabel, string $piece): void
    {
        $over = preg_match('/(?:[。！？!?][”」』）]*|\n)$/u', $piece) === 1;
        if (isset($this->briefSkip[$scopeKey])) {
            if ($over) {
                unset($this->briefSkip[$scopeKey]);
            }

            return;
        }

        $long = mb_strlen($piece) > self::BRIEF_HARD_CHARS;
        $text = $long ? mb_substr($piece, 0, self::BRIEF_HARD_CHARS + 1) : $piece;
        $text = trim($text) !== '' && ReasoningRelay::briefAllowed($text) ? ReasoningRelay::plainWords(ltrim($text, "\n")) : '';
        $this->briefOpen[$scopeKey] = ($this->briefOpen[$scopeKey] ?? '').$text;

        if ($over || $long) {
            $this->closeSentence($scopeKey, $scope, $scopeLabel);
        }
    }

    /** 一整句齐了：没超软上限就放，太长的退到逗号处；这一回合同一范围里说过的不再说 */
    private function closeSentence(string $scopeKey, ?string $scope, ?string $scopeLabel): void
    {
        $text = $this->briefOpen[$scopeKey] ?? '';
        unset($this->briefOpen[$scopeKey]);
        $used = $this->brief[$scopeKey] ?? ['chars' => 0, 'sentences' => 0];
        if (trim($text) === '' || $used['sentences'] >= self::BRIEF_SENTENCES || $used['chars'] >= self::BRIEF_CHARS || $this->briefChars >= self::BRIEF_TURN_CHARS) {
            return;
        }

        $text = self::endSentence($text, self::BRIEF_HARD_CHARS - $used['chars']);
        $key = self::paragraphKey($text);
        if (mb_strlen($key) >= 8) {
            if (isset($this->saidSentences[$scopeKey][$key])) {
                return;
            }
            $this->saidSentences[$scopeKey][$key] = true;
        }

        $used['chars'] += mb_strlen($text);
        $used['sentences']++;
        $this->briefChars += mb_strlen($text);
        $this->brief[$scopeKey] = $used;
        $this->pushThinking($text, $scope, $scopeLabel);
    }

    /** 不超过 $max 字的完整一句：超了就退到最近的逗号（没有逗号就在上限处），末尾一定是收句的标点 */
    public static function endSentence(string $text, int $max): string
    {
        if (mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, max(1, $max - 1));
            if (preg_match('/^(.{4,})[，、；：,;:][^，、；：,;:]*$/su', $text, $m) === 1) {
                $text = $m[1];
            }
        }
        if (preg_match('/[。！？!?][”」』）]*\s*$|\n$/u', $text) === 1) {
            return $text;
        }

        return preg_replace('/[，、；：,;:…\s]+$/u', '', $text).'。';
    }

    private function releaseBrief(string $scopeKey, ?string $scope, ?string $scopeLabel, string $sentence): void
    {
        if (trim($sentence) === '' || ! ReasoningRelay::notMusing($sentence)) {
            return;
        }

        $text = ReasoningRelay::plainWords(ltrim($sentence, "\n"));
        // 复测 F6 · 轻微：修复轮重写同一段思考（会话 65 #4130 同一段出现三遍）：这一回合同一范围里已经说过的句子不再说
        $key = self::paragraphKey($text);
        if (mb_strlen($key) >= 8) {
            if (isset($this->saidSentences[$scopeKey][$key])) {
                return;
            }
            $this->saidSentences[$scopeKey][$key] = true;
        }
        $this->pushThinking($text, $scope, $scopeLabel);
    }

    /**
     * 一次调用说完了：没有句号的最后半句也判断掉。
     *
     * @param  bool  $all  false = 只是中途要发别的事件：没开深度思考时，还没说完的半句接着攒
     */
    private function settleBrief(bool $all = true, ?string $only = null): void
    {
        if ($this->briefHold === [] && $this->briefOpen === []) {
            return;
        }

        $holds = $this->briefHold;
        $this->briefHold = [];

        foreach ($holds as $scopeKey => $hold) {
            if (! isset($hold['whole'])) {
                if (trim($hold['text']) !== '') {
                    $this->releaseBrief((string) $scopeKey, $hold['scope'], $hold['label'], $hold['text']);
                }

                continue;
            }
            if ($only !== null && (string) $scopeKey !== $only) {
                $this->briefHold[$scopeKey] = $hold;

                continue;
            }
            if (! $all && preg_match('/[。！？!?][”」』）]*$|\n$/u', $hold['text']) !== 1) {
                $this->briefHold[$scopeKey] = $hold;

                continue;
            }
            if ($hold['text'] !== '') {
                $this->releaseSentence((string) $scopeKey, $hold['scope'], $hold['label'], $hold['text']);
            }
            if ($all) {
                $this->closeSentence((string) $scopeKey, $hold['scope'], $hold['label']);
                unset($this->briefSkip[$scopeKey]);
            }
        }
    }

    /** 模型真实的思考过程（已由 ReasoningRelay 过滤）。只在用户打开深度思考时有 */
    public function reasoningDelta(string $text, ?string $scope = null, ?string $scopeLabel = null): void
    {
        $this->reasoned[$scope ?? '*'] = true;
        $this->deep = true;

        if ($this->reasoningChars >= self::REASONING_MAX_CHARS) {
            return;
        }

        $this->reasoningChars += mb_strlen($text);

        if ($this->reasoningChars >= self::REASONING_MAX_CHARS) {
            $text .= "\n（思考过程较长，后面的不再逐字显示）";
        }

        $this->pushThinking($text, $scope, $scopeLabel);
    }

    /** 这一回合不放模型写在结果里的那段思考（只留状态行）。目录阶段的对话用 */
    public function quietModelThinking(): void
    {
        $this->quietModelThinking = true;
    }

    /** 新的一次模型调用开始：上一次有没有真实思考、简述放了几句，都重新算 */
    public function expectThinking(?string $scope = null): void
    {
        unset($this->reasoned['*'], $this->reasoned[$scope ?? '*']);
        $this->brief = $scope === null ? [] : array_diff_key($this->brief, [$scope => true]);

        // 两次调用的思考之间空一行，别黏成一段
        if (($this->thinking[$scope ?? ''] ?? '') !== '') {
            $this->breakBefore[$scope ?? ''] = true;
        }
    }

    private function pushThinking(string $text, ?string $scope, ?string $scopeLabel): void
    {
        if ($text === '') {
            return;
        }

        $scopeKey = $scope ?? '';

        // 系统写的一段话之后紧接着模型流出来的字：中间空一行，别黏成一段
        if (! empty($this->breakBefore[$scopeKey])) {
            $text = "\n\n".$text;
            unset($this->breakBefore[$scopeKey]);
        }

        $text = $this->dedupeParagraphs($scopeKey, $text);

        if ($text === '') {
            return;
        }

        $this->thinking[$scopeKey] = ($this->thinking[$scopeKey] ?? '').$text;
        $this->thinkingLastAt = microtime(true);
        $this->thinkingStartedAt ??= $this->thinkingLastAt;

        if ($scopeLabel !== null) {
            $this->thinkingLabels[$scopeKey] = $scopeLabel;
        }

        $this->bufferDelta(self::EV_THINKING, null, $scope, $text);
    }

    /**
     * 按段过一遍：返回这次真正要放出去的文字（可能为空）。段与段之间以空行分隔。
     * 正在写的一段只要还是前面某段的开头就先压着；结束时仍然对得上（同一段又写了一遍）就丢掉。
     */
    private function dedupeParagraphs(string $scopeKey, string $text): string
    {
        $state = $this->paragraphs[$scopeKey] ?? ['seen' => [], 'cur' => '', 'held' => true, 'sep' => ''];
        $out = '';

        foreach (preg_split('/(\n{2,})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            if (preg_match('/^\n{2,}$/u', $piece) === 1) {
                $key = self::paragraphKey($state['cur']);

                if (! $state['held'] && $key !== '') {
                    $state['seen'][] = $key;
                }

                // 压着的那段到这里还和前面某段对得上：是重复的，不发。分隔符留到下一段真放出去时再补
                if ($state['held'] && $key === '') {
                    $state['sep'] = $state['sep'] !== '' ? $state['sep'] : $piece;
                } else {
                    $state['sep'] = $piece;
                }

                $state['cur'] = '';
                $state['held'] = true;

                continue;
            }

            $state['cur'] .= $piece;

            if (! $state['held']) {
                $out .= $piece;

                continue;
            }

            $key = self::paragraphKey($state['cur']);

            if ($key === '' || $this->repeatsSeen($state['seen'], $key)) {
                continue;
            }

            // 写出了不一样的内容：把压着的这段连同前面的空行一起放出去
            $state['held'] = false;
            $hasOutput = ($this->thinking[$scopeKey] ?? '') !== '' || $out !== '';
            $out .= ($hasOutput ? $state['sep'] : ltrim($state['sep'], "\n")).$state['cur'];
            $state['sep'] = '';
        }

        $this->paragraphs[$scopeKey] = $state;

        return $out;
    }

    /** @param list<string> $seen */
    private function repeatsSeen(array $seen, string $key): bool
    {
        foreach ($seen as $paragraph) {
            if (str_starts_with($paragraph, $key)) {
                return true;
            }
        }

        return false;
    }

    /** 比较时不管空白和标点 */
    private static function paragraphKey(string $text): string
    {
        return preg_replace('/[\s\p{P}]+/u', '', $text) ?? $text;
    }

    /** 一整段系统写好的思考（不是模型流出来的），一次推完，自成一段 */
    public function thinking(string $text, ?string $scope = null): void
    {
        $scopeKey = $scope ?? '';
        $existing = $this->thinking[$scopeKey] ?? '';

        if ($existing !== '' && ! str_ends_with($existing, "\n")) {
            $text = "\n\n".$text;
        }

        unset($this->breakBefore[$scopeKey]);
        $this->pushThinking($text, $scope, null);
        $this->breakBefore[$scopeKey] = true;
        $this->flush();
    }

    public function jsonStart(string $key, string $label = ''): void
    {
        $this->emit(self::EV_JSON_START, ['key' => $key, 'label' => $label]);
    }

    public function jsonDelta(string $key, string $text): void
    {
        if ($text === '') {
            return;
        }

        $this->bufferDelta(self::EV_JSON, $key, null, $text);
    }

    public function jsonEnd(string $key, bool $ok = true, ?string $error = null): void
    {
        $this->emit(self::EV_JSON_END, ['key' => $key, 'ok' => $ok, 'error' => $error]);
    }

    /**
     * 某一项（一张表单、一个产物）完成。
     *
     * @param  array<string, mixed>  $meta
     */
    public function itemDone(Stage|string $stage, string $key, array $meta = []): void
    {
        $this->emit(self::EV_ITEM, [
            'stage' => $stage instanceof Stage ? $stage->value : $stage,
            'key' => $key,
        ] + $meta);
    }

    /** @param array<string, mixed> $progress */
    public function progress(array $progress): void
    {
        $this->emit(self::EV_PROGRESS, $progress);
    }

    /**
     * AI 对用户说的一句话。立刻落成对话消息，回放时就在它该在的位置。
     *
     * @param  array<string, mixed>  $extra
     */
    public function say(string $text, array $extra = []): AiGenMessage
    {
        // 思考先于说话：先把思考落下去，历史顺序才对
        $this->flush();
        $this->persistThinking();

        $message = AiGenMessage::query()->create([
            'session_id' => $this->session->id,
            'turn_id' => $this->id,
            'stage' => $this->session->stage->value,
            'role' => 'system',
            'kind' => 'say',
            'is_conversation' => true,
            'content' => $text,
            'payload_json' => $extra === [] ? null : $extra,
            // 计划模式（契约 43 · 2.1）：回合开头记下的模式，气泡上方小字用；不在两种之内（流水线回合等）不打
            'edit_mode' => in_array($mode = $this->meta('edit_mode'), ['direct', 'plan'], true) ? $mode : null,
        ]);

        $this->emit(self::EV_SAY, ['message_id' => $message->id, 'text' => $text] + $extra);

        return $message;
    }

    /**
     * 让前端摆一张卡片（问题卡、追问卡、目录完成卡…）。卡片内容来自会话状态，
     * 这里只是通知「该刷新了」。
     *
     * @param  array<string, mixed>  $payload
     */
    public function card(string $kind, array $payload = []): void
    {
        $this->emit(self::EV_CARD, ['kind' => $kind] + $payload);
    }

    /**
     * 某位专家开始 / 结束处理某一块（契约 30 · 2.4，B4 调用）。前端据此显示「××专家智能体正在工作」。
     *
     * 同时记在状态消息的 payload.agents 里，刷新后仍能显示「由哪几位专家完成」。
     *
     * @param  int|null  $expertId  null = 通用（没有匹配到行业专家）
     * @param  string|null  $scope  在做哪张表单 / 哪个模块的显示名；总体工作传 null
     */
    public function agent(?int $expertId, string $name, string $role, ?string $scope = null, string $state = self::AGENT_WORKING): void
    {
        $agent = [
            'expert_id' => $expertId,
            'name' => mb_substr(trim($name), 0, 60),
            'role' => $role === self::AGENT_LEAD ? self::AGENT_LEAD : self::AGENT_MEMBER,
            'scope' => mb_substr(trim((string) $scope), 0, 120),
            'state' => $state === self::AGENT_DONE ? self::AGENT_DONE : self::AGENT_WORKING,
        ];
        $this->agents[($expertId ?? $agent['name']).'|'.$agent['scope']] = $agent;

        if ($this->statusMessageId !== null) {
            $this->persistStatus();
        }

        $this->emit(self::EV_AGENT, $agent);
    }

    /** @param array<string, mixed> $payload */
    public function finish(array $payload = []): void
    {
        if ($this->closed) {
            return;
        }

        $this->flush();
        $this->persistThinking();
        $this->closeOpenStatusLines();
        $this->emit(self::EV_DONE, $payload);
        $this->close(self::DONE, null);
    }

    public function fail(string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $this->flush();
        $this->persistThinking();

        // 还在转圈的状态行停下来标成失败，刷新页面回放时才不会一直转
        foreach ($this->statusLines as $line) {
            if ($line['state'] === 'running') {
                $this->status($line['key'], $line['text'], 'failed');
            }
        }

        $this->emit(self::EV_FAILED, ['message' => $reason]);
        $this->close(self::FAILED, $reason);
    }

    /**
     * 把攒着的增量写出去。模型流很快时每 300ms 一行，很慢时每个 chunk 一行。
     *
     * @param  string|null  $scope  几个模块同时生成时只收这一个的尾巴，别把其他模块正说着的半句当成说完了
     */
    public function flush(?string $scope = null): void
    {
        // F5（HK5 H2）：调用方在一次模型调用说完、或要发别的事件时才 flush，攒着的半句这时判断掉
        $this->settleBrief(true, $scope);
        $this->writePending();
    }

    private function writePending(): void
    {
        if ($this->pending === []) {
            return;
        }

        $rows = [];
        $now = Carbon::now();

        foreach ($this->pending as $delta) {
            $payload = ['text' => $delta['text']];

            if ($delta['key'] !== null) {
                $payload['key'] = $delta['key'];
            }

            if ($delta['scope'] !== null) {
                $payload['scope'] = $delta['scope'];
                $payload['label'] = $this->thinkingLabels[$delta['scope']] ?? null;
            }

            $rows[] = [
                'session_id' => $this->session->id,
                'turn_id' => $this->id,
                'seq' => ++$this->seq,
                'event' => $delta['event'],
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => $now,
            ];
        }

        $this->pending = [];
        $this->lastFlushAt = microtime(true);

        AiGenTurnEvent::query()->insert($rows);

        // 第一段立刻落库（占住它在对话里的位置），之后隔一阵再写；说话、收尾时会强制落一次
        if ($this->thinking !== [] && ($this->thinkingMessageId === null || (microtime(true) - $this->thinkingPersistedAt) * 1000 >= self::THINKING_PERSIST_MS)) {
            $this->persistThinking();
        }

        $this->touch();
    }

    // ---------- 内部 ----------

    private function bufferDelta(string $event, ?string $key, ?string $scope, string $text): void
    {
        $bucket = $event.'|'.($key ?? '').'|'.($scope ?? '');

        if (! isset($this->pending[$bucket])) {
            $this->pending[$bucket] = ['event' => $event, 'key' => $key, 'scope' => $scope, 'text' => ''];
        }

        $this->pending[$bucket]['text'] .= $text;

        $chars = 0;

        foreach ($this->pending as $delta) {
            $chars += mb_strlen($delta['text']);
        }

        if ($chars >= self::FLUSH_CHARS || (microtime(true) - $this->lastFlushAt) * 1000 >= self::FLUSH_MS) {
            // 增量自己凑够了量才写：别在句子中间去判断攒着的半句
            $this->writePending();
        }
    }

    /** @param array<string, mixed> $payload */
    private function emit(string $event, array $payload): void
    {
        // 非增量事件之前，先把攒着的增量写掉，顺序才不会乱
        $this->settleBrief(false);
        $this->writePending();

        $row = AiGenTurnEvent::query()->create([
            'session_id' => $this->session->id,
            'turn_id' => $this->id,
            'seq' => ++$this->seq,
            'event' => $event,
            'payload_json' => $payload,
            'created_at' => Carbon::now(),
        ]);

        $this->touch($row->id);
    }

    /** 刷心跳与最新事件号。只改这几列，不碰会话的其他状态 */
    private function touch(?int $eventId = null): void
    {
        $turn = $this->session->turn_json;

        if (! is_array($turn) || ($turn['id'] ?? null) !== $this->id) {
            AiGenSession::query()->whereKey($this->session->id)->update(['heartbeat_at' => Carbon::now()]);

            return;
        }

        $turn['last_seq'] = $this->seq;
        $turn['status_message_id'] = $this->statusMessageId;
        $turn['thinking_message_id'] = $this->thinkingMessageId;

        if ($eventId !== null) {
            $turn['last_event_id'] = $eventId;
            // 浏览器从这一行开始尾随，就能把整个回合从头回放出来
            $turn['first_event_id'] ??= $eventId;
        }

        $this->session->turn_json = $turn;
        $this->session->heartbeat_at = Carbon::now();

        AiGenSession::query()->whereKey($this->session->id)->update([
            'turn_json' => json_encode($turn, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'heartbeat_at' => Carbon::now(),
        ]);
    }

    private function close(string $status, ?string $message): void
    {
        $this->closed = true;

        $turn = $this->session->turn_json;

        if (is_array($turn) && ($turn['id'] ?? null) === $this->id) {
            $turn['status'] = $status;
            $turn['finished_at'] = Carbon::now()->toIso8601String();
            $turn['message'] = $message;
            $turn['last_seq'] = $this->seq;

            $this->session->turn_json = $turn;

            AiGenSession::query()->whereKey($this->session->id)->update([
                'turn_json' => json_encode($turn, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'heartbeat_at' => Carbon::now(),
            ]);
        }

        // 增量行只在直播时有用；结束后留着只会把表撑大
        AiGenTurnEvent::query()
            ->where('turn_id', $this->id)
            ->whereIn('event', [self::EV_THINKING, self::EV_JSON])
            ->delete();
    }

    private function closeOpenStatusLines(): void
    {
        $changed = false;

        foreach ($this->agents as $k => $agent) {
            if ($agent['state'] !== self::AGENT_DONE) {
                $this->agents[$k]['state'] = self::AGENT_DONE;
                $changed = $this->statusMessageId !== null;
            }
        }

        foreach ($this->statusLines as $i => $line) {
            if ($line['state'] === 'running') {
                $this->statusLines[$i]['state'] = 'done';
                $changed = true;
            }
        }

        if ($changed) {
            $this->persistStatus();
        }
    }

    private function persistStatus(): void
    {
        $payload = ['lines' => array_values($this->statusLines)]
            + ($this->agents === [] ? [] : ['agents' => array_values($this->agents)]);
        $last = $this->statusLines[count($this->statusLines) - 1] ?? null;
        $content = (string) ($last['text'] ?? '');

        if ($this->statusMessageId === null) {
            $message = AiGenMessage::query()->create([
                'session_id' => $this->session->id,
                'turn_id' => $this->id,
                'stage' => $this->session->stage->value,
                'role' => 'system',
                'kind' => 'status',
                'is_conversation' => true,
                'content' => $content,
                'payload_json' => $payload,
            ]);
            $this->statusMessageId = $message->id;

            return;
        }

        AiGenMessage::query()->whereKey($this->statusMessageId)->update([
            'content' => $content,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
    }

    private function persistThinking(): void
    {
        if ($this->thinking === []) {
            return;
        }

        $this->thinkingPersistedAt = microtime(true);
        $scopes = [];
        $parts = [];

        foreach ($this->thinking as $scope => $text) {
            $label = $this->thinkingLabels[$scope] ?? ($scope === '' ? null : $scope);
            $scopes[] = ['scope' => $scope === '' ? null : $scope, 'label' => $label, 'text' => $text];
            $parts[] = $label !== null && count($this->thinking) > 1 ? '【'.$label.'】'.$text : $text;
        }

        $content = implode("\n\n", $parts);
        $payload = [
            'scopes' => $scopes,
            'deep' => $this->deep,
            'seconds' => $this->thinkingSecondsBefore + ($this->thinkingStartedAt === null ? 0 : max(1, (int) round($this->thinkingLastAt - $this->thinkingStartedAt))),
        ];

        if ($this->thinkingMessageId === null) {
            $message = AiGenMessage::query()->create([
                'session_id' => $this->session->id,
                'turn_id' => $this->id,
                'stage' => $this->session->stage->value,
                'role' => 'system',
                'kind' => 'thinking',
                'is_conversation' => true,
                'content' => $content,
                'payload_json' => $payload,
            ]);
            $this->thinkingMessageId = $message->id;

            return;
        }

        AiGenMessage::query()->whereKey($this->thinkingMessageId)->update([
            'content' => $content,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
    }

    /** resume 时把状态行与已落库的消息 id 找回来，接着写而不是另起一条 */
    private function restoreFromEvents(): void
    {
        $turn = $this->session->turn_json ?? [];
        $ids = array_values(array_filter([
            $turn['status_message_id'] ?? null,
            $turn['thinking_message_id'] ?? null,
        ]));

        if ($ids === []) {
            return;
        }

        $messages = AiGenMessage::query()
            ->where('session_id', $this->session->id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        foreach ($messages as $message) {
            if ($message->kind === 'status') {
                $this->statusMessageId = $message->id;
                $this->statusLines = array_values(array_map(
                    fn (array $line): array => [
                        'key' => (string) ($line['key'] ?? ''),
                        'text' => (string) ($line['text'] ?? ''),
                        'state' => (string) ($line['state'] ?? 'done'),
                    ],
                    $message->payload_json['lines'] ?? [],
                ));

                foreach ($message->payload_json['agents'] ?? [] as $agent) {
                    $this->agents[($agent['expert_id'] ?? $agent['name'] ?? '').'|'.($agent['scope'] ?? '')] = $agent;
                }
            } elseif ($message->kind === 'thinking') {
                $this->thinkingMessageId = $message->id;
                $this->thinkingSecondsBefore = (int) ($message->payload_json['seconds'] ?? 0);

                foreach ($message->payload_json['scopes'] ?? [] as $scope) {
                    $key = (string) ($scope['scope'] ?? '');
                    $this->thinking[$key] = (string) ($scope['text'] ?? '');
                    // 上一个进程已经放出去的段落也算见过：换了进程接着写，同一段不再出第二遍
                    $this->paragraphs[$key] = [
                        'seen' => array_values(array_filter(array_map(self::paragraphKey(...), preg_split('/\n{2,}/u', $this->thinking[$key]) ?: []))),
                        'cur' => '',
                        'held' => true,
                        'sep' => '',
                    ];

                    if (($scope['label'] ?? null) !== null) {
                        $this->thinkingLabels[$key] = (string) $scope['label'];
                    }
                }
            }
        }
    }
}
