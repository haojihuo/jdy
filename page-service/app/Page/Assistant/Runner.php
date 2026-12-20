<?php

namespace App\Page\Assistant;

use App\Billing\AiService;
use App\Billing\PageBilling;
use App\Llm\LlmException;
use App\Llm\ModelGateway;
use App\Llm\ModelSpec;
use App\Models\AssistRun;
use App\Models\AssistShot;
use App\Models\Page;
use App\Page\Assistant\Shot\ShotTaker;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 助手转圈干活：问模型 → 模型要调工具 → 执行、把结果给它 → 再问……直到它交付、要等人、被停、或者超了上限。
 *
 * 由后台进程调（page:assist-work），进来的时候任务已经被这个进程接下（status = running），企业已经定好（CompanyContext）。
 * 等人的时候（问了问题、交了方案）把任务状态改成等待就返回——**不占着进程**；人回答了，任务回到排队，哪个进程有空哪个接着做。
 *
 * 一轮任务的上限（config/assistant.php）：来回 30 次、累计干活 20 分钟（等人的时间不算）、输入 50 万 / 输出 8 万 token、
 * 源码整体重写 5 次、看图 2 次。到了就停下来，把已经做到的版本留给人，不硬撑。
 *
 * 不用 tool_choice 逼模型调某个工具（Kimi 思考开着时会回 400）：流程靠系统提示，加上工具里的检查
 * （没确认方案不让读新表、没编译通过不让交、没看图先别交）。
 */
final class Runner
{
    public function __construct(
        private readonly ModelGateway $gateway,
        private readonly Tools $tools,
        private readonly Prompt $prompt,
        private readonly EventLog $events,
        private readonly AiService $ai,
        private readonly RunCloser $closer,
        private readonly PageBilling $billing,
    ) {}

    public function work(AssistRun $run): void
    {
        $page = Page::query()->find($run->page_id);
        if ($page === null) {
            $this->closer->close($run, AssistRun::FAILED, 'INTERNAL', '这个页面已经删掉了。', false);

            return;
        }
        $c = new RunContext($run, $page, $this->events);
        try {
            $this->loop($c);
        } catch (RunStop $e) {
            $c->clock();
            $this->closer->close($run, AssistRun::FAILED, $e->errorCode, $e->getMessage(), $e->retryable);
        } catch (Throwable $e) {
            Log::error('page.assistant.crashed', ['run_id' => $run->id, 'page_id' => $run->page_id, 'error' => mb_substr($e->getMessage(), 0, 500), 'at' => $e->getFile().':'.$e->getLine()]);
            $c->clock();
            $this->closer->close($run, AssistRun::FAILED, 'INTERNAL', '助手这边出了点问题，这一轮没做完。说一句「继续」我接着做。', true);
        }
    }

