<?php

namespace App\Docgen\Platform;

use RuntimeException;

/**
 * 暂时问不到平台（连不上、超时、对方 5xx / 限流）。和「问到了，答案是没有」是两回事：
 * 这一种要过一会儿再试，不能写成「没有权限」「没有发布」「已经离职」。
 */
final class PlatformUnavailable extends RuntimeException
{
    public const MESSAGE = '暂时连不上平台服务';
}
