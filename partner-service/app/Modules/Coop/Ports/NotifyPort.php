<?php

namespace App\Modules\Coop\Ports;

interface NotifyPort
{
    /** @param list<array<string, mixed>> $to  [{company_id, user_id?|role?, email?}] */
    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void;

    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $dueAt = null, ?string $refKey = null): void;

    public function resolveTodo(string $refKey): void;
}
