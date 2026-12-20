<?php

namespace App\Domain\Expert;

use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelScope;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiExpert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * 判断一句需求归哪位专家主导、要哪几位配合。一次调用判完，不按专家逐个问。
 *
 * 失败一律降级成「没匹配到」而不是抛错：路由只决定生成得专不专业，决定不了
 * 能不能生成。模型抽风、Key 没配、候选为空，都应该安静地退回通用流程，而不是
 * 让用户连个通用系统都拿不到。
 */
class ExpertRouter
{
    /**
     * 低于这个分就不用专家。
     *
     * 定在 0.6 而不是更低：选错专家产出的是一套「形似而神不似」的系统，用户
     * 得逐个模块看才发现不对；退回通用只是浅一点，一眼就能看出来该补什么。
     * 错得明显比错得隐蔽好。
     */
    public const CONFIDENCE_FLOOR = 0.6;

    public function __construct(
        private readonly ModelGateway $client,
        private readonly RoutePrompt $prompt,
        private readonly ExpertService $experts,
    ) {}

    /**
     * @return array{
     *     expert_code: string|null,
     *     expert_id: int|null,
     *     expert_name: string|null,
     *     confidence: float,
     *     reason: string,
     *     system_type: string|null,
     *     members: array<int, array{expert_id: int, code: string, name: string, confidence: float, scope: string, reason: string}>,
     *     uncovered: array<int, string>
     * }
     */
    public function route(int $companyId, string $requirement): array
    {
        $requirement = trim($requirement);
        $candidates = $this->experts->visible($companyId, true);

        if ($requirement === '' || $candidates->isEmpty() || ! $this->client->isConfigured()) {
            return $this->miss('没有可用的专家，按通用流程生成。');
        }

        try {
            $result = $this->ask([
                ['role' => 'system', 'content' => $this->prompt->system()],
                ['role' => 'user', 'content' => $this->prompt->user($requirement, $this->describe($candidates->all()))],
            ]);
        } catch (DeepSeekException $e) {
            Log::warning('ai.expert.route_failed', ['error' => $e->getMessage()]);

            return $this->miss('意图识别未能完成，按通用流程生成。');
        }

        $systemType = $this->text($result['system_type'] ?? null) ?: null;
        $reason = $this->text($result['reason'] ?? null) ?: '未说明判断依据。';
        $confidence = $this->confidence($result['confidence'] ?? null);
        $code = $this->text($result['expert_code'] ?? null);

        // 模型偶尔会编一个不存在的 code，或把专家名字填进来。对不上就当没匹配
        $expert = $code === '' ? null : $candidates->firstWhere('code', $code);
        $members = $this->members($result['members'] ?? null, $candidates);

        // 复测 F6：需求里有这位专家明确不管的行业词（食品厂 ≠ 刀具质量），不让它主导、也不让它配合；退回最近似的另一位或通用
        if ($expert !== null && self::excluded((string) $expert->code, $requirement) !== null) {
            Log::info('ai.expert.route_excluded', ['code' => $expert->code, 'term' => self::excluded((string) $expert->code, $requirement)]);
            $reason = '「'.$expert->name.'」不管这个行业（需求里提到「'.self::excluded((string) $expert->code, $requirement).'」），没有硬套。';
            $expert = null;
            $confidence = 0.0;
        }
        $members = array_values(array_filter($members, static fn (array $m): bool => self::excluded($m['code'], $requirement) === null));
        $uncovered = $this->uncovered($result['uncovered'] ?? null);

        // 主专家没立住、子专家却很明确（模型把主次写反了）：让最有把握的那位来主导，
        // 总比明明有合适的专家却退回通用强
        if (($expert === null || $confidence < self::CONFIDENCE_FLOOR) && $members !== []) {
            usort($members, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);
            $lead = array_shift($members);
            $expert = $candidates->firstWhere('id', $lead['expert_id']);
            $confidence = $lead['confidence'];
            $reason = $lead['reason'] !== '' ? $lead['reason'] : $reason;
        }

        if ($expert === null || $confidence < self::CONFIDENCE_FLOOR) {
            return [
                'expert_code' => null,
                'expert_id' => null,
                'expert_name' => null,
                'confidence' => $confidence,
                'reason' => $reason,
                'system_type' => $systemType,
                'members' => [],
                'uncovered' => $uncovered,
            ];
        }

        return [
            'expert_code' => $expert->code,
            'expert_id' => $expert->id,
            'expert_name' => $expert->name,
            'confidence' => $confidence,
            'reason' => $reason,
            'system_type' => $systemType,
            'members' => array_slice(array_values(array_filter(
                $members,
                static fn (array $m): bool => $m['expert_id'] !== $expert->id,
            )), 0, ExpertTeam::MAX_MEMBERS),
            'uncovered' => $uncovered,
        ];
    }

    /** 需求里命中了这位专家的硬排除词：返回那个词，没有返回 null（config ai_generation.expert_exclude） */
    public static function excluded(string $code, string $text): ?string
    {
        foreach ((array) config('ai_generation.expert_exclude.'.$code, []) as $term) {
            if (is_string($term) && $term !== '' && mb_stripos($text, $term) !== false) {
                return $term;
            }
        }

        return null;
    }

