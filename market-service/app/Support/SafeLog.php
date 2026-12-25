<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Monolog\LogRecord;
use Throwable;

/**
 * 服务日志只留能定位问题的东西：错误编码、异常类、出错的文件和行号、调用顺序、任务号订单号。
 * 不留原始结果、请求内容、SQL 里的值、对方服务回的正文，也不留引号里的内容（可能是姓名、手机号、字段值）。
 * 挂在默认日志通道上，所有 Log::xxx 和 report() 都经过这里。安装服务、市场服务各有一份，内容一样，要改两处一起改。
 */
final class SafeLog
{
    /** 这些键放的是报错的话，要过一遍；别的键是编号、状态，原样留 */
    private const TEXT = ['error', 'errors', 'raw', 'stderr', 'message', 'msg', 'reason'];

    public static function install(): void
    {
        try {
            Log::getLogger()->pushProcessor(self::scrub(...));
        } catch (Throwable) {
            // 日志通道有问题不能挡住服务启动
        }
    }

    public static function scrub(LogRecord $r): LogRecord
    {
        try {
            $e = $r->context['exception'] ?? null;

            // report() 把异常原文当成日志的话，换成异常类和位置；自己起的事件名照旧留着
            $msg = ! $e instanceof Throwable ? self::text($r->message) : ($r->message === $e->getMessage() ? '' : self::text($r->message).' ').self::brief($e);

            return $r->with(message: trim($msg), context: self::walk($r->context));
        } catch (Throwable) {
            return $r->with(message: 'safe_log.failed', context: []); // 整理不了就宁可少记，不写原文
        }
    }

    /** 话里的错误编码：数据库、cURL、HTTP、程序类名、本机哪个端口的服务 @return list<string> */
    public static function codes(string $s): array
    {
        preg_match_all('~SQLSTATE\[\w{2,5}\](?:: [\w ]{1,60}: \d{3,5}\b| \[\d{3,5}\])?|cURL error \d+|(?:status code|HTTP) \d{3}\b|\b(?:App|Jdy2|Illuminate|GuzzleHttp)(?:\\\\{1,2}\w+)+|(?:127\.0\.0\.1|localhost):\d{2,5}|worker 中途退出|WORKER_INTERRUPTED|Server Error|Undefined (?:array key|property|variable)~u', $s, $m);

        return array_slice(array_values(array_unique($m[0])), 0, 10);
    }

    /** 报错的话：技术原文只留编码，别的话去掉引号里的内容、网址参数、号码、邮箱、长串 */
    public static function text(string $s, int $max = 200): string
    {
        $codes = self::codes($s);
        if (str_contains($s, 'SQLSTATE[')) {
            return implode(' ', $codes);
        }
        $s = explode("\n", $s, 2)[0];
        $s = (string) preg_replace([
            '~\s*[\[{]+["\'\[{].*$~u', '~(https?://[^/\s]+)[^\s，。；」）)]*~u', '~「[^」]*(?:」|$)|『[^』]*(?:』|$)|“[^”]*(?:”|$)|"[^"]*(?:"|$)|\'[^\']*\'|`[^`]*`~u',
            '~[^\s@，。；：（）:()]+@[^\s@，。；：（）:()]+~u', '~(?<!\d)1[3-9]\d{9}(?!\d)|\d{15,}[Xx]?~', '~(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{24,}~',
        ], ['…', '$1', '「…」', '…', '…', '…'], $s);

        return mb_substr($s, 0, $max);
    }

    private static function walk(array $a, bool $text = false): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $t = $text || in_array($k, self::TEXT, true);
            $out[$k] = match (true) {
                $v instanceof Throwable => self::shape($v),
                is_array($v) => self::walk($v, $t),
                is_string($v) && $t => self::text($v),
                default => $v,
            };
        }

        return $out;
    }

    private static function brief(Throwable $e): string
    {
        $s = self::shape($e);

        return implode(' ', array_filter([$s['class'], $s['code'], implode(' ', $s['codes']), '@ '.($s['from'] ?? $s['at'])]));
    }

    /** @return array<string, mixed> */
    private static function shape(Throwable $e, int $depth = 0): array
    {
        $at = static fn (array $f): string => str_replace(dirname(base_path()).'/', '', (string) ($f['file'] ?? '?')).':'.($f['line'] ?? 0);
        $trace = array_map(static fn (array $f): string => $at($f).' '.($f['class'] ?? '').($f['type'] ?? '').$f['function'], array_slice($e->getTrace(), 0, 60));
        $ours = array_values(array_filter($trace, static fn (string $t): bool => ! str_contains($t, '/vendor/') && ! str_starts_with($t, '?')));
        $here = $at(['file' => $e->getFile(), 'line' => $e->getLine()]);
        $out = ['class' => $e::class, 'code' => (string) (property_exists($e, 'errorCode') ? $e->errorCode : ($e->getCode() ?: '')), 'codes' => self::codes($e->getMessage()), 'at' => $here];
        if (str_contains($here, '/vendor/') && $ours !== []) {
            $out['from'] = explode(' ', $ours[0])[0]; // 报错在框架里，真正出事的是我们自己最近的那一行
        }
        if ($e instanceof \Illuminate\Database\QueryException && preg_match('~\b(insert into|insert ignore into|replace into|update|delete from|from)\s+[`"]?([A-Za-z0-9_.]{1,64})~i', $e->getSql(), $m)) {
            $out['sql'] = strtolower($m[1]).' '.$m[2]; // 只留动作和表名
        }
        if ($e instanceof \Error || $e instanceof \ErrorException) {
            $out['say'] = self::text($e->getMessage());
        }
        $out['trace'] = $depth === 0 ? array_slice($ours, 0, 15) : [];
        if ($depth < 3 && $e->getPrevious() !== null) {
            $out['previous'] = self::shape($e->getPrevious(), $depth + 1);
        }

        return $out;
    }
}
