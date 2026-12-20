<?php

namespace App\Modules\Core\Events;

/**
 * 一条 PartnerEvent 的全部监听器都已成功执行（pt_events.status = DISPATCHED）之后派发。
 * 不实现 ShouldDispatchAfterCommit：它本身就是在 PartnerEvents::markDispatched（事务提交后）里发出的。
 * 订阅用 PartnerEvents::afterAll()。
 */
final class PartnerEventSettled
{
    public function __construct(public readonly PartnerEvent $event) {}
}
