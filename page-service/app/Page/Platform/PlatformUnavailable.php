<?php

namespace App\Page\Platform;

use RuntimeException;

/** 平台服务（表单、数据工厂）现在问不到或者回了错。取数接口把它变成 502 / 409，不带对方的原话。 */
class PlatformUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'unavailable')
    {
        parent::__construct($message);
    }
}
