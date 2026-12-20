<?php

namespace App\Domain\Guide;

use App\Domain\Guide\Models\GuideEntry;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Infrastructure\Llm\ModelGateway;
use App\Insight\Agent\TurnCancelled;

/**
 * 教程问答的一轮：先检索 → 模型判断够不够（不够自己再查）→ 出结论 + 正文 → 程序核对。
 * 用户在说一段业务需求时转成「需求分析」：换一套提示词，逐件事查资料，再给搭建方案。只输出文字，不动任何系统。
 * 事件：step {index,title,status,count}、verdict {…}（核对前的预览）、answer {delta}、answer_reset、ping。
 */
class GuideAgent
{
    /** 需求分析每次都带上的资料：字段类型、各版本额度、版本区别 */
    private const ALWAYS = ['form.field-types', 'billing.quota-by-edition', 'billing.edition-compare'];

    public function __construct(private readonly ModelGateway $gateway, private readonly GuideRetriever $retriever) {}

    /**
     * @param  list<array{question: string, support: ?string, verdict: ?array, answer: ?string}>  $history  旧的在前
     * @param  string  $mode  auto = 模型自己判断是问答还是需求分析；analysis = 用户指定要分析
     * @param  string  $extra  跟在问题后面的附件内容（已按资料包好）
     * @param  (callable(callable, callable): array)|null  $configure  转到配置助手；null = 没开或当前场景不能用
     * @return array{verdict: array, answer: string, check: array, steps: list<array>, usage: TokenUsage, model: ?string}
     */
    public function run(string $question, array $history, callable $emit, ?callable $cancelled = null, string $mode = 'auto', string $extra = '', ?callable $configure = null): array
    {
        $started = microtime(true);
        $halt = static function () use ($cancelled): void {
            if ($cancelled !== null && $cancelled()) {
                throw new TurnCancelled;
            }
        };
        $steps = [];
        $seen = [];
        $step = static function (string $title, int $count) use (&$steps, $emit): void {
            $steps[] = ['index' => count($steps), 'title' => $title, 'status' => 'done', 'count' => $count];
            $emit('step', end($steps));
        };

        if ($mode === 'config' && $configure !== null) {
            $r = $configure($halt, $step);

            return $r + ['steps' => $steps];
        }
        $analysis = $mode === 'analysis';
        $messages = $this->opening($question, $history, $analysis, $seen, $step, $extra);

        $usage = TokenUsage::zero();
        $model = null;
        $retried = false;
        $stream = null;
        $said = implode("\n", [...array_column(array_slice($history, -5), 'question'), $question]);
        $set = static function (string $k, int $default) use (&$analysis): int {
            return (int) config($analysis ? "guide.analysis.{$k}" : "guide.{$k}", $default);
        };
        $maxRounds = $set('max_rounds', 5);
        for ($round = 1; $round <= $maxRounds + 1; $round++) {
            $halt();
            $answered = false;
            $stream = new AnswerStream(
                function (array $meta) use ($emit, &$seen, $said, &$answered, &$analysis): void {
                    $answered = true;
                    [$all, $unread] = $this->withCited($meta, '', $seen);
                    $emit('verdict', AnswerCheck::run($meta, '', $all, $said, $unread, $analysis)['verdict']);
                },
                static function (string $delta) use ($emit): void {
                    $emit('answer', ['delta' => $delta]);
                },
            );
            $closing = $round >= $maxRounds || microtime(true) - $started > $set('time_limit', 120);
            $result = $this->gateway->purpose('guide')->streamWithTools($messages, $closing ? [] : GuidePrompt::tools($analysis, $configure !== null), [
                'on_reasoning' => static function () use ($halt): void { $halt(); },
                'on_content' => static function (string $d) use ($stream, $halt): void { $stream->push($d); $halt(); },
                'on_tick' => static function (float $elapsed) use ($emit, $halt): void { $emit('ping', ['elapsed' => (int) $elapsed]); $halt(); },
            ], ['thinking' => true, 'reasoning_effort' => (string) config($analysis ? 'guide.analysis.effort' : 'guide.effort', 'low'), 'max_tokens' => $set('max_tokens', 8192)]);
            $usage = $usage->plus($result->usage);
            $model = $result->model;
            $messages[] = $result->toAssistantMessage();

            if ($result->hasToolCalls()) {
                if ($answered) {
                    $emit('answer_reset', []);
                }
                $called = array_map(static fn (array $c): string => (string) ($c['function']['name'] ?? ''), $result->toolCalls);
                if ($configure !== null && in_array('configure_platform', $called, true)) {
                    // 要改平台设置：交给配置助手，它只能查和出确认卡
                    $r = $configure($halt, $step);

                    return ['usage' => $usage->plus($r['usage'])] + $r + ['steps' => $steps];
                }
                if (! $analysis && in_array('analyze_requirement', $called, true)) {
                    // 这是一段需求：换成需求分析的提示词，从头来
                    $analysis = true;
                    $messages = $this->opening($question, $history, true, $seen, $step, $extra);
                    $maxRounds = $round + $set('max_rounds', 5);

                    continue;
                }
                foreach ($result->toolCalls as $i => $call) {
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($call['id'] ?? 'call_'.$i), 'content' => $i < 6 ? $this->tool($call, $seen, $step) : '本轮查得太多，请先用已有资料。'];
                }
                if ($round >= $maxRounds - 1) {
                    $messages[] = ['role' => 'user', 'content' => '不要再查了，按已有资料直接作答；没有依据的就写 unknown。'];
                }

                continue;
            }
            if ($stream->meta() === null && ! $retried) {
                // 没按格式给结论：让它重写一次
                $retried = true;
                $emit('answer_reset', []);
                $messages[] = ['role' => 'user', 'content' => '格式不对。请严格先输出一行 <guide>{…}</guide>（里面是合法 JSON，检查括号和引号是否配对），再输出正文。'];
                $maxRounds = max($maxRounds, $round + 1);

                continue;
            }
            break;
        }

