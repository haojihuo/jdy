<?php

namespace App\Domain\Expert;

use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 把一篇投喂的资料编译成知识包片段，再把这个专家名下所有片段合并成新一版知识包。
 *
 * 分段是必须的：一份安全生产规范十几万字，一次喂给模型不是超上下文就是被
 * max_tokens 截断，而截断的 JSON 一个字都用不了。分段之后每段独立成败，一段
 * 失败不影响其余 —— 少提炼出几个模块比整篇白编译好。
 *
 * 分段并发，段与段之间没有依赖。段间重复由 PackMerger 收敛。
 */
class KnowledgeCompiler
{
    /**
     * 每段的字符上限。
     *
     * 按字符而不是 token 切：中文一字约一 token，6000 字对应约 6k token，加上
     * 系统提示词（约 2k）和 8k 的输出预算，离 64k 上下文还有很大余量。算准 token
     * 需要引 tokenizer，为这点精度不值得。
     */
    private const CHUNK_CHARS = 6000;

    /** 一篇资料最多切多少段。再多说明喂错了东西（比如整本书），截断并如实告知 */
    private const MAX_CHUNKS = 40;

    public function __construct(
        private readonly ModelGateway $client,
        private readonly ExtractKnowledgePrompt $prompt,
        private readonly PackMerger $merger,
        private readonly ExpertService $experts,
    ) {}

