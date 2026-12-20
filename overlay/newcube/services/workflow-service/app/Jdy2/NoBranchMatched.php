<?php

namespace App\Jdy2;

/**
 * jdy2 overlay 新增文件（P4 审批兜底）：单据不符合条件分支里的任何一条，流程里也没有「其他情况」。
 * 继承 InvalidArgumentException，控制器按 422 回话，消息就是给用户看的。
 */
final class NoBranchMatched extends \InvalidArgumentException {}
