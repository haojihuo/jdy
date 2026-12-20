<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * jdy2 审计修复 Z-083 / Z-085 / Z-113（overlay 新增文件）：数据工厂的几个规模与口径限制，
 * 由 CleanFormulaEvaluator、FlowScheduleService 上的锚点调用。
 * 上限来自 config('jdy2_df.*')（Jdy2DataFactoryGuardServiceProvider 从 .env 读）；Provider 没注册时用这里的缺省值。
 */
final class Jdy2DataFactoryLimits
{
    /** @var array<string, true> 已经检查通过的公式（同一个公式会对每一行求值，不能每行都重新扫一遍） */
    private static array $checkedFormulas = [];

    /**
     * Z-083：公式求值器是手写的递归下降，每层递归都会把整串再扫一遍；
     * 不限长度和括号深度的话，一个超长或深层嵌套的公式就能让进程栈溢出或长时间占满 CPU。
     */
    public static function assertFormulaWithinLimits(string $expr): void
    {
        $key = md5($expr);
        if (isset(self::$checkedFormulas[$key])) {
            return;
        }

        $maxLength = (int) config('jdy2_df.formula_max_length', 4000);
        if (strlen($expr) > $maxLength) {
            throw new RuntimeException("公式过长（上限 {$maxLength} 个字符），请拆成多个计算字段");
        }
        $maxDepth = (int) config('jdy2_df.formula_max_depth', 32);
        $depth = 0;
        $length = strlen($expr);
        for ($i = 0; $i < $length; $i++) {
            $ch = $expr[$i];
            if ($ch === '(') {
                if (++$depth > $maxDepth) {
                    throw new RuntimeException("公式括号嵌套过深（上限 {$maxDepth} 层），请拆成多个计算字段");
                }
            } elseif ($ch === ')' && $depth > 0) {
                $depth--;
            }
        }

        if (count(self::$checkedFormulas) > 2000) {
            self::$checkedFormulas = [];
        }
        self::$checkedFormulas[$key] = true;
    }

    /** Z-085：定时刷新的最小间隔（分钟）。每次刷新是一次全量重算，放任每分钟一次会把 php-fpm 占满。 */
    public static function minScheduleMinutes(): int
    {
        return max(1, (int) config('jdy2_df.schedule_min_minutes', 5));
    }

    /**
     * Z-085：保存定时时校验自定义 cron。上游只认「* / N 开头」这一种写法，其它字符串一律当每小时，
     * 界面上填什么都能存；这里要求是合法的五段式表达式，并且间隔不小于最小间隔。
     */
    public static function assertCronAllowed(?string $preset, ?string $cron): void
    {
        $cron = trim((string) $cron);
        if (trim((string) $preset) !== 'custom' || $cron === '') {
            return;
        }

        $fields = preg_split('/\s+/', $cron) ?: [];
        $valid = count($fields) === 5 && preg_match('/^[0-9A-Za-z\*\/,\-\?]+(\s+[0-9A-Za-z\*\/,\-\?]+){4}$/', $cron) === 1;
        if ($valid && class_exists(\Cron\CronExpression::class)) {
            $valid = \Cron\CronExpression::isValidExpression($cron);
        }
        if (! $valid) {
            throw ValidationException::withMessages(['cron_expression' => 'Cron 表达式格式不正确（需要「分 时 日 月 周」五段）']);
        }

        $min = self::minScheduleMinutes();
        $minute = $fields[0];
        $tooFrequent = false;
        if ($minute === '*') {
            $tooFrequent = $min > 1;
        } elseif (preg_match('#^\*/(\d+)$#', $minute, $m) === 1) {
            $tooFrequent = (int) $m[1] < $min;
        } elseif (str_contains($minute, ',') || str_contains($minute, '-')) {
            // 分钟位是列表 / 区间：按列出的分钟数估算，一小时内触发次数不能超过 60 / 最小间隔
            $tooFrequent = self::minuteFieldCount($minute) > intdiv(60, $min);
        }
        if ($tooFrequent) {
            throw ValidationException::withMessages(['cron_expression' => "更新频率太高，最小间隔为 {$min} 分钟"]);
        }
    }

    /**
     * 自定义 cron 的下一次执行时间（上游对「* / N」以外的写法一律按每小时算，与界面不符）。
     * 表达式按业务时区理解（用户写「0 2 * * *」指的是北京时间 2 点）；解析不了就退回上游的每小时。
     * 无论表达式怎么写，下一次都不早于「现在 + 最小间隔」（兜住修复前存进库里的高频表达式）。
     */
    public static function nextCronRun(?string $cron, Carbon $from): Carbon
    {
        $earliest = $from->copy()->addMinutes(self::minScheduleMinutes());
        $cron = trim((string) $cron);
        try {
            if ($cron !== '' && class_exists(\Cron\CronExpression::class) && \Cron\CronExpression::isValidExpression($cron)) {
                $tz = self::businessTimezone();
                $next = (new \Cron\CronExpression($cron))->getNextRunDate($from->copy()->setTimezone($tz)->toDateTime(), 0, false, $tz);
                $nextCarbon = Carbon::instance($next)->setTimezone($from->getTimezone());

                return $nextCarbon->lessThan($earliest) ? $earliest : $nextCarbon;
            }
        } catch (\Throwable) {
            // 解析失败按上游原行为
        }

        return $from->copy()->addHour();
    }

    /** Z-113：公式里的 NOW() 按业务时区取（服务的 APP_TIMEZONE 是 UTC，直接 date() 会比北京时间慢 8 小时）。 */
    public static function businessNow(): string
    {
        try {
            return Carbon::now(self::businessTimezone())->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return date('Y-m-d H:i:s');
        }
    }

    private static function businessTimezone(): string
    {
        $tz = trim((string) config('jdy2_df.business_timezone', 'Asia/Shanghai'));

        return $tz !== '' && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Asia/Shanghai';
    }

    private static function minuteFieldCount(string $field): int
    {
        $count = 0;
        foreach (explode(',', $field) as $part) {
            if (preg_match('/^(\d+)-(\d+)(\/(\d+))?$/', $part, $m) === 1) {
                $step = max(1, (int) ($m[4] ?? 1));
                $count += intdiv(max(0, (int) $m[2] - (int) $m[1]), $step) + 1;
            } else {
                $count++;
            }
        }

        return $count;
    }
}
