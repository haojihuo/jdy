<?php

namespace App\Console\Commands;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Llm\LlmException;
use App\Llm\LlmGateway;
use Illuminate\Console\Command;
use Throwable;

/**
 * hs:models-smoke —— 给每个已配置的模型发一条极小请求，打印状态表（永不打印密钥）。
 *   --model=xxx 只测一个；--stage=plan 测某阶段的候选顺序；--purpose=research 用研究那把钥匙。
 */
class ModelsSmokeCommand extends Command
{
    protected $signature = 'hs:models-smoke {--model=* : 只测这些模型（可重复）} {--stage=} {--purpose=pipeline} {--thinking} {--vision}';

    protected $description = '模型连通性冒烟：逐个模型发一条极小请求并汇总状态';

    public function handle(LlmGateway $gateway): int
    {
        $registry = $gateway->registry();
        $models = [];
        if ($this->option('model')) {
            $models = array_values(array_unique(array_map('strval', (array) $this->option('model'))));
        } elseif ($this->option('stage')) {
            $models = $registry->candidates((string) $this->option('stage'), 'primary');
            $this->line('阶段 '.$this->option('stage').' 候选顺序：'.implode(' -> ', $models));
        } else {
            $models = array_values(array_filter($registry->models(), fn (string $m) => $registry->providerConfigured($registry->spec($m)->provider)));
        }

        $rows = [];
        $failed = 0;
        foreach ($models as $m) {
            $spec = $registry->spec($m);
            $req = $this->option('vision') && $spec->vision
                ? ChatRequest::of([ChatMessage::userWithImages('这张图里主要颜色是什么？只答颜色。', [self::TINY_PNG])])
                : ChatRequest::prompt('只输出数字：1+1等于几？');
            // glm-5.3 / kimi-k2.7-code 这类默认思考的模型，64 个 token 会被思考吃光导致 content 为空，所以统一给 1024
            $req = $req->with(['maxTokens' => 1024, 'thinking' => (bool) $this->option('thinking'), 'effort' => $this->option('thinking') ? 'low' : null]);
            try {
                $resp = $gateway->chatWith($m, $req, ['purpose' => (string) $this->option('purpose'), 'stage' => 'smoke']);
                $answer = trim(str_replace("\n", ' ', $resp->content));
                if ($answer === '') {
                    $answer = '[空回答 finish='.$resp->finishReason.' reasoning_tokens='.($resp->usage['reasoning_tokens'] ?? 0).']';
                }
                $rows[] = [$m, $spec->provider, 'OK', $resp->durationMs.'ms', $resp->usage['prompt_tokens'].'/'.$resp->usage['completion_tokens'], mb_substr($answer, 0, 40)];
            } catch (LlmException $e) {
                $failed++;
                $rows[] = [$m, $spec->provider, 'FAIL '.($e->httpStatus ?? ''), '-', '-', mb_substr($e->getMessage(), 0, 60)];
            } catch (Throwable $e) {
                $failed++;
                $rows[] = [$m, $spec->provider, 'ERR', '-', '-', mb_substr($e->getMessage(), 0, 60)];
            }
        }
        $this->table(['model', 'provider', 'status', 'time', 'tokens in/out', 'answer / error'], $rows);
        $this->line(sprintf('%d 个模型，%d 个失败', count($rows), $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** 1x1 红色 PNG */
    private const TINY_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';
}
