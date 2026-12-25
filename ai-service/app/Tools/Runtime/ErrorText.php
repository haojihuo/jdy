<?php

namespace App\Tools\Runtime;

use App\Billing\QuotaException;
use App\Domain\Generation\ExtWords;
use App\Extensions\Build\NothingDone;
use App\Extensions\SecretScanner;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Support\Billing\BillingDenied;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 运行扩展时所有报错文字的唯一出口（总开关开着时才生效，关着时和以前一字不差）：
 *   - 给人看的（存库、返回页面、往外抛）用 show / wrap：服务那边的原话换成人话，平台自己写的提示原样留；
 *   - 给日志的用 log：像有密钥的整段不记，只记多少字。
 * 别处不要直接取异常里的文字，ExtLogTest 会扫源码。
 */
final class ErrorText
{
    public const PHOTO = '现在识别不了，请稍后再试，或者先手工填写';

    public const USE = '现在用不了，请稍后再试，或者先手工填写';

    public const AI = 'AI 现在没有回应，请稍后再试';

    public const BROKEN = '运行中断了，请再试一次';

    public static function on(): bool
    {
        return ExtWords::on();
    }

    /** 给人看的。$prefix 是关着时、和平台自己的提示前面带的那几个字；$at 是一起写进日志的编号 */
    public static function show(Throwable $e, string $prefix = '', string $say = self::USE, array $at = []): string
    {
        $text = $e->getMessage();
        if (! self::on() || (self::ours($e) && ! self::doubtful($text))) {
            return $prefix.$text;
        }
        Log::warning('ai_tool.not_done', [...$at, 'type' => class_basename($e), 'code' => $e instanceof ToolException ? $e->errorCode : null, 'error' => self::log($text, 300)]);

        return $say;
    }

    /** 往外抛的：开着时换成不带原话的 ToolException（额度、计费的拒绝照旧透传），错误码、状态码、能不能重试不变；关着时原样还回去 */
    public static function wrap(Throwable $e, string $say = self::USE, array $at = []): Throwable
    {
        return match (true) {
            ! self::on(), $e instanceof QuotaException, $e instanceof BillingDenied => $e,
            $e instanceof ToolException => $e->saying(self::show($e, '', $say, $at)),
            $e instanceof DeepSeekException => ToolException::own(self::show($e, '', $say, $at), $e->retryable),
            default => new ToolException(self::show($e, '', $say, $at), 'TOOL_INTERNAL', 500, ours: true),
        };
    }

    /** 服务回答里的一句原话，要接在平台的提示后面：开着时只进日志，不接 */
    public static function said(string $text): string
    {
        if ($text === '' || ! self::on()) {
            return $text;
        }
        Log::warning('ai_tool.service_said', ['error' => self::log($text, 300)]);

        return '';
    }

    /** 给日志的 */
    public static function log(string|Throwable $text, ?int $max = null): string
    {
        $text = $text instanceof Throwable ? $text->getMessage() : $text;
        // 先看整段再截短：密钥刚好被截断时，剩下的半截认不出来
        if (self::on() && self::doubtful($text)) {
            return '（'.mb_strlen($text).' 字，内容里像有密钥，没有记）';
        }

        return $max === null ? $text : mb_substr($text, 0, $max);
    }

    /** 是不是平台自己写的话。服务不可用、内部错误默认都不算，要在抛的地方标明（ToolException::own） */
    private static function ours(Throwable $e): bool
    {
        return $e instanceof ToolException
            ? $e->ours || ! in_array($e->errorCode, ['TOOL_UPSTREAM', 'TOOL_INTERNAL'], true)
            : $e instanceof QuotaException || $e instanceof BillingDenied || $e instanceof NothingDone;
    }

    private static function doubtful(string $text): bool
    {
        // 模型的原文常是 JSON：转成编码的汉字和转义的引号先还原，再查一遍
        $plain = (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', static fn (array $m): string => mb_chr((int) hexdec($m[1]), 'UTF-8') ?: ' ', $text);
        $plain = str_replace(['\\"', '\\/', '\\n', '\\t'], ['"', '/', ' ', ' '], $plain);
        if (SecretScanner::hitInput($text) || SecretScanner::hitInput($plain)) {
            return true;
        }

        // 提到了密钥、口令，又有一串带数字的字母：分不清，不记
        return SecretScanner::mentions($plain) && preg_match('/(?=[A-Za-z_\-]*\d)[A-Za-z0-9_\-]{8,}/', $plain) === 1;
    }
}
