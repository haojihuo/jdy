<?php

namespace App\Jdy2Rules;

/** jdy2 overlay（第四波 Z2）：唯一规则的命名锁在等待时间内没拿到（同一个值正被别人提交）。 */
final class RuleLockBusy extends \RuntimeException
{
}
