<?php

namespace App\Pipeline;

use RuntimeException;

/**
 * 流水线需要停下来等管理员确认发布（审计 Z-094）：冒烟回修改了已确认过的代码时抛出，run 回到「待确认发布」。
 */
final class PipelinePaused extends RuntimeException {}
