<?php

namespace App\Modules\Coop\Ports;

interface EventPort
{
    /** 发进程内事件（A 写 pt_events 后派发；E 订阅 coop.* chat.* lead.* 算分） */
    public function emit(string $type, array $payload, ?string $uid = null): void;
}
