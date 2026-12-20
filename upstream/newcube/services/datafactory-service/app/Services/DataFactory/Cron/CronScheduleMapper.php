<?php

namespace App\Services\DataFactory\Cron;

use Illuminate\Validation\ValidationException;

/**
 * Map data-factory schedule presets / 5-field cron to timingtask fields.
 * Remote API expects plain numbers (e.g. minute=5), not cron step syntax (star/5).
 * week: 1=Monday ... 7=Sunday; star = any.
 */
final class CronScheduleMapper
{
    public const TYPE_CYCLE = "\u{5468}\u{671f}";

    public const TYPE_TIMED = "\u{5b9a}\u{65f6}";

    public const STATUS_ENABLED = "\u{542f}\u{7528}";

    public const STATUS_DISABLED = "\u{505c}\u{7528}";

    /**
     * @return array{type: string, month: string, day: string, hour: string, minute: string, week: string}
     */
    public function map(?string $preset, ?string $cron): array
    {
        $preset = $preset !== null ? trim($preset) : '';
        $cron = $cron !== null ? trim($cron) : '';

        return match ($preset) {
            'every_5m' => $this->fields(self::TYPE_CYCLE, '*', '*', '*', '5', '*'),
            'every_10m' => $this->fields(self::TYPE_CYCLE, '*', '*', '*', '10', '*'),
            'every_30m' => $this->fields(self::TYPE_CYCLE, '*', '*', '*', '30', '*'),
            'hourly' => $this->fields(self::TYPE_CYCLE, '*', '*', '*', '0', '*'),
            'daily_1' => $this->fields(self::TYPE_TIMED, '*', '*', '1', '0', '*'),
            'daily_2' => $this->fields(self::TYPE_TIMED, '*', '*', '2', '0', '*'),
            'weekly_mon_1' => $this->fields(self::TYPE_TIMED, '*', '*', '1', '0', '1'),
            'custom' => $this->mapCustomCron($cron),
            default => throw ValidationException::withMessages([
                'preset_key' => "\u{65e0}\u{6cd5}\u{5c06}\u{66f4}\u{65b0}\u{9891}\u{7387}\u{540c}\u{6b65}\u{5230}\u{5b9a}\u{65f6}\u{670d}\u{52a1}\u{5668}",
            ]),
        };
    }

    /**
     * When disabling a previously unsupported expression, still push a harmless cycle so status=disabled applies.
     *
     * @return array{type: string, month: string, day: string, hour: string, minute: string, week: string}
     */
    public function fallbackDisabled(): array
    {
        return $this->fields(self::TYPE_CYCLE, '*', '*', '*', '0', '*');
    }

    /**
     * @return array{type: string, month: string, day: string, hour: string, minute: string, week: string}
     */
    public function mapForSync(?string $preset, ?string $cron, bool $enabled): array
    {
        try {
            return $this->map($preset, $cron);
        } catch (ValidationException $e) {
            if ($enabled) {
                throw $e;
            }

            return $this->fallbackDisabled();
        }
    }

    /**
     * @return array{type: string, month: string, day: string, hour: string, minute: string, week: string}
     */
    private function mapCustomCron(string $cron): array
    {
        if ($cron === '') {
            throw ValidationException::withMessages([
                'cron_expression' => "\u{8bf7}\u{586b}\u{5199} Cron \u{8868}\u{8fbe}\u{5f0f}",
            ]);
        }

        $parts = preg_split('/\s+/', $cron) ?: [];
        if (count($parts) !== 5) {
            throw ValidationException::withMessages([
                'cron_expression' => "\u{81ea}\u{5b9a}\u{4e49} Cron \u{9700}\u{4e3a} 5 \u{6bb5}\u{ff08}\u{5206} \u{65f6} \u{65e5} \u{6708} \u{661f}\u{671f}\u{ff09}",
            ]);
        }

        [$minute, $hour, $day, $month, $weekday] = $parts;
        $minute = $this->normalizeField($minute);
        $hour = $this->normalizeField($hour);
        $day = $this->normalizeField($day);
        $month = $this->normalizeField($month);
        $week = $this->normalizeWeek($weekday);

        $type = $this->isSingleNumber($hour) && $this->isSingleNumber($minute)
            ? self::TYPE_TIMED
            : self::TYPE_CYCLE;

        return $this->fields($type, $month, $day, $hour, $minute, $week);
    }

    /**
     * Convert star/n steps to n; keep star and plain numbers.
     */
    private function normalizeField(string $value): string
    {
        $value = trim($value);
        if ($value === '*' || $value === '?') {
            return '*';
        }
        if (preg_match('/^\*\/(\d+)$/', $value, $m)) {
            return $m[1];
        }
        if ($this->isSingleNumber($value)) {
            return $value;
        }

        throw ValidationException::withMessages([
            'cron_expression' => "\u{81ea}\u{5b9a}\u{4e49} Cron \u{4ec5}\u{652f}\u{6301} *\u{3001}\u{6570}\u{5b57}\u{6216} */n",
        ]);
    }

    private function normalizeWeek(string $weekday): string
    {
        $weekday = trim($weekday);
        if ($weekday === '*' || $weekday === '?') {
            return '*';
        }
        if (preg_match('/^\*\/(\d+)$/', $weekday, $m)) {
            return $m[1];
        }
        // cron 0=Sunday -> remote 7=Sunday; 1-6 stay Mon-Sat
        if ($weekday === '0') {
            return '7';
        }
        if ($this->isSingleNumber($weekday) && (int) $weekday >= 1 && (int) $weekday <= 7) {
            return $weekday;
        }

        throw ValidationException::withMessages([
            'cron_expression' => "\u{661f}\u{671f}\u{5b57}\u{6bb5}\u{4ec5}\u{652f}\u{6301} * \u{6216} 0-7",
        ]);
    }

    private function isSingleNumber(string $value): bool
    {
        return (bool) preg_match('/^\d+$/', $value);
    }

    /**
     * @return array{type: string, month: string, day: string, hour: string, minute: string, week: string}
     */
    private function fields(string $type, string $month, string $day, string $hour, string $minute, string $week): array
    {
        return [
            'type' => $type,
            'month' => $month,
            'day' => $day,
            'hour' => $hour,
            'minute' => $minute,
            'week' => $week,
        ];
    }
}
