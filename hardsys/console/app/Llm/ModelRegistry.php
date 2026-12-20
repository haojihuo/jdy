<?php

namespace App\Llm;

use InvalidArgumentException;

/**
 * 读 config/models.php：模型能力、厂商接入、阶段路由。
 */
final class ModelRegistry
{
    /** @var array<string, mixed> */
    private array $cfg;

    public function __construct(?array $cfg = null)
    {
        $this->cfg = $cfg ?? (array) config('models');
    }

    public function spec(string $model): ModelSpec
    {
        $m = $this->cfg['models'][$model] ?? null;
        if ($m === null) {
            throw new InvalidArgumentException("未知模型：{$model}（config/models.php 里没有声明）");
        }

        return ModelSpec::fromConfig($model, $m);
    }

    public function hasModel(string $model): bool
    {
        return isset($this->cfg['models'][$model]);
    }

    /** @return list<string> */
    public function models(bool $onlyEnabled = true): array
    {
        $out = [];
        foreach ($this->cfg['models'] as $id => $m) {
            if ($onlyEnabled && ! ($m['enabled'] ?? true)) {
                continue;
            }
            $out[] = (string) $id;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function provider(string $name): array
    {
        $p = $this->cfg['providers'][$name] ?? null;
        if ($p === null) {
            throw new InvalidArgumentException("未知厂商：{$name}");
        }

        return $p;
    }

    /** 厂商密钥：purpose = research | pipeline，缺了回落到另一把；都没有返回 null。 */
    public function apiKey(string $provider, string $purpose = 'pipeline'): ?string
    {
        $keys = (array) ($this->provider($provider)['keys'] ?? []);
        $k = $keys[$purpose] ?? null;
        if (! is_string($k) || $k === '') {
            foreach ($keys as $alt) {
                if (is_string($alt) && $alt !== '') {
                    return $alt;
                }
            }

            return null;
        }

        return $k;
    }

    public function providerConfigured(string $provider): bool
    {
        return $this->apiKey($provider) !== null;
    }

    /** @return array<string, mixed> */
    public function stage(string $stage): array
    {
        $s = $this->cfg['stages'][$stage] ?? null;
        if ($s === null) {
            throw new InvalidArgumentException("未知阶段：{$stage}（config/models.php stages）");
        }

        return $s;
    }

    /** @return list<string> */
    public function stages(): array
    {
        return array_map('strval', array_keys($this->cfg['stages']));
    }

    /**
     * 某阶段、某角色的候选模型顺序：role 的模型在前，之后是 fallback / escalate（去重、只保留已声明且启用、厂商已配密钥的）。
     *
     * @return list<string>
     */
    public function candidates(string $stage, string $role = 'primary', bool $requireVision = false): array
    {
        $s = $this->stage($stage);
        $ordered = [];
        if (isset($s[$role])) {
            $ordered[] = (string) $s[$role];
        } elseif ($role !== 'primary' && isset($s['primary'])) {
            // 没配 reviewer / arbiter 的阶段：退回 primary，但换一家厂商优先（见 pickDifferentProvider）
            $ordered[] = (string) $s['primary'];
        }
        foreach (['fallback', 'escalate'] as $k) {
            foreach ((array) ($s[$k] ?? []) as $m) {
                $ordered[] = (string) $m;
            }
        }
        if ($role === 'primary') {
            // primary 及其备选全挂时，reviewer / arbiter（都是别家厂商）也可顶上
            foreach (['reviewer', 'arbiter'] as $k) {
                if (isset($s[$k])) {
                    $ordered[] = (string) $s[$k];
                }
            }
        }

        $out = [];
        foreach (array_values(array_unique($ordered)) as $m) {
            if (! $this->hasModel($m)) {
                continue;
            }
            $spec = $this->spec($m);
            if (! $spec->enabled || ! $this->providerConfigured($spec->provider)) {
                continue;
            }
            if ($requireVision && ! $spec->vision) {
                continue;
            }
            $out[] = $m;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function http(): array
    {
        return (array) ($this->cfg['http'] ?? []);
    }
}
