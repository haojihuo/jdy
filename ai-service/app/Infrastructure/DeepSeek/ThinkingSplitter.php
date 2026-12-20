<?php

namespace App\Infrastructure\DeepSeek;

/**
 * 边收边把模型输出的 JSON 拆成两股：开头的 "thinking" 字符串值，和其余的 JSON。
 *
 * 约定模型把 thinking 放在对象的第一个键。这里不等整段输出收完：第一个键名一旦
 * 确认是 thinking，后面每个字符就实时判断是在字符串里还是已经闭合，转义（\n、\"、
 * \uXXXX）按 JSON 规则解码后再推给 onThinking；闭合引号之后的内容（跳过紧跟的逗号）
 * 全部推给 onJson。第一个键不是 thinking 时，所有内容都走 onJson。
 *
 * 分块边界任意：一个 \uXXXX 可以跨好几个 chunk 到达。
 */
final class ThinkingSplitter
{
    private const PHASE_HEAD = 0;

    private const PHASE_THINKING = 1;

    private const PHASE_AFTER = 2;

    private const PHASE_JSON = 3;

    private const TARGET = '{"thinking":"';

    private int $phase = self::PHASE_HEAD;

    private string $head = '';

    /** 字符串值里还没凑齐的转义序列（含反斜杠），例如 "\u4e" */
    private string $escape = '';

    private string $thinking = '';

    private string $raw = '';

    /** @var callable(string): void */
    private $onThinking;

    /** @var callable(string): void */
    private $onJson;

    /**
     * @param  callable(string): void  $onThinking
     * @param  callable(string): void  $onJson
     */
    public function __construct(callable $onThinking, callable $onJson)
    {
        $this->onThinking = $onThinking;
        $this->onJson = $onJson;
    }

    public function push(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        $this->raw .= $chunk;

        if ($this->phase === self::PHASE_HEAD) {
            $this->head .= $chunk;
            $this->resolveHead(false);

            return;
        }

        $this->consume($chunk);
    }

    /** 输出收完了：还没判定出来的开头一律当 JSON */
    public function finish(): void
    {
        if ($this->phase === self::PHASE_HEAD) {
            $this->resolveHead(true);
        }

        if ($this->phase === self::PHASE_THINKING && $this->escape !== '') {
            // 残缺的转义序列，原样当文字
            $this->emitThinking($this->escape);
            $this->escape = '';
        }
    }

    public function thinking(): string
    {
        return $this->thinking;
    }

    /** 收到的完整原文（含 thinking），交给 JSON 解析用 */
    public function raw(): string
    {
        return $this->raw;
    }

    public function hadThinking(): bool
    {
        return $this->thinking !== '';
    }

    // ---------- 内部 ----------

    private function resolveHead(bool $final): void
    {
        $compact = preg_replace('/\s+/u', '', $this->head) ?? $this->head;

        if (str_starts_with($compact, self::TARGET)) {
            // 第一个键是 thinking：定位值的起始引号，之后的字符进入字符串解析
            if (preg_match('/^\s*\{\s*"thinking"\s*:\s*"/u', $this->head, $m) !== 1) {
                // 理论上不会到这里（compact 已匹配），保守起见全部当 JSON
                $this->toJson();

                return;
            }

            $rest = substr($this->head, strlen($m[0]));
            $this->head = '';
            $this->phase = self::PHASE_THINKING;
            ($this->onJson)('{');
            $this->consume($rest);

            return;
        }

        if (! $final && str_starts_with(self::TARGET, $compact)) {
            // 还可能匹配，再等等
            return;
        }

        $this->toJson();
    }

    private function toJson(): void
    {
        $this->phase = self::PHASE_JSON;
        $head = $this->head;
        $this->head = '';

        if ($head !== '') {
            ($this->onJson)($head);
        }
    }

    private function consume(string $chunk): void
    {
        $length = strlen($chunk);
        $i = 0;

        while ($i < $length) {
            if ($this->phase === self::PHASE_JSON) {
                ($this->onJson)(substr($chunk, $i));

                return;
            }

            if ($this->phase === self::PHASE_AFTER) {
                // 跳过 thinking 值之后的空白与那一个逗号，让剩下的 JSON 看起来仍是完整对象
                $ch = $chunk[$i];

                if ($ch === ',' || ctype_space($ch)) {
                    $i++;

                    continue;
                }

                $this->phase = self::PHASE_JSON;

                continue;
            }

            // PHASE_THINKING：逐字节扫描；多字节 UTF-8 不含 " 与 \，可以按字节处理
            $segment = '';

            while ($i < $length) {
                $ch = $chunk[$i];

                if ($this->escape !== '') {
                    $this->escape .= $ch;
                    $i++;
                    $decoded = $this->tryDecodeEscape();

                    if ($decoded === null) {
                        continue;
                    }

                    $segment .= $decoded;
                    $this->escape = '';

                    continue;
                }

                if ($ch === '\\') {
                    $this->escape = '\\';
                    $i++;

                    continue;
                }

                if ($ch === '"') {
                    $i++;
                    $this->phase = self::PHASE_AFTER;

                    break;
                }

                $segment .= $ch;
                $i++;
            }

            if ($segment !== '') {
                $this->emitThinking($segment);
            }
        }
    }

    /** 转义序列凑齐了就返回解码结果；还差字节返回 null；非法转义原样放行 */
    private function tryDecodeEscape(): ?string
    {
        $esc = $this->escape;

        if (strlen($esc) < 2) {
            return null;
        }

        $kind = $esc[1];

        if ($kind === 'u') {
            if (strlen($esc) < 6) {
                return null;
            }

            $decoded = json_decode('"'.$esc.'"');

            return is_string($decoded) ? $decoded : $esc;
        }

        return match ($kind) {
            'n' => "\n",
            't' => "\t",
            'r' => "\r",
            'b' => "\x08",
            'f' => "\x0C",
            '"' => '"',
            '\\' => '\\',
            '/' => '/',
            default => $esc,
        };
    }

    private function emitThinking(string $text): void
    {
        $this->thinking .= $text;
        ($this->onThinking)($text);
    }
}
