<?php

namespace App\Tools\Runtime;

use App\Domain\Generation\ExtWords;
use RuntimeException;
use Throwable;

/**
 * 工具运行期错误。status 直接映射 HTTP：
 *   400 输入不对（缺必填 / 图取不到 / 识别不出）     code TOOL_BAD_INPUT
 *   403 没权限（栏目不可写 / 私有工具）             code TOOL_FORBIDDEN
 *   404 工具 / 版本不存在                            code TOOL_NOT_FOUND
 *   409 工具未发布 / 已停用                          code TOOL_NOT_AVAILABLE
 *   502 / 503 依赖服务不可用（模型 / OCR / 取图）     code TOOL_UPSTREAM
 * 失败一律不扣点（模型没真正跑完就不会有 usage；OCR 固定点只在成功后记）。
 */
class ToolException extends RuntimeException
{
    /** @param  array<string, mixed>  $extra */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status,
        public readonly bool $retryable = false,
        public readonly array $extra = [],
        /** 平台自己写的提示（不是服务的原话），总开关开着时原样给人看 */
        public readonly bool $ours = false,
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message): self
    {
        return new self($message, 'TOOL_BAD_INPUT', 400);
    }

    /** 照片本身的问题（没字、太糊、不是这种证照）：错误码不变，多带 reason，页面提示重拍 */
    public static function photo(string $message): self
    {
        return new self($message, 'TOOL_BAD_INPUT', 400, false, ['reason' => 'photo']);
    }

    public static function missing(string $label): self
    {
        return new self("缺少必填入参「{$label}」", 'TOOL_BAD_INPUT', 400);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 'TOOL_FORBIDDEN', 403);
    }

    public static function notFound(?string $message = null): self
    {
        return new self($message ?? ExtWords::tool().'不存在', 'TOOL_NOT_FOUND', 404);
    }

    public static function notAvailable(string $message): self
    {
        return new self($message, 'TOOL_NOT_AVAILABLE', 409);
    }

    public static function needOutputs(): self
    {
        return new self('这个'.ExtWords::tool().'的出参由挂载时的目标字段决定，运行时必须带 dynamic_outputs', 'TOOL_BAD_INPUT', 400);
    }

    public static function unavailable(string $message, bool $retryable = false): self
    {
        return new self($message, 'TOOL_UPSTREAM', 503, $retryable);
    }

    public static function internal(string $message): self
    {
        return new self($message, 'TOOL_INTERNAL', 500);
    }

    /** 和 unavailable 一样，但话是平台自己写的，不是服务的原话 */
    public static function own(string $message, bool $retryable = false): self
    {
        return new self($message, 'TOOL_UPSTREAM', 503, $retryable, [], true);
    }

    /** 接住服务的报错再抛：关着时是「$prefix原话」，开着时是 $say，原话只进日志（ErrorText） */
    public static function service(Throwable $e, string $prefix, bool $retryable = false, string $say = ErrorText::USE): self
    {
        $said = ErrorText::show($e, $prefix, $say);

        return ErrorText::on() ? self::own($said, $retryable) : self::unavailable($said, $retryable);
    }

    /** 换一句已经是平台自己写的话，别的照旧 */
    public function saying(string $message): self
    {
        return new self($message, $this->errorCode, $this->status, $this->retryable, $this->extra, true);
    }

    /** 前面加上是哪一步 */
    public function after(string $at): self
    {
        return new self($at.$this->getMessage(), $this->errorCode, $this->status, $this->retryable, $this->extra, $this->ours);
    }

    public function notCharged(): self
    {
        return new self(\App\Support\Text::rtrim($this->getMessage(), '。').'。这次没做成，没有扣点', $this->errorCode, $this->status, $this->retryable, $this->extra + ['charged' => false], true);
    }

    /** @return array<string, mixed> */
    public function toResponse(): array
    {
        return ['code' => $this->errorCode, 'message' => ErrorText::show($this), 'retryable' => $this->retryable] + $this->extra;
    }}
