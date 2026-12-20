<?php

namespace App\Domain\PlatformSettings;

use App\Billing\Points;
use App\Domain\PlatformContent\ContentException;
use App\Models\AiPlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台后台 Y4（契约 24；A4 C7）：AI 额度 / 限流 / SSE 参数入库。
 *
 * 生效方式：每个 HTTP 请求（全局中间件 ApplyAiPlatformSettings）与每个队列任务开跑前（Queue::before）调 apply()，
 * 把库里的值覆盖到 config('deepseek.*')；业务代码照旧读 config，一行不改。
 *  - 库里没有的键 = env 默认（config/deepseek.php 读出的值），即「env 作默认、回退兼容」；
 *  - 删掉某键（恢复默认）后，常驻 worker 里之前覆盖过的值会被还原成覆盖前的 env 值；
 *  - 读库走缓存 CACHE_TTL 秒，所以页面上写明「最多 30 秒生效」；
 *  - 读库失败 / 表还没建 → 什么都不覆盖（等于全部用 env），绝不因此影响 AI 业务；
 *  - 库里的值读出时再按登记表校验一次上下限，不合法的行忽略并记日志（防有人直接改库写坏）。
 * 点数系数变了要重建 Points 单例（它在构造时读 config）。
 */
final class AiPlatformSettings
{
    public const CACHE_KEY = 'jdy2:ai_platform_settings:v1';

    public const CACHE_TTL = 30;

    /** @var array<string, mixed> 设置键 → 第一次覆盖前的 config 原值（env 默认） */
    private static array $baseline = [];

    /** @var array<string, int|float> 设置键 → 本进程最近一次写进 config 的值 */
    private static array $applied = [];