    /**
     * 对话里又提到新东西时，要不要再请一位专家。
     *
     * 候选由调用方先按关键词筛过，这里只做最后的确认 —— 「安全库存」撞上了安全专家的
     * 「安全」，这种误会靠关键词分不清。判断不了一律当作不用请。
     *
     * @param  Collection<int, AiExpert>  $candidates
     * @param  array<int, string>  $currentNames
     * @return array<int, array{expert_id: int, code: string, name: string, confidence: float, scope: string, reason: string}>
     */
    public function expand(string $requirement, string $text, Collection $candidates, array $currentNames): array
    {
        if ($candidates->isEmpty() || trim($text) === '' || ! $this->client->isConfigured()) {
            return [];
        }

        try {
            $result = $this->ask([
                ['role' => 'system', 'content' => $this->prompt->expandSystem()],
                ['role' => 'user', 'content' => $this->prompt->expandUser(
                    mb_substr(trim($requirement), 0, 1000),
                    mb_substr(trim($text), 0, 2000),
                    $currentNames,
                    $this->describe($candidates->all()),
                )],
            ]);
        } catch (DeepSeekException $e) {
            Log::warning('ai.expert.expand_failed', ['error' => $e->getMessage()]);

            return [];
        }

        return array_values(array_filter($this->members($result['members'] ?? null, $candidates),
            static fn (array $m): bool => self::excluded($m['code'], $requirement.' '.$text) === null));
    }

    /**
     * 匹配专家只是内部判断，用户开了深度思考也不跟着开：省得他多等、多花点数。
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array<string, mixed>
     *
     * @throws DeepSeekException
     */
    private function ask(array $messages): array
    {
        return ModelScope::withoutDeepThink(fn (): array => $this->client->chatJson($messages, $this->prompt->options())->json());
    }

    /**
     * 子专家名单：只认候选里有的、把握够的，同一位只留一次。
     *
     * @param  Collection<int, AiExpert>  $candidates
     * @return array<int, array{expert_id: int, code: string, name: string, confidence: float, scope: string, reason: string}>
     */
    private function members(mixed $raw, Collection $candidates): array
    {
        $members = [];

        foreach (is_array($raw) ? $raw : [] as $item) {
            $code = is_array($item) ? $this->text($item['expert_code'] ?? $item['code'] ?? null) : '';
            $expert = $code === '' ? null : $candidates->firstWhere('code', $code);
            $confidence = is_array($item) ? $this->confidence($item['confidence'] ?? null) : 0.0;

            if ($expert === null || $confidence < self::CONFIDENCE_FLOOR || isset($members[$expert->id])) {
                continue;
            }

            $members[$expert->id] = [
                'expert_id' => (int) $expert->id,
                'code' => (string) $expert->code,
                'name' => (string) $expert->name,
                'confidence' => $confidence,
                'scope' => mb_substr($this->text($item['scope'] ?? null), 0, 30),
                'reason' => mb_substr($this->text($item['reason'] ?? null), 0, 200),
            ];
        }

        return array_values($members);
    }

    /** @return array<int, string> 客户点了名、但没有专家管的领域 */
    private function uncovered(mixed $raw): array
    {
        $items = array_map(fn ($v): string => mb_substr($this->text($v), 0, 30), is_array($raw) ? $raw : []);

        return array_slice(array_values(array_unique(array_filter($items))), 0, 5);
    }

    /**
     * 候选清单只给路由线索，不给知识包。
     *
     * 十几位专家的知识包加起来几十万字，全塞进去既超上下文又没用 —— 选谁靠的是
     * 「这句话像不像它管的事」，不是「它内部有多少张表单」。
     *
     * @param  array<int, AiExpert>  $experts
     * @return array<int, array<string, mixed>>
     */
    private function describe(array $experts): array
    {
        return array_map(static function (AiExpert $expert): array {
            $hints = is_array($expert->routing_hints_json) ? $expert->routing_hints_json : [];

            return array_filter([
                'code' => $expert->code,
                'name' => $expert->name,
                'description' => $expert->description,
                'domain' => $expert->domain,
                'keywords' => $hints['keywords'] ?? [],
                'scenarios' => $hints['scenarios'] ?? [],
                'not_for' => $hints['not_for'] ?? [],
                'system_types' => $hints['system_types'] ?? [],
            ], static fn ($v): bool => $v !== null && $v !== [] && $v !== '');
        }, $experts);
    }

    /** @return array{expert_code: null, expert_id: null, expert_name: null, confidence: float, reason: string, system_type: null, members: array{}, uncovered: array{}} */
    private function miss(string $reason): array
    {
        return [
            'expert_code' => null,
            'expert_id' => null,
            'expert_name' => null,
            'confidence' => 0.0,
            'reason' => $reason,
            'system_type' => null,
            'members' => [],
            'uncovered' => [],
        ];
    }

    private function confidence(mixed $raw): float
    {
        if (! is_numeric($raw)) {
            return 0.0;
        }

        // 模型有时给 85 而不是 0.85
        $value = (float) $raw;

        if ($value > 1.0) {
            $value /= 100;
        }

        return round(max(0.0, min(1.0, $value)), 2);
    }

    private function text(mixed $raw): string
    {
        return is_string($raw) ? trim($raw) : '';
    }
}
