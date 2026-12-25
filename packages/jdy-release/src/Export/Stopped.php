<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

/** 被取消，或这一轮的时间用完了：不是出错，下一轮接着做 */
final class Stopped extends \RuntimeException {}
