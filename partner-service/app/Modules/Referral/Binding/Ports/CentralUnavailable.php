<?php

namespace App\Modules\Referral\Binding\Ports;

use RuntimeException;

/** 中心只读库查不了（没配 / 连不上 / 没权限）：调用方按「稍后重试」处理，不当成拒绝 */
final class CentralUnavailable extends RuntimeException
{
}
