<?php

namespace App\Speech;

use App\Tools\Runtime\ToolException;

/**
 * 语音转文字的错误。继承 ToolException：bootstrap/app.php 已经登记了它的渲染方式（{code, message, retryable} + 自带状态码），
 * 不用再单独登记一遍。
 *   400 SPEECH_BAD_AUDIO        录音不合要求 / 没识别出来
 *   429 SPEECH_RATE_LIMITED     发得太快
 *   503 SPEECH_NOT_CONFIGURED   平台还没配语音识别的密钥
 *   502 / 503 SPEECH_UPSTREAM   语音识别服务那边出了问题（原始报错只进日志，不给前端）
 */
class SpeechException extends ToolException
{
    public static function badAudio(string $message): self
    {
        return new self($message, 'SPEECH_BAD_AUDIO', 400);
    }

    public static function notConfigured(): self
    {
        return new self('语音转文字还没有开通，请联系平台管理员。', 'SPEECH_NOT_CONFIGURED', 503);
    }

    public static function upstream(string $message, bool $retryable = false, int $status = 503): self
    {
        return new self($message, 'SPEECH_UPSTREAM', $status, $retryable);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('说得太快了，请稍等几秒再继续。', 'SPEECH_RATE_LIMITED', 429, true, ['retry_after' => $retryAfter]);
    }
}
