<?php

namespace App\Extensions\Build;

use RuntimeException;

/** AI 回了话，但没有做成任何改动：在记账范围里抛出去，账冲回，外面接住后只回一句话 */
final class NothingDone extends RuntimeException {}
