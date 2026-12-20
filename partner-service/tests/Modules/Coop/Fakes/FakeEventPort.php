<?php

namespace Tests\Modules\Coop\Fakes;

use App\Modules\Coop\Ports\EventPort;

final class FakeEventPort implements EventPort
{
    /** @var array<string, array{type:string, payload:array}> 按 uid 去重，模拟 A 的 pt_events */
    public array $events = [];

    public function emit(string $type, array $payload, ?string $uid = null): void
    {
        $this->events[$uid ?? $type.':'.count($this->events)] ??= ['type' => $type, 'payload' => $payload];
    }

    /** @return list<array> */
    public function of(string $type): array
    {
        return array_values(array_map(fn ($e) => $e['payload'], array_filter($this->events, fn ($e) => $e['type'] === $type)));
    }
}
