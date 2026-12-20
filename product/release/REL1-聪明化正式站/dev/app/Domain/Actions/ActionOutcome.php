<?php

namespace App\Domain\Actions;

/**
 * 执行结果。items 是逐条的成败，部分失败时要能说清哪几条没做成、为什么。
 */
final class ActionOutcome
{
    /** @var list<array{title: string, ok: bool, message: string}> */
    private array $items = [];

    /** @var array<string, mixed> */
    private array $extra = [];

    private function __construct(private ?bool $ok, private string $message) {}

    public static function done(string $message, array $extra = []): self
    {
        $o = new self(true, $message);
        $o->extra = $extra;

        return $o;
    }

    public static function batch(): self
    {
        return new self(null, '');
    }

    public function add(string $title, bool $ok, string $message = ''): self
    {
        $this->items[] = ['title' => $title, 'ok' => $ok, 'message' => $message];

        return $this;
    }

    public function ok(): bool
    {
        return $this->ok ?? ($this->items !== [] && $this->failed() === 0);
    }

    public function succeeded(): int
    {
        return count(array_filter($this->items, static fn (array $i): bool => $i['ok']));
    }

    public function failed(): int
    {
        return count($this->items) - $this->succeeded();
    }

    /** @return array<string, mixed> */
    public function toArray(string $verb = '处理'): array
    {
        $message = $this->message;
        if ($this->ok === null) {
            $ok = $this->succeeded();
            $bad = array_values(array_filter($this->items, static fn (array $i): bool => ! $i['ok']));
            $message = $bad === []
                ? "已{$verb} {$ok} 条。"
                : ($ok > 0 ? "{$verb}了 {$ok} 条，有 ".count($bad).' 条没做成：' : '没有做成：')
                    .implode('；', array_map(static fn (array $i): string => '「'.$i['title'].'」'.\App\Support\Text::rtrim($i['message'], '。'), array_slice($bad, 0, 5)))
                    .(count($bad) > 5 ? '；其余见明细' : '').'。';
        }

        return ['message' => $message, 'success' => $this->ok === null ? $this->succeeded() : null, 'failed' => $this->ok === null ? $this->failed() : null, 'items' => $this->items] + $this->extra;
    }
}
