<?php

namespace Jdy2\TenantKit\Adapters;

/**
 * 适配器登记：按「类型」取、按安装阶段排队、按补偿记录的 adapter 字段分派 undo。
 * installer（MI）按开关决定装哪些：MARKET_OBJECTS_BATCH2_ENABLED 关时 withoutBatch2()。
 */
final class AdapterRegistry
{
    /** @var array<string, Adapter> */
    private array $byType = [];

    /** @param list<Adapter> $adapters */
    public function __construct(array $adapters = [])
    {
        foreach ($adapters as $a) {
            $this->add($a);
        }
    }

    public function add(Adapter $a): self
    {
        $this->byType[$a->type()] = $a;

        return $this;
    }

    public function get(string $type): ?Adapter
    {
        return $this->byType[$type] ?? null;
    }

    /** @return list<Adapter> */
    public function all(): array
    {
        return array_values($this->byType);
    }

    /** @return list<Adapter> pre / post / final，同阶段按登记顺序 */
    public function phase(string $phase): array
    {
        return array_values(array_filter($this->byType, static fn (Adapter $a) => $a->phase() === $phase));
    }

    public function withoutBatch2(): self
    {
        return new self(array_values(array_filter($this->byType, static fn (Adapter $a) => $a->batch() < 2)));
    }

    /** 撤一条适配器补偿记录（卸载 / 回滚 / 残留清理逐条重试都用） */
    public function undo(array $entry): ?string
    {
        $a = $this->byType[(string) ($entry['adapter'] ?? '')] ?? null;
        if ($a === null) {
            throw new \RuntimeException('没有登记适配器 '.($entry['adapter'] ?? '?').'，补偿记录撤不了');
        }

        return $a->undo($entry);
    }
}