        [$all, $unread] = $this->withCited($stream?->meta() ?? [], (string) $stream?->body(), $seen);
        $checked = AnswerCheck::run($stream?->meta(), (string) $stream?->body(), $all, $said, $unread, $analysis);

        return $checked + ['steps' => $steps, 'usage' => $usage, 'model' => $model];
    }

    /**
     * 开场：检索一遍，拼好系统提示词、最近几轮对话和这次的问题。
     *
     * @param  array<string, GuideEntry>  $seen
     * @return list<array<string, mixed>>
     */
    private function opening(string $question, array $history, bool $analysis, array &$seen, callable $step, string $extra = ''): array
    {
        $last = $history === [] ? null : $history[count($history) - 1];
        $refs = $last === null ? [] : array_column((array) ($last['verdict']['refs'] ?? []), 'id');
        $short = mb_substr($question, 0, 500); // 检索用的文本太长会超出向量接口上限
        if ($analysis) {
            // 一段需求里有很多件事，拆开分别查；套餐额度和字段类型每次都要用到，直接带上
            $hits = $this->retriever->searchEach([$short, ...self::clauses($question)], 3, (int) config('guide.analysis.first_hits', 18));
            $carry = [...self::ALWAYS, ...array_slice($refs, 0, 14)];
        } else {
            // 追问往往省略主语：带上一问再检索一次；同时把上一轮用过的资料直接放进来
            $hits = $this->retriever->search($last === null ? [$short] : [$short, mb_substr($last['question'], 0, 300).' '.$short], (int) config('guide.first_hits', 8));
            $carry = array_slice($refs, 0, 4);
        }
        $have = array_map(static fn (array $h): string => $h['entry']->key, $hits);
        foreach ($this->retriever->read(array_values(array_unique($carry))) as $e) {
            if (! in_array($e->key, $have, true)) {
                $hits[] = ['entry' => $e];
            }
        }
        foreach ($hits as $h) {
            $seen[$h['entry']->key] = $h['entry'];
        }
        $step($analysis ? '拆开需求，逐项检索资料' : '检索教程资料', count($hits));

        // R3 降本：目录只列检索结果和上一轮用到的资料所在的模块（config guide.catalog=full 恢复全目录）
        $catalog = $this->retriever->catalog(config('guide.catalog', 'focused') === 'full' ? null
            : array_values(array_unique(array_map(static fn (array $h): string => (string) $h['entry']->module_label, $hits))));
        $messages = [['role' => 'system', 'content' => $analysis ? GuidePrompt::analysis($catalog) : GuidePrompt::system($catalog)]];
        $recent = array_slice($history, -5);
        foreach ($recent as $i => $h) {
            $messages[] = ['role' => 'user', 'content' => (string) $h['question']];
            $messages[] = ['role' => 'assistant', 'content' => self::recall($h, $analysis && $i === count($recent) - 1)];
        }
        $messages[] = ['role' => 'user', 'content' => GuidePrompt::user($question, $hits).$extra];

        return $messages;
    }

    /** 之前的回答怎么给模型看；接着改方案时，上一版要给全 */
    private static function recall(array $h, bool $full): string
    {
        $v = (array) ($h['verdict'] ?? []);
        $out = '（'.(($v['mode'] ?? '') === 'plan' ? '需求分析，' : '').'结论：'.(GuidePrompt::SUPPORT_LABEL[$h['support'] ?? 'unknown'] ?? '不确定').'）'.($v['summary'] ?? '');
        foreach ((array) ($v['questions'] ?? []) as $q) {
            $out .= "\n我问了：".$q['q'];
        }
        if ($full) {
            foreach ((array) ($v['points'] ?? []) as $p) {
                $out .= "\n- ".$p['name'].'：'.(GuidePrompt::SUPPORT_LABEL[$p['support']] ?? '').'。'.$p['note'].'（'.implode('、', $p['refs']).'）';
            }
        }
        // 角标 [1] 只对当时那次回答有意义，留着会被照抄
        return $out."\n".mb_substr((string) preg_replace('/\[\d+\]/', '', (string) $h['answer']), 0, $full ? 5000 : 1200);
    }

    /** @return list<string> 把一段需求按标点拆成一件件事 */
    private static function clauses(string $question): array
    {
        $parts = preg_split('/[，,。；;、\n！!？?：:]+|(?:然后|还要|以及|另外|并且)/u', $question) ?: [];

        return array_slice(array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => mb_strlen($p) >= 2 && mb_strlen($p) <= 200)), 0, 20);
    }

    /**
     * 模型只凭目录（标题 + 支持程度）引用、没读过正文的资料：确实存在就补进来一起核对，并标成 unread。
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, GuideEntry>  $seen
     * @return array{0: array<string, GuideEntry>, 1: list<string>}
     */
    private function withCited(array $meta, string $body, array $seen): array
    {
        preg_match_all('/[a-z0-9-]+\.[a-z0-9-]+/', json_encode([$meta['refs'] ?? [], $meta['points'] ?? []], JSON_UNESCAPED_UNICODE).implode(' ', preg_match_all('/\[\[[^\]\n]{1,300}\]\]/u', $body, $m) ? $m[0] : []), $ids);
        $unread = [];
        foreach ($this->retriever->read(array_values(array_diff(array_unique($ids[0]), array_keys($seen)))) as $e) {
            $seen[$e->key] = $e;
            $unread[] = $e->key;
        }

        return [$seen, $unread];
    }

    /** @param array<string, GuideEntry> $seen */
    private function tool(array $call, array &$seen, callable $step): string
    {
        $args = $call['function']['arguments'] ?? '{}';
        $args = is_array($args) ? $args : (json_decode((string) $args, true) ?: []);
        if (($call['function']['name'] ?? '') === 'read_guide') {
            $found = $this->retriever->read(array_slice(array_filter((array) ($args['ids'] ?? []), 'is_string'), 0, 10));
            $title = '读资料：'.implode('、', array_map(static fn (GuideEntry $e): string => $e->title, $found));
        } elseif (is_array($args['queries'] ?? null)) {
            $qs = array_slice(array_map(static fn (string $q): string => mb_substr(trim($q), 0, 100), array_filter($args['queries'], 'is_string')), 0, 8);
            $found = array_column($this->retriever->searchEach($qs, 3, 16), 'entry');
            $title = '再查：'.implode('、', $qs);
        } else {
            $q = mb_substr(trim((string) (is_scalar($args['query'] ?? '') ? $args['query'] ?? '' : '')), 0, 200);
            $found = array_column($this->retriever->search([$q], 6), 'entry');
            $title = '再查：'.$q;
        }
        $step(mb_substr($title, 0, 120), count($found));
        if ($found === []) {
            return '没有找到相关资料。';
        }
        $out = [];
        foreach ($found as $e) {
            // 已经给过正文的不重复贴，省 token
            $out[] = isset($seen[$e->key]) ? "（{$e->key} 已在上面给过）" : GuidePrompt::entry($e);
            $seen[$e->key] = $e;
        }

        return implode("\n\n", $out);
    }
}
