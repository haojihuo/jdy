<?php

namespace App\Domain\Generation\Exceptions;

use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use RuntimeException;

/**
 * 阶段推进被拒绝。统一带 HTTP 状态码，控制器直接转成响应。
 */
class StageConflictException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public static function busy(SessionStatus $status, Stage $stage): self
    {
        return new self(
            "当前会话正在「{$stage->label()}」阶段执行（状态 {$status->value}），请等本次完成后再操作。",
        );
    }

    public static function nothingToConfirm(Stage $stage): self
    {
        return new self("「{$stage->label()}」阶段还没有生成结果，无法确认。", 422);
    }

    public static function precheckNotPassed(): self
    {
        return new self('导入前校验未通过，请先修复问题清单中的错误项再确认。', 422);
    }

    public static function upstreamNotConfirmed(Stage $stage, Stage $required): self
    {
        return new self(
            "进入「{$stage->label()}」之前，必须先确认「{$required->label()}」阶段的结果。",
            422,
        );
    }

    public static function wrongStage(Stage $actual, Stage $expected): self
    {
        return new self(
            "该操作只能在「{$expected->label()}」阶段执行，当前会话在「{$actual->label()}」阶段。",
            422,
        );
    }

    public static function blueprintNotInSession(): self
    {
        return new self('指定的蓝图版本不属于该会话。', 422);
    }

    public static function nothingToGenerate(Stage $stage): self
    {
        return new self("「{$stage->label()}」阶段没有需要生成的对象，请检查上一阶段的结果。", 422);
    }

    /** @param array<int, string> $formNames */
    public static function formsWithoutFields(array $formNames): self
    {
        return new self(
            '以下表单还没有字段，不能进入下一阶段：'.implode('、', $formNames).'。请重新生成或手工补充后再确认。',
            422,
        );
    }

    public static function budgetExceeded(int $used, int $budget): self
    {
        return new self("本会话累计已消耗 {$used} token，超过预算上限 {$budget}，已停止生成。", 429);
    }

    /** 自动流水线、AI 修改这些是工作台流程独有的能力，老向导的会话不适用 */
    public static function studioOnly(): self
    {
        return new self('该操作只在「AI 生成表单」工作台的会话中可用。', 422);
    }

    public static function clarifyRoundsExhausted(int $max): self
    {
        return new self(
            "专家已经追问了 {$max} 轮。再问下去问不出更多有用的信息了，请直接确认模块清单进入下一步。",
            422,
        );
    }

    /**
     * 目录之后的每一步都长在当前这套模块上，换专家等于把地基换掉而楼还在。
     * 这时候该做的是新建一个会话，不是原地改。
     */
    public static function expertLocked(): self
    {
        return new self('目录已经确认，不能再换专家了。如果方向判错了，请新建一个会话重来。', 409);
    }

    public static function modifyNotAllowed(string $phaseLabel): self
    {
        return new self("当前处于「{$phaseLabel}」，还不能下达修改指令。", 422);
    }

    public static function nothingToModify(): self
    {
        return new self('这条指令没有产生任何可应用的改动，请把要改的对象和期望结果说得更具体一些。', 422);
    }

    public static function notPublished(): self
    {
        return new self('这套系统还没有发布，无需同步。', 422);
    }

    public static function nothingToSync(): self
    {
        return new self('发布之后没有新的改动，无需同步。', 422);
    }

    public static function alreadyPublished(): self
    {
        return new self('这套系统已经发布过了，后续改动请使用「同步到系统」。', 422);
    }
}
