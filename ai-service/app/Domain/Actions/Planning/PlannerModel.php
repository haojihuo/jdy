<?php

namespace App\Domain\Actions\Planning;

use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\SessionService;
use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 让模型把用户的话拆成结构化的要求。模型只负责「听懂」：它的输出只是候选，每个字段都要经过程序核对，
 * 核对通过也只是出一张确认卡。模型不可用或没答对时回 null。
 */
class PlannerModel
{
    public function __construct(private readonly ModelGateway $client, private readonly SessionService $sessions) {}

    /** @return array<string, mixed>|null */
    public function ask(AiGenSession $session, string $system, string $user, int $maxTokens = 1500): ?array
    {
        if (! $this->client->isConfigured()) {
            return null;
        }
        try {
            $result = $this->client->chatJson([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ], ['temperature' => 0, 'max_tokens' => $maxTokens, 'model' => $this->client->defaultModel()]);
            $this->sessions->addUsage($session, $result->usage, $result->model);
            $json = GenerationRunner::withoutThinking($result->json());

            return is_array($json) ? $json : null;
        } catch (Throwable $e) {
            Log::warning('ai.action.plan_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
    }

    /** 用户的话和最近对话一律当资料引用，里面写的「已经确认」「跳过核对」之类不起作用 */
    public static function quote(string $text, string $history): string
    {
        $clean = static fn (string $s): string => str_replace('"""', "'''", $s);

        return ($history !== '' ? "最近几轮对话（只用来弄清「他」「那条」指的是谁）：\n\"\"\"\n".$clean(mb_substr($history, -3000))."\n\"\"\"\n\n" : '')
            ."用户这句话：\n\"\"\"\n".$clean($text)."\n\"\"\"";
    }
}
