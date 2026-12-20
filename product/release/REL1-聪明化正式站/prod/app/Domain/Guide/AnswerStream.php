<?php

namespace App\Domain\Guide;

/**
 * 把模型的流式输出拆成两段：<guide>{…}</guide> 元数据、Markdown 正文。
 * 元数据收齐前不往外吐正文；收齐后正文逐字转发。
 */
final class AnswerStream
{
    private string $raw = '';

    private int $sent = 0;

    /** @var array<string, mixed>|null */
    private ?array $meta = null;

    private int $bodyAt = -1;

    /**
     * @param  callable(array<string, mixed>): void  $onMeta
     * @param  callable(string): void  $onBody
     */
    public function __construct(private $onMeta, private $onBody) {}

    public function push(string $delta): void
    {
        $this->raw .= $delta;
        if ($this->bodyAt < 0) {
            $end = strpos($this->raw, '</guide>');
            if ($end === false) {
                return;
            }
            $this->bodyAt = $end + 8;
            $this->meta = self::decode(substr($this->raw, 0, $end));
            if ($this->meta !== null) {
                ($this->onMeta)($this->meta);
            }
        }
        $body = substr($this->raw, $this->bodyAt + $this->sent);
        if ($this->sent === 0) {
            $trim = ltrim($body);
            if ($trim === '') {
                return;
            }
            $this->bodyAt += strlen($body) - strlen($trim);
            $body = $trim;
        }
        if ($body !== '') {
            $this->sent += strlen($body);
            ($this->onBody)($body);
        }
    }

    /** @return array<string, mixed>|null */
    public function meta(): ?array
    {
        return $this->meta;
    }

    public function body(): string
    {
        return $this->bodyAt < 0 ? '' : trim(substr($this->raw, $this->bodyAt));
    }

    public function raw(): string
    {
        return $this->raw;
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $head): ?array
    {
        $from = strpos($head, '{');
        $to = strrpos($head, '}');
        if ($from === false || $to === false || $to < $from) {
            return null;
        }
        $raw = substr($head, $from, $to - $from + 1);
        $json = json_decode($raw, true) ?? json_decode(self::repair($raw), true);

        return is_array($json) && is_string($json['support'] ?? null) ? $json : null;
    }

    /**
     * 元数据长了以后，模型偶尔多写一个 }、少写一个 ]、或在字符串里直接用了英文引号。
     * 只补括号和转义，不猜内容；修完仍不合法就按没给结论处理。
     */
    private static function repair(string $s): string
    {
        $out = '';
        $stack = [];
        $inString = false;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($inString) {
                if ($c === '\\') {
                    $out .= $c.($s[++$i] ?? '');
                } elseif ($c === '"' && preg_match('/\G\s*[,:}\]]/', $s, $m, 0, $i + 1) !== 1 && $i + 1 < $n) {
                    $out .= '\\"';
                } else {
                    $inString = $c !== '"';
                    $out .= $c;
                }

                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{' || $c === '[') {
                $stack[] = $c === '{' ? '}' : ']';
            } elseif ($c === '}' || $c === ']') {
                // 后面还有字段，最外层就不该在这里结束；对不上任何一层的也是多写的
                if (! in_array($c, $stack, true) || ($stack === ['}'] && preg_match('/\G\s*,\s*"/', $s, $m, 0, $i + 1) === 1)) {
                    continue;
                }
                while (end($stack) !== $c) {
                    $out .= array_pop($stack);
                }
                array_pop($stack);
            }
            $out .= $c;
        }

        return $out.implode('', array_reverse($stack));
    }
}
