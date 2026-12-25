<?php

namespace App\Jdy2Formula;

/** 浏览器里的日期：内部用毫秒时间戳，取年月日时按企业所在时区（默认上海） */
final class JsDate
{
    private \DateTimeZone $zone;

    private ?float $lastMs = null;

    /** @var array{y: int, m: int, d: int, h: int, i: int, s: int, w: int, ms: int} */
    private array $last = ['y' => 0, 'm' => 0, 'd' => 0, 'h' => 0, 'i' => 0, 's' => 0, 'w' => 0, 'ms' => 0];

    public function __construct(string $zone = 'Asia/Shanghai')
    {
        $this->zone = new \DateTimeZone($zone);
    }

    /** @return array{y: int, m: int, d: int, h: int, i: int, s: int, w: int, ms: int} */
    public function parts(float $ms): array
    {
        if ($this->lastMs === $ms) {
            return $this->last;
        }
        if (abs($ms) > 2.0e14) {
            throw new CannotCompute(CannotCompute::DATE_TEXT);
        }
        $sec = (int) floor($ms / 1000);
        $p = explode(' ', (new \DateTimeImmutable('@'.$sec))->setTimezone($this->zone)->format('Y n j G i s w'));
        $this->lastMs = $ms;

        return $this->last = ['y' => (int) $p[0], 'm' => (int) $p[1], 'd' => (int) $p[2], 'h' => (int) $p[3],
            'i' => (int) $p[4], 's' => (int) $p[5], 'w' => (int) $p[6], 'ms' => (int) ($ms - $sec * 1000.0)];
    }

    /** new Date(年, 月, 日, 时, 分, 秒, 毫秒)；月从 1 数，日可以超出当月 */
    public function make(int $y, int $m, int $d, int $h = 0, int $i = 0, int $s = 0, int $ms = 0): float
    {
        if ($y < 1000 || $y > 8000 || abs($d) > 4000000) {
            throw new CannotCompute(CannotCompute::DATE_TEXT);
        }
        $t = (new \DateTimeImmutable('2000-01-01', $this->zone))->setDate($y, $m, $d)->setTime($h, $i, $s);

        return $t->getTimestamp() * 1000.0 + $ms;
    }

    public function ymd(float $ms): string
    {
        $p = $this->parts($ms);

        return sprintf('%d-%02d-%02d', $p['y'], $p['m'], $p['d']);
    }

    public function ymdHms(float $ms): string
    {
        $p = $this->parts($ms);

        return sprintf('%s %02d:%02d:%02d', $this->ymd($ms), $p['h'], $p['i'], $p['s']);
    }

    /** 和时区无关的天序号，两天相减就是相差天数 */
    public static function dayNumber(int $y, int $m, int $d): int
    {
        return (int) (gmmktime(0, 0, 0, $m, $d, $y) / 86400);
    }

    /** 公式里的日期文字 → 毫秒；不是日期返回 null；拿不准浏览器怎么认的抛 CannotCompute */
    public function parse(mixed $raw): ?float
    {
        $s = Js::trim(Js::nil($raw) ? '' : Js::str($raw));
        if ($s === '') {
            return null;
        }
        if (preg_match('#^\d{4}/\d{1,2}/\d{1,2}#', $s) === 1) {
            $t = $this->parseText(str_replace('/', '-', $s));
            if ($t !== null) {
                return $t;
            }
        }
        if (preg_match('/^-?\d+(\.\d+)?$/D', $s) === 1) {
            $n = (float) $s;
            $a = abs($n);
            if (! is_finite($n)) {
                return null;
            }

            return $a >= 1e12 ? Js::round($n) : ($a >= 1e9 ? Js::round($n * 1e3) : null);
        }

        return $this->parseText(str_contains($s, 'T') ? $s : (preg_replace('/^(\d{4}-\d{2}-\d{2})['.Js::WS.']+/u', '$1T', $s) ?? $s));
    }

    /** Date.parse */
    private function parseText(string $s): ?float
    {
        if (preg_match('/\d/', $s) !== 1) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d\d)(?:-(\d\d))?(?:T(\d\d):(\d\d)(?::(\d\d)(?:\.(\d{1,9}))?)?(Z|[+-]\d\d:\d\d)?)?$/D', $s, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], ($m[3] ?? '') === '' ? 1 : (int) $m[3]];
            if ($y < 1000 || $mo < 1 || $mo > 12 || $d < 1 || $d > self::monthDays($y, $mo)) {
                throw new CannotCompute(CannotCompute::DATE_TEXT);
            }
            if (($m[4] ?? '') === '') {
                $t = self::dayNumber($y, $mo, $d) * 86400000.0; // 只有日期时浏览器按 0 时区认

                return $this->parts($t)['d'] === $d ? $t : $this->make($y, $mo, $d); // 西半球会落到前一天，改取当地零点
            }
            [$h, $i, $sec] = [(int) $m[4], (int) $m[5], (int) ($m[6] ?? 0)];
            if ($h > 23 || $i > 59 || $sec > 59) {
                throw new CannotCompute(CannotCompute::DATE_TEXT);
            }
            $ms = (int) substr(str_pad($m[7] ?? '', 3, '0'), 0, 3);
            $zone = $m[8] ?? '';
            if ($zone === '') {
                return $this->make($y, $mo, $d, $h, $i, $sec, $ms);
            }
            $off = $zone === 'Z' ? 0 : ($zone[0] === '-' ? -1 : 1) * ((int) substr($zone, 1, 2) * 60 + (int) substr($zone, 4, 2));

            return (self::dayNumber($y, $mo, $d) * 86400 + $h * 3600 + $i * 60 + $sec - $off * 60) * 1000.0 + $ms;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?: +(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/D', $s, $m) === 1) {
            [$y, $mo, $d, $h, $i, $sec] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];
            if ($y >= 1000 && $mo >= 1 && $mo <= 12 && $d >= 1 && $d <= self::monthDays($y, $mo) && $h <= 23 && $i <= 59 && $sec <= 59) {
                return $this->make($y, $mo, $d, $h, $i, $sec);
            }
        }
        throw new CannotCompute(CannotCompute::DATE_TEXT);
    }

    /** 某年某月有几天（不依赖 calendar 扩展） */
    public static function monthDays(int $y, int $m): int
    {
        return $m === 2 ? (($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0 ? 29 : 28) : (in_array($m, [4, 6, 9, 11], true) ? 30 : 31);
    }
}
