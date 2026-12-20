<?php

namespace App\Llm;

use InvalidArgumentException;

/** 读 config/models.php：有哪些型号、按什么顺序用。 */
final class ModelRegistry
{
    /** @param  array<string, mixed>|null  $override  不给就每次现读 config/models.php（长活的后台进程、测试里改了设置马上生效） */
    public function __construct(private readonly ?array $override = null) {}

    /** @return array<string, mixed> */
    private function cfg(): array
    {
        return $this->override ?? (array) config('models');
    }

    public function has(string $model): bool
    {
        return isset($this->cfg()['models'][$model]);
    }

    public function spec(string $model): ModelSpec
    {
        $cfg = $this->cfg();
        $m = $cfg['models'][$model] ?? null;
        if (! is_array($m)) {
            throw new InvalidArgumentException("未知型号：{$model}（config/models.php 里没有）");
        }
        $p = $cfg['providers'][$m['provider']] ?? null;
        if (! is_array($p)) {
            throw new InvalidArgumentException("未知厂商：{$m['provider']}");
        }

        return new ModelSpec(
            $model,
            (string) $m['provider'],
            (string) ($p['label'] ?? $m['provider']),
            (string) ($p['style'] ?? ''),
            (string) $p['base_url'],
            (string) ($p['key'] ?? ''),
            (string) ($m['effort'] ?? 'high'),
            (int) ($m['max_tokens'] ?? 32768),
            (bool) ($m['vision'] ?? false),
        );
    }

    /**
     * 能用的型号，按先后：chain 里写了、声明过、配了密钥的。
     *
     * @return list<ModelSpec>
     */
    public function chain(): array
    {
        $out = [];
        foreach ((array) ($this->cfg()['chain'] ?? []) as $id) {
            if (! $this->has((string) $id)) {
                continue;
            }
            $spec = $this->spec((string) $id);
            if ($spec->key !== '') {
                $out[] = $spec;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function http(): array
    {
        return (array) ($this->cfg()['http'] ?? []);
    }

    /** @return array<string, mixed> */
    public function retry(): array
    {
        return (array) ($this->cfg()['retry'] ?? []);
    }

    /** 手动钉住的型号在 chain 里的位置；没钉 / 钉的型号不可用时 null */
    public function pinnedIndex(): ?int
    {
        $pin = trim((string) ($this->cfg()['pin'] ?? ''));
        if ($pin === '') {
            return null;
        }
        foreach ($this->chain() as $i => $spec) {
            if ($spec->id === $pin) {
                return $i;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function breaker(): array
    {
        return (array) ($this->cfg()['breaker'] ?? []);
    }
}
