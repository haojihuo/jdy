<?php

namespace App\Domain\Composer;

use App\Infrastructure\DeepSeek\ChatResult;

/** 一批并发请求的 MentionPrompt：逐条处理，没提到人的那几条原样走。 */
final class MentionBatch
{
    /** @var array<string, array{0: callable, 1: callable}> */
    private array $relays = [];

    /**
     * @param  array<string, array<string, mixed>>  $requests
     * @param  array<string, MentionPrompt>  $prompts
     */
    private function __construct(public readonly array $requests, private readonly array $prompts) {}

    public static function open(array $requests): ?self
    {
        $prompts = [];
        foreach ($requests as $key => $r) {
            $p = MentionPrompt::open((array) ($r['messages'] ?? []));
            if ($p !== null) {
                $prompts[$key] = $p;
                $requests[$key]['messages'] = $p->messages;
            }
        }

        return $prompts === [] ? null : new self($requests, $prompts);
    }

    public function delta(callable $onDelta): callable
    {
        foreach ($this->prompts as $key => $p) {
            $this->relays[$key] = $p->relay(static fn (string $d) => $onDelta($key, $d));
        }

        return function (string $key, string $delta) use ($onDelta): void {
            isset($this->relays[$key]) ? ($this->relays[$key][0])($delta) : $onDelta($key, $delta);
        };
    }

    public function fulfilled(?callable $done): ?callable
    {
        return $done === null && $this->relays === [] ? null : function (string $key, mixed $outcome) use ($done): void {
            if (isset($this->relays[$key])) {
                ($this->relays[$key][1])();
            }
            if ($done !== null) {
                $done($key, $this->one($key, $outcome));
            }
        };
    }

    public function results(array $out): array
    {
        foreach ($out as $key => $outcome) {
            $out[$key] = $this->one((string) $key, $outcome);
        }

        return $out;
    }

    private function one(string $key, mixed $outcome): mixed
    {
        return $outcome instanceof ChatResult && isset($this->prompts[$key]) ? $this->prompts[$key]->result($outcome) : $outcome;
    }
}
