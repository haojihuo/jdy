<?php

namespace App\Log;

use RuntimeException;

/** 单条记录不合格（原因码放在 message 里，回给调用方的 rejected[].reason） */
class InvalidRecord extends RuntimeException
{
}
