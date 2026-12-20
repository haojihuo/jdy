<?php

namespace App\Modules\Coop\Ports;

use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\NotifyRef;

final class CoreNotifyPort implements NotifyPort
{
    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void
    {
        try {
            app(Notifier::class)->notify($event, $to, NotifyRef::fill($vars), $channels);
        } catch (\Throwable $e) {
            // 通知失败不能回滚业务（合作状态已经落库），只记日志，外发箱由 A 重试
            report($e);
        }
    }

    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $dueAt = null, ?string $refKey = null): void
    {
        try {
            app(Notifier::class)->todo($kind, $companyId, $userId, $title, $link, $dueAt, $refKey);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function resolveTodo(string $refKey): void
    {
        try {
            app(Notifier::class)->resolveTodo($refKey);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
