<?php

namespace Tests\Modules\Coop\Fakes;

use App\Modules\Coop\Ports\NotifyPort;

final class FakeNotifyPort implements NotifyPort
{
    public array $sent = [];

    public array $todos = [];

    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void
    {
        $this->sent[] = compact('event', 'to', 'vars', 'channels');
    }

    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $dueAt = null, ?string $refKey = null): void
    {
        $this->todos[$refKey ?? $kind] = compact('kind', 'companyId', 'userId', 'title');
    }

    public function resolveTodo(string $refKey): void
    {
        unset($this->todos[$refKey]);
    }
}