    /**
     * 编译一篇资料，成功后顺带发一版新的知识包。
     *
     * 状态机是给前端轮询看的：pending → compiling → ready / failed。失败把原因
     * 写进 compile_error 而不是只丢进日志 —— 用户得知道是没喂够内容还是模型抽不出
     * 结构，才知道下一步该改什么。
     */
    public function compile(AiExpertKnowledge $knowledge): void
    {
        $text = trim((string) $knowledge->raw_text);

        if ($text === '') {
            $knowledge->update([
                'status' => AiExpertKnowledge::STATUS_FAILED,
                'compile_error' => '知识正文为空，没有可提炼的内容。',
            ]);

            return;
        }

        $knowledge->update([
            'status' => AiExpertKnowledge::STATUS_COMPILING,
            'compile_error' => null,
        ]);

        try {
            $outcome = $this->extract((string) $knowledge->title, $text);
        } catch (RuntimeException $e) {
            $knowledge->update([
                'status' => AiExpertKnowledge::STATUS_FAILED,
                'compile_error' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            return;
        }

        $compiled = $this->merger->merge($outcome['fragments']);

        // 一段都没抽出东西，就不该标成 ready：它会让「重新编译」按钮消失，
        // 用户以为喂进去了，实际上知识包里什么都没多
        if ($compiled['modules'] === [] && $compiled['questions'] === []) {
            $knowledge->update([
                'status' => AiExpertKnowledge::STATUS_FAILED,
                'compiled_json' => $compiled,
                'token_usage' => $outcome['usage']->toArray(),
                'compile_error' => $outcome['errors'] === []
                    ? '没能从这份资料里提炼出模块或表单，请确认内容是行业规范、管理制度或表单清单一类的材料。'
                    : '分段提炼全部失败：'.implode('；', array_slice($outcome['errors'], 0, 3)),
            ]);

            return;
        }

        $knowledge->update([
            'status' => AiExpertKnowledge::STATUS_READY,
            'compiled_json' => $compiled,
            'token_usage' => $outcome['usage']->toArray(),
            // 部分段失败但总体有产出：标 ready 但把失败如实留着，
            // 用户可以决定要不要重编一次
            'compile_error' => $outcome['errors'] === []
                ? null
                : '部分分段提炼失败（共 '.count($outcome['errors']).' 段），已用成功的部分生成知识包。',
        ]);

        $this->rebuildPack($knowledge->expert ?? AiExpert::query()->findOrFail($knowledge->expert_id));
    }

    /**
     * 用这个专家名下所有编译成功的资料，重新合出一版知识包。
     *
     * 每次都整体重合而不是增量追加：删掉一篇资料之后，它带进来的模块必须跟着
     * 消失，增量做不到这件事。
     */
    public function rebuildPack(AiExpert $expert, ?int $userId = null): void
    {
        $fragments = AiExpertKnowledge::query()
            ->where('expert_id', $expert->id)
            ->where('status', AiExpertKnowledge::STATUS_READY)
            ->orderBy('id')
            ->pluck('compiled_json')
            ->all();

        // 手写的内置知识包不该被「名下没有资料」清空：一篇都没有就什么都不做
        if ($fragments === []) {
            return;
        }

        $this->experts->publishPack(
            $expert,
            $this->merger->merge(array_map(
                static fn ($f): ?array => is_array($f) ? $f : (is_string($f) ? json_decode($f, true) : null),
                $fragments,
            )),
            $userId,
        );
    }

    /**
     * @return array{fragments: array<int, array<string, mixed>>, usage: TokenUsage, errors: array<int, string>}
     *
     * @throws RuntimeException 整篇都没能开始（Key 没配、全部请求失败）
     */
    private function extract(string $title, string $text): array
    {
        if (! $this->client->isConfigured()) {
            throw new RuntimeException('DeepSeek API Key 未配置，无法编译知识。');
        }

        $chunks = $this->chunk($text);
        $total = count($chunks);
        $requests = [];

        foreach ($chunks as $i => $chunk) {
            $requests['c'.$i] = [
                'messages' => [
                    ['role' => 'system', 'content' => $this->prompt->system()],
                    ['role' => 'user', 'content' => $this->prompt->user($title, $chunk, $i + 1, $total)],
                ],
                'options' => $this->prompt->options(),
            ];
        }

        $responses = $this->client->chatJsonConcurrent($requests);

        $fragments = [];
        $errors = [];
        $usage = TokenUsage::zero();

        foreach ($responses as $key => $response) {
            if ($response instanceof DeepSeekException) {
                $errors[] = "第 {$key} 段：".$response->getMessage();

                continue;
            }

            $usage = $usage->plus($response->usage);

            // 被截断的 JSON 一定残缺，解析不出来就当这一段没抽到
            if ($response->wasTruncated()) {
                $errors[] = "第 {$key} 段：输出超长被截断。";

                continue;
            }

            try {
                $fragments[] = $response->json();
            } catch (DeepSeekException $e) {
                $errors[] = "第 {$key} 段：".$e->getMessage();
            }
        }

        if ($errors !== []) {
            Log::warning('ai.knowledge.extract_partial_failure', [
                'title' => $title,
                'chunks' => $total,
                'failed' => count($errors),
            ]);
        }

        return ['fragments' => $fragments, 'usage' => $usage, 'errors' => $errors];
    }

    /**
     * 按段落边界切块。
     *
     * 不在句子中间硬切：条文被切成两半，模型两边都读不懂，白花一次调用。先按空行
     * 分段，段落自身超长时再按句号切，最后才退到硬切。
     *
     * @return array<int, string>
     */
    private function chunk(string $text): array
    {
        $text = (string) preg_replace("/\r\n?/", "\n", $text);

        if (mb_strlen($text) <= self::CHUNK_CHARS) {
            return [$text];
        }

        $chunks = [];
        $current = '';

        foreach ($this->paragraphs($text) as $piece) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($piece) > self::CHUNK_CHARS) {
                $chunks[] = $current;
                $current = '';

                if (count($chunks) >= self::MAX_CHUNKS) {
                    return $chunks;
                }
            }

            $current .= ($current === '' ? '' : "\n\n").$piece;
        }

        if (trim($current) !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * 拆成不超过 CHUNK_CHARS 的片段序列。
     *
     * @return array<int, string>
     */
    private function paragraphs(string $text): array
    {
        $pieces = [];

        foreach (preg_split("/\n{2,}/", $text) ?: [] as $paragraph) {
            $paragraph = trim((string) $paragraph);

            if ($paragraph === '') {
                continue;
            }

            if (mb_strlen($paragraph) <= self::CHUNK_CHARS) {
                $pieces[] = $paragraph;

                continue;
            }

            array_push($pieces, ...$this->splitLongParagraph($paragraph));
        }

        return $pieces;
    }

    /** @return array<int, string> */
    private function splitLongParagraph(string $paragraph): array
    {
        // 中文句末标点后面切，切不开（比如一整张没有标点的表格）才按长度硬切
        $sentences = preg_split('/(?<=[。；！？\n])/u', $paragraph) ?: [];
        $pieces = [];
        $current = '';

        foreach ($sentences as $sentence) {
            if ($sentence === '') {
                continue;
            }

            if (mb_strlen($sentence) > self::CHUNK_CHARS) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }

                array_push($pieces, ...$this->hardSplit($sentence));

                continue;
            }

            if (mb_strlen($current) + mb_strlen($sentence) > self::CHUNK_CHARS) {
                $pieces[] = $current;
                $current = '';
            }

            $current .= $sentence;
        }

        if (trim($current) !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /** @return array<int, string> */
    private function hardSplit(string $text): array
    {
        $pieces = [];
        $length = mb_strlen($text);

        for ($offset = 0; $offset < $length; $offset += self::CHUNK_CHARS) {
            $pieces[] = mb_substr($text, $offset, self::CHUNK_CHARS);
        }

        return $pieces;
    }
}
