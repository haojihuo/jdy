<?php

namespace App\Domain\Guide\Config;

use RuntimeException;

/** 这项改动不能出卡；message 既给模型看也能给人看 */
final class ActionRejected extends RuntimeException {}
