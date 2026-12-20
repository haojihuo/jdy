<?php

namespace App\Pipeline;

use RuntimeException;

/**
 * 流水线在跑的过程中发现自己这条 run 已经不是 running（被管理员取消 / 被标成卡住）：立即停下，且不改写 run 的状态。
 * 审计 Z-119：原来只在入口看一次状态，取消后还会继续烧 token，最后把系统切到新版本。
 */
final class PipelineAborted extends RuntimeException {}