    /** 读库里的值（已解析、已校验）。失败返回 null（调用方当作「全部用 env」） */
    public static function stored(bool $fresh = false): ?array
    {
        try {
            $load = static function (): array {
                $out = [];
                foreach (DB::table('ai_platform_settings')->get(['key', 'value']) as $row) {
                    [$v, $err] = AiSettingsRegistry::normalize((string) $row->key, (string) $row->value);
                    if ($err !== null) {
                        Log::warning('ai_platform_settings.ignored', ['key' => (string) $row->key, 'error' => $err]);

                        continue;
                    }
                    $out[(string) $row->key] = $v;
                }

                return $out;
            };
            if ($fresh) {
                return $load();
            }

            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, $load);
        } catch (Throwable) {
            return null;
        }
    }

    /** 把库里的值覆盖到 config；任何异常都吞掉（等于用 env） */
    public static function apply(): void
    {
        try {
            $values = self::stored();
            if ($values === null) {
                return;
            }
            self::applyValues($values);
        } catch (Throwable $e) {
            Log::warning('ai_platform_settings.apply_failed', ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string, int|float> $values */
    public static function applyValues(array $values): void
    {
        $changed = false;
        foreach (AiSettingsRegistry::all() as $key => $def) {
            if (array_key_exists($key, $values)) {
                if (! array_key_exists($key, self::$baseline)) {
                    self::$baseline[$key] = self::read($def['path']);
                }
                if (self::read($def['path']) !== $values[$key]) {
                    self::write($def['path'], $values[$key]);
                    $changed = true;
                }
                self::$applied[$key] = $values[$key];
            } elseif (array_key_exists($key, self::$applied)) {
                // 库里删了（恢复默认）：只在 config 仍是我们写进去的值时还原，别人（测试 / 其它代码）改过的不动
                if (self::read($def['path']) === self::$applied[$key]) {
                    self::write($def['path'], self::$baseline[$key] ?? null);
                    $changed = true;
                }
                unset(self::$applied[$key]);
            }
        }
        if ($changed && app()->resolved(Points::class)) {
            app()->forgetInstance(Points::class);
        }
    }

    /** env 默认值（没被覆盖过就是当前 config） */
    public static function envDefault(string $key): mixed
    {
        $def = AiSettingsRegistry::get($key);
        if ($def === null) {
            return null;
        }

        return array_key_exists($key, self::$baseline) && array_key_exists($key, self::$applied)
            ? self::$baseline[$key]
            : self::read($def['path']);
    }

    /** 页面用：分组列表 + 每项的默认 / 库值 / 生效值 / 上下限 / 最近修改 */
    public static function listing(): array
    {
        $rows = [];
        try {
            foreach (AiPlatformSetting::query()->get() as $r) {
                $rows[$r->key] = $r;
            }
        } catch (Throwable) {
            // 表不在：全部显示为默认
        }
        $stored = self::stored(true) ?? [];
        $items = [];
        foreach (AiSettingsRegistry::all() as $key => $def) {
            $default = self::envDefault($key);
            $row = $rows[$key] ?? null;
            $items[] = [
                'key' => $key,
                'group' => $def['group'],
                'label' => $def['label'],
                'help' => $def['help'],
                'env' => $def['env'],
                'type' => $def['type'],
                'min' => $def['min'],
                'max' => $def['max'],
                'allow_zero' => (bool) ($def['allow_zero'] ?? false),
                'unit' => $def['unit'] ?? null,
                'default' => is_numeric($default) ? $default + 0 : $default,
                'value' => $stored[$key] ?? null,
                'effective' => $stored[$key] ?? (is_numeric($default) ? $default + 0 : $default),
                'overridden' => array_key_exists($key, $stored),
                'invalid_row' => $row !== null && ! array_key_exists($key, $stored),
                'updated_at' => $row?->updated_at?->toIso8601String(),
                'updated_by' => $row?->updated_by,
                'updated_by_name' => $row?->updated_by_name,
                'reason' => $row?->reason,
            ];
        }
        $readonly = [];
        foreach (AiSettingsRegistry::readonly() as $key => $def) {
            $v = config($def['path']);
            $readonly[] = ['key' => $key, 'label' => $def['label'], 'env' => $def['env'], 'help' => $def['help'], 'value' => is_bool($v) ? $v : (bool) $v];
        }

        return [
            'groups' => array_map(static fn (string $k, string $v): array => ['key' => $k, 'label' => $v], array_keys(AiSettingsRegistry::GROUPS), AiSettingsRegistry::GROUPS),
            'items' => $items,
            'readonly' => $readonly,
            'cache_ttl' => self::CACHE_TTL,
            'level' => 'L2',
        ];
    }

    /**
     * 校验一批修改（value = null 表示恢复 env 默认）。返回 [规整后的修改, diff]；不合法抛 422。
     *
     * @param  array<string, mixed>  $changes
     * @return array{0: array<string, int|float|null>, 1: list<array{key: string, label: string, kind: string, before: mixed, after: mixed}>}
     */
    public static function validateChanges(array $changes): array
    {
        if ($changes === []) {
            throw new ContentException(422, 'NOTHING_TO_CHANGE', '没有要修改的设置项。');
        }
        if (count($changes) > count(AiSettingsRegistry::all())) {
            throw new ContentException(422, 'SETTINGS_INVALID', '设置项过多。');
        }
        $stored = self::stored(true) ?? [];
        $errors = [];
        $normalized = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (AiSettingsRegistry::get($key) === null) {
                $errors[$key] = '不支持的设置项';

                continue;
            }
            if ($value === null) {
                $normalized[$key] = null;

                continue;
            }
            [$v, $err] = AiSettingsRegistry::normalize($key, $value);
            if ($err !== null) {
                $errors[$key] = $err;

                continue;
            }
            $normalized[$key] = $v;
        }

        // 合并后的生效值上做跨项检查
        $effective = [];
        foreach (AiSettingsRegistry::all() as $key => $def) {
            if (array_key_exists($key, $normalized)) {
                $effective[$key] = $normalized[$key] ?? self::numeric(self::envDefault($key));
            } else {
                $effective[$key] = $stored[$key] ?? self::numeric(self::envDefault($key));
            }
        }
        $errors += AiSettingsRegistry::crossCheck($effective);
        if ($errors !== []) {
            throw new ContentException(422, 'SETTINGS_INVALID', '有设置项不合法：'.implode('；', array_map(static fn ($k, $e) => (AiSettingsRegistry::get($k)['label'] ?? $k).' '.$e, array_keys($errors), $errors)), ['errors' => $errors]);
        }

        $diff = [];
        foreach ($normalized as $key => $v) {
            $before = $stored[$key] ?? null;
            if ($before === $v || ($before !== null && $v !== null && (float) $before === (float) $v)) {
                unset($normalized[$key]);

                continue;
            }
            $def = AiSettingsRegistry::get($key);
            $default = self::numeric(self::envDefault($key));
            $diff[] = [
                'key' => $key,
                'label' => $def['label'],
                'kind' => 'value',
                'before' => $before ?? $default,
                'after' => $v ?? $default,
                'before_source' => $before === null ? 'env' : 'db',
                'after_source' => $v === null ? 'env' : 'db',
            ];
        }
        if ($normalized === []) {
            throw new ContentException(422, 'NOTHING_TO_CHANGE', '提交的值与当前生效值相同，没有改动。');
        }

        return [$normalized, $diff];
    }

    /** @param array<string, int|float|null> $normalized */
    public static function save(array $normalized, string $reason, int $userId, ?string $userName): void
    {
        DB::transaction(function () use ($normalized, $reason, $userId, $userName): void {
            foreach ($normalized as $key => $v) {
                if ($v === null) {
                    AiPlatformSetting::query()->where('key', $key)->delete();

                    continue;
                }
                AiPlatformSetting::query()->updateOrCreate(['key' => $key], [
                    'value' => (string) $v,
                    'reason' => $reason,
                    'updated_by' => $userId > 0 ? $userId : null,
                    'updated_by_name' => $userName,
                ]);
            }
        });
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
        }
        self::apply();
    }

    /** 测试用：清掉进程内的覆盖记录 */
    public static function resetProcessState(): void
    {
        self::$baseline = [];
        self::$applied = [];
    }

    private static function numeric(mixed $v): int|float
    {
        return is_numeric($v) ? $v + 0 : 0;
    }

    /** @param string|array{0: string, 1: string} $path */
    private static function read(string|array $path): mixed
    {
        if (is_array($path)) {
            $arr = (array) config('deepseek.quota.multipliers', []);

            return $arr[$path[1]] ?? null;
        }

        return config($path);
    }

    /** @param string|array{0: string, 1: string} $path */
    private static function write(string|array $path, mixed $value): void
    {
        if (is_array($path)) {
            // 正则里有点号，不能用 config 的点路径；整组取出来改一项再放回（保持原有顺序 = 匹配优先级）
            $arr = (array) config('deepseek.quota.multipliers', []);
            if ($value === null) {
                unset($arr[$path[1]]);
            } else {
                $arr[$path[1]] = $value;
            }
            config(['deepseek.quota.multipliers' => $arr]);

            return;
        }
        config([$path => $value]);
    }
}
