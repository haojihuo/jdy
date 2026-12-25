<?php

namespace App\Extensions;

use App\Tools\Runtime\ToolException;

/** 扩展中心自己的几种出错（契约 product/76 第 7 节）：码和文字都只写在这里 */
class ExtException extends ToolException
{
    public static function disabled(): self
    {
        return new self('这个功能还没有开放', 'EXT_DISABLED', 404);
    }

    public static function trialRequired(): self
    {
        return new self('还没试过，先试一次，确认都对再发布', 'EXT_TRIAL_REQUIRED', 409);
    }

    public static function trialStale(): self
    {
        return new self('内容改过了，请再试一次，确认都对再发布', 'EXT_TRIAL_STALE', 409);
    }

    public static function trialInvalid(): self
    {
        return new self('这次试跑不能用来发布，请再试一次', 'EXT_TRIAL_INVALID', 422);
    }

    public static function revConflict(): self
    {
        return new self('这个对话在别的窗口改过了，已为您换成最新的', 'EXT_REV_CONFLICT', 409);
    }

    public static function busy(): self
    {
        return new self('上一步还没做完，请稍等', 'EXT_BUSY', 409, true);
    }

    /** 网址后面直接连着话，正常内容也可能被当成密钥：告诉人怎么改 */
    public const SPACE_IT = '如果没有写密钥，请在网址和后面的话之间加个空格或换行';

    public static function secret(): self
    {
        return new self('看起来里面有密钥。为了安全没有保存，请去掉密钥再说一遍。'.self::SPACE_IT, 'EXT_SECRET_IN_TEXT', 422);
    }

    /** 搭建页手工填的：告诉是哪一栏。$field 是我们自己的栏目名，不带填的内容 */
    public static function secretIn(string $field): self
    {
        return new self('「'.$field.'」里像是有密钥。为了安全没有保存，请去掉密钥再保存。'.self::SPACE_IT, 'EXT_SECRET_IN_TEXT', 422);
    }

    /** @param  list<array{key: string, label: string}>  $missing */
    public static function consent(array $missing, bool $photo = true): self
    {
        return new self(
            $photo ? '要先由企业超级管理员同意把照片发给识别服务' : '要先由企业超级管理员同意使用外部 AI 服务',
            'EXT_CONSENT_REQUIRED', 409, false, ['missing' => $missing],
        );
    }

    public static function closed(): self
    {
        return new self('这个对话已经结束，请新建一个', 'EXT_SESSION_CLOSED', 409);
    }

    public static function invalid(string $message): self
    {
        return new self($message, 'TOOL_BAD_INPUT', 422);
    }
}
