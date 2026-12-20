<?php

namespace App\Modules\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * 进程内事件（契约 §4）。所有类型共用这一个类，按 $type 区分；订阅用 PartnerEvents::on('membership.*', ...)。
 * 实现 ShouldDispatchAfterCommit：在事务里 emit 时，等事务提交后才派发，监听器看到的一定是已提交的数据。
 */
final class PartnerEvent implements ShouldDispatchAfterCommit
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $type,
        public readonly array $payload,
        public readonly string $uid,
        public readonly string $source = 'partner-service',
        public readonly ?string $occurredAt = null,
    ) {}
}
