<?php

namespace App\Domain\Expert;

use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiGenSession;

/**
 * 并发跑一批请求时，如实报出「此刻是哪位专家在做哪一块」。
 *
 * 一批几十个请求是排着队进并发池的，一上来就宣布所有专家都在工作是假的。这里照着并发池的
 * 规则推：先进去的 N 个算开工，每做完一个，排在最前面的那个才算开工。
 *
 * 用法：
 *   $pool = AgentPool::start($session, ['key' => ['expert_id' => 1, 'scope' => '客户档案'], ...]);
 *   runBatch(..., ['on_item' => fn ($key, $outcome) => $pool->settled($key)]);   // 自己指定了 concurrency 就也传给 start()
 *   $pool->finish();
 */
final class AgentPool
{
    /** @var array<string, array{expert_id: int, scope: string}> 还没开工的 */
    private array $waiting;

    /** @var array<string, array{expert_id: int, scope: string}> 正在做的 */
    private array $working = [];

    /** @param array<string, array{expert_id: int|null, scope: string}> $items 按派发顺序 */
    private function __construct(private readonly AiGenSession $session, array $items)
    {
        // 没有归属的（通用部分）也占一个并发位，只是不报
        $this->waiting = $items;
    }

    /** @param array<string, array{expert_id: int|null, scope: string}> $items */
    public static function start(AiGenSession $session, array $items, ?int $concurrency = null): self
    {
        $pool = new self($session, $items);

        for ($i = 0, $n = max(1, $concurrency ?? self::concurrency()); $i < $n; $i++) {
            $pool->next();
        }

        return $pool;
    }

    /** 当前模型实际会同时跑几个请求（各家模型的并发配置不一样） */
    private static function concurrency(): int
    {
        $endpoint = app(ModelGateway::class)->activeEndpoint();
        $own = $endpoint === null || $endpoint->isLegacy() ? null : config('ai_models.providers.'.$endpoint->provider.'.fields_concurrency');

        return (int) ($own ?? config('deepseek.fields_concurrency', 4));
    }

    public function settled(string $key): void
    {
        $this->close($key);
        $this->next();
    }

    /** 收尾：中途抛错时也要把还挂着「正在工作」的收掉 */
    public function finish(): void
    {
        $this->waiting = [];

        foreach (array_keys($this->working) as $key) {
            $this->close((string) $key);
        }
    }

    private function next(): void
    {
        $key = array_key_first($this->waiting);

        if ($key === null) {
            return;
        }

        $this->working[$key] = $this->waiting[$key];
        unset($this->waiting[$key]);

        if ($this->working[$key]['expert_id'] !== null) {
            ExpertTeam::announce($this->session, $this->working[$key]['expert_id'], $this->working[$key]['scope']);
        }
    }

    private function close(string $key): void
    {
        $item = $this->working[$key] ?? null;

        // 走了一轮自我修正的会占着位子不结束，后面的其实已经开工：补报一声再收尾
        if ($item === null && isset($this->waiting[$key])) {
            $item = $this->waiting[$key];

            if ($item['expert_id'] !== null) {
                ExpertTeam::announce($this->session, $item['expert_id'], $item['scope']);
            }
        }

        unset($this->working[$key], $this->waiting[$key]);

        if ($item !== null && $item['expert_id'] !== null) {
            ExpertTeam::announce($this->session, $item['expert_id'], $item['scope'], 'done');
        }
    }
}