    private function loop(RunContext $c): void
    {
        $run = $c->run;
        $run->started_at ??= now();
        $this->resume($c);
        $sink = new RunSink($c, $this->ai);

        while (true) {
            if ($c->stopRequested(true)) {
                $c->clock();
                $this->closer->close($run, AssistRun::STOPPED);

                return;
            }
            $c->clock();
            $this->budget($c);
            $run->rounds++;
            $c->activity('thinking', '思考中');

            // 对话里已经带着企业的数据（看过样例行、看过真数据的截图）：这一次要是得换备用型号，
            // 只换到企业的「外部 AI 授权」允许的服务商，不允许的跳过——数据不跟着对话流到没授权的那一家
            $guard = $c->get('data_shared', false)
                ? fn (ModelSpec $spec): bool => $this->ai->dataAllowed($run->company_id, $run->user_id, $spec->provider)
                : null;
            try {
                $out = $this->gateway->chat($run->model_index, $this->payload($c), ToolSpecs::all($this->tools->canShoot()), $sink, $sink, $guard);
            } catch (LlmException $e) {
                $sink->finish();
                $c->clock();
                if ($e->kind === LlmException::ABORTED) {
                    $this->closer->close($run, AssistRun::STOPPED);

                    return;
                }
                Log::warning('page.assistant.model_failed', ['run_id' => $run->id, 'kind' => $e->kind, 'model' => $e->model, 'code' => $e->errorCode, 'http' => $e->httpStatus, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                throw match ($e->kind) {
                    LlmException::CONTENT_FILTER => new RunStop('MODEL_REFUSED', '模型那边把这一次的内容拦下了，没法接着做。换个说法再说一遍试试。'),
                    LlmException::DOWN => new RunStop('MODEL_DOWN', $e->errorCode === 'not_configured' ? '还没有配置可用的模型。' : '模型服务现在都用不了，这一轮先停在这里。过一会儿说一句「继续」我接着做。', $e->errorCode !== 'not_configured'),
                    default => new RunStop('INTERNAL', '发给模型的请求被退回来了，这一轮没做完。说一句「继续」我再试。'),
                };
            }

            $result = $out['result'];
            $run->model_index = $out['index'];
            $run->fallback_in_use = $out['index'] > 0;
            $run->model = $result->model;
            $said = $sink->finish();

            if ($result->finishReason === 'length') {
                // 写到一半被截断：半截的工具参数不能用，这条回复整个不要，让它拆小了重来
                $c->remember(['role' => 'user', 'content' => '（系统提示）你上一次的回复太长，被截断了，没有生效。请拆成小步：先 write_page 写一个能编译的骨架，再用 edit_page 一块一块加内容；每次回复不要太长。']);
                $c->save();

                continue;
            }

            $c->remember($result->message, $result->model);
            $calls = $result->toolCalls();
            if ($calls === []) {
                if ($this->spoke($c, $said)) {
                    return;
                }

                continue;
            }
            $c->put('nudged', 0);
            $c->put('calls', []);
            $c->put('call_total', count($calls));
            $c->save();
            if ($this->execute($c, $calls)) {
                return;
            }
        }
    }

    /**
     * 执行模型这一回要调的工具。回 true = 这一轮到此为止（交付了、被停了、要等人）。
     *
     * @param  list<array{id: string, name: string, arguments: string}>  $calls
     */
    private function execute(RunContext $c, array $calls): bool
    {
        $run = $c->run;
        $done = false;
        $waiting = false;
        foreach ($calls as $call) {
            if ($c->stopRequested()) {
                $c->clock();
                $this->closer->close($run, AssistRun::STOPPED);

                return true;
            }
            $entry = ['id' => $call['id'], 'name' => $call['name'], 'result' => null, 'wait' => null, 'ref' => null, 'step' => null];
            $args = json_decode(trim($call['arguments']) !== '' ? $call['arguments'] : '{}', true);
            if ($done) {
                $entry['result'] = '已经交付了，这次调用没有执行。';
            } elseif ($waiting && ! in_array($call['name'], ['ask_user', 'propose_plan'], true)) {
                // 前面有在等人的：后面的活先不干（人还没回答就往下做，等于白问）。并排的第二个问题照常问
                $entry['result'] = '前面的问题 / 方案还在等用户，这次调用没有执行。等用户回答以后再调。';
            } elseif (! is_array($args)) {
                $entry['result'] = '参数不是合法的 JSON，这次调用没有执行。请重新调用，参数写成一个完整的 JSON 对象。';
            } else {
                $r = $this->tools->run($c, $call['name'], $args);
                $entry = ['result' => $r['result'], 'wait' => $r['wait'], 'ref' => $r['ref'], 'step' => $r['step']] + $entry;
                $done = $r['done'];
                $waiting = $waiting || $r['wait'] !== null;
            }
            $list = (array) $c->get('calls', []);
            $list[] = $entry;
            $c->put('calls', $list);
            $c->clock();
            $c->save();
        }

        if ($done) {
            $this->flush($c);
            $c->clock();
            $this->closer->close($run, AssistRun::DONE);

            return true;
        }
        $status = self::waitingStatus((array) $c->get('calls', []));
        if ($status !== null) {
            // 等人：让出进程。人回答了任务回到排队（Assistant::advance），再被接起来时从 resume() 接着走
            $c->clock();
            $run->status = $status;
            $run->activity = null;
            $run->worker = null;
            $run->save();

            return true;
        }
        $this->flush($c);

        return false;
    }

    /**
     * 还有没有在等人的：有没回答的问题 → 等回答；否则有没确认的方案 → 等确认；都没有 → null。
     *
     * @param  list<array<string, mixed>>  $calls
     */
    public static function waitingStatus(array $calls): ?string
    {
        $waiting = array_filter($calls, fn (array $call): bool => ($call['result'] ?? null) === null);
        if ($waiting === []) {
            return null;
        }
        foreach ($waiting as $call) {
            if (($call['wait'] ?? null) === 'ask') {
                return AssistRun::WAITING_USER;
            }
        }

        return AssistRun::WAITING_PLAN;
    }

    /** 模型只说了话、没调工具：它认为这一轮结束了。回 true = 结束 */
    private function spoke(RunContext $c, string $said): bool
    {
        $run = $c->run;
        $changed = (bool) $c->get('changed', false);
        $built = (int) $c->get('built_version_id', 0);
        if (! $changed) {
            // 没动页面：就是回答了一个问题
            $c->clock();
            $this->closer->close($run, AssistRun::DONE);

            return true;
        }
        if (! $c->get('dirty', false) && $built > 0) {
            // 做完了但没调 done：它说的话就当交付说明
            $c->emit('done', ['summary' => mb_substr(trim($said) !== '' ? trim($said) : '做好了，可以预览。', 0, 1000), 'version_id' => $built]);
            $c->clock();
            $this->closer->close($run, AssistRun::DONE);

            return true;
        }
        if ((int) $c->get('nudged', 0) < 1) {
            $c->put('nudged', 1);
            $c->remember(['role' => 'user', 'content' => '（系统提示）草稿改过了但还没有编译通过，这一轮还没完。请接着调工具（build，有错就改）；确实需要用户拿主意就用 ask_user。']);
            $c->save();

            return false;
        }
        throw new RunStop('UNFINISHED', '这一轮改到一半停下了，草稿还没有编译通过。说一句「继续」我接着做。');
    }

    /** 到上限了就停 */
    private function budget(RunContext $c): void
    {
        $run = $c->run;
        $tail = (int) $c->get('built_version_id', 0) > 0
            ? '已经做出来的版本可以先预览；说一句「继续」我接着做。'
            : '说一句「继续」我接着做，或者把要求说得再具体一些。';
        if ($run->rounds >= (int) config('assistant.max_rounds')) {
            throw new RunStop('BUDGET_ROUNDS', "这一轮已经来回了 {$run->rounds} 次，我先停一下。{$tail}");
        }
        if ($run->work_ms >= (int) config('assistant.max_work_seconds') * 1000) {
            throw new RunStop('BUDGET_TIME', '这一轮已经做了 '.intdiv($run->work_ms, 60000)." 分钟，我先停一下。{$tail}");
        }
        if ($run->input_tokens >= (int) config('assistant.max_input_tokens') || $run->output_tokens >= (int) config('assistant.max_output_tokens')) {
            throw new RunStop('BUDGET_TOKENS', "这一轮用的模型额度到上限了，我先停一下。{$tail}");
        }
        // 套餐的单次 AI 任务上限（ai_run_max_points，契约 §3 CAP）：这一轮累计的点数到了就停
        $cap = $this->billing->runCap((int) $run->company_id);
        if ($cap !== null && (float) $run->points >= $cap) {
            throw new RunStop('BUDGET_POINTS', '这一轮已经用了 '.round((float) $run->points, 1)." 点，到了套餐的单次上限（{$cap} 点），我先停一下。{$tail}");
        }
    }

    /**
     * 任务被（重新）接起来：把上一回工具调用的结果交给模型。
     * 正常情况是「人回答完了」；也可能是上一个进程干到一半没了——没执行到的那几个工具告诉模型「没执行」。
     */
    private function resume(RunContext $c): void
    {
        $messages = $c->messages();
        $last = $messages === [] ? null : $messages[count($messages) - 1];
        $asked = is_array($last) && ($last['role'] ?? '') === 'assistant' && is_array($last['tool_calls'] ?? null) ? $last['tool_calls'] : [];
        if ($asked === []) {
            $c->put('calls', []);
            $c->put('call_total', 0);

            return;
        }
        $calls = (array) $c->get('calls', []);
        $have = array_column($calls, null, 'id');
        $list = [];
        foreach ($asked as $call) {
            $id = (string) ($call['id'] ?? '');
            $entry = $have[$id] ?? ['id' => $id, 'name' => (string) ($call['function']['name'] ?? ''), 'result' => null, 'wait' => null, 'ref' => null, 'step' => null];
            if (($entry['result'] ?? null) === null) {
                $entry['result'] = ($entry['wait'] ?? null) !== null
                    ? '（没有等到用户的回答。）'
                    : '后台进程中断过，这一步没有执行。需要的话重新调用。';
            }
            $list[] = $entry;
        }
        $c->put('calls', $list);
        $this->flush($c);
    }

    /** 把这一回工具的结果写进对话（一个调用一条 role=tool，按调用的顺序），后面跟上截图 */
    private function flush(RunContext $c): void
    {
        foreach ((array) $c->get('calls', []) as $call) {
            $c->remember(['role' => 'tool', 'tool_call_id' => (string) $call['id'], 'content' => (string) ($call['result'] ?? '')]);
        }
        foreach ((array) $c->get('after', []) as $message) {
            if (is_array($message)) {
                $c->remember($message);
            }
        }
        $c->put('calls', []);
        $c->put('call_total', 0);
        $c->put('after', []);
        $c->save();
    }

    /**
     * 发给模型的整段对话：系统提示 + 这一轮存下来的消息。截图存的是号，这里才把图读进来。
     *
     * @return list<array<string, mixed>>
     */
    private function payload(RunContext $c): array
    {
        $messages = [['role' => 'system', 'content' => $this->prompt->system()]];
        foreach ($c->messages() as $m) {
            if (is_array($m['content'] ?? null)) {
                $parts = [];
                foreach ($m['content'] as $part) {
                    if (is_array($part) && ($part['type'] ?? '') === 'shot') {
                        $shot = AssistShot::query()->where('page_id', $c->page->id)->find((int) ($part['shot_id'] ?? 0));
                        $png = $shot !== null ? @file_get_contents(ShotTaker::path($shot)) : false;
                        $parts[] = is_string($png) && $png !== ''
                            ? ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,'.base64_encode($png)]]
                            : ['type' => 'text', 'text' => '（这张图已经不在了）'];
                    } else {
                        $parts[] = $part;
                    }
                }
                $m['content'] = $parts;
            }
            $messages[] = $m;
        }

        return $messages;
    }
}
