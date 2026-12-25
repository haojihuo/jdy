<?php

namespace App\Extensions;

use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;

/** 定义的指纹：试跑、发布时比对用。只看会影响结果的部分，改名称、图标、说明不变 */
final class Fingerprint
{
    private const KEYS = ['inputs', 'outputs', 'logic', 'dynamic_outputs', 'personal_data'];

    /**
     * @param  array<string, mixed>  $definition
     *
     * @throws ToolDefinitionException
     */
    public static function of(array $definition): string
    {
        return self::hash(self::plain($definition));
    }

    /**
     * 跑起来有没有差别：写法不同、结果一样的算一样。随机度没写的，写成现在真正会用的数，平台默认值以后改了也认得出来。
     *
     * 只放过四样：随机度没写和写的就是默认值、空的默认值、大模型方式里留着的证照类型、工作流方框的位置。别的一个字不同就是不同。
     *
     * @param  array<string, mixed>  $definition
     *
     * @throws ToolDefinitionException
     */
    public static function settled(array $definition): string
    {
        return self::hash(self::settle(self::plain($definition)));
    }

    /**
     * 以前的试跑只记了 of() 那一种：随机度写上、不写，两种写法都算出来给它比。写的不是默认值时只有一种。
     *
     * @param  array<string, mixed>  $definition
     * @return list<string>
     *
     * @throws ToolDefinitionException
     */
    public static function spellings(array $definition): array
    {
        $plain = self::plain($definition);
        $all = [self::hash($plain)];
        $logic = (array) ($plain['logic'] ?? []);
        if (in_array($logic['mode'] ?? '', ['prompt', 'ocr'], true) && (float) ($logic['temperature'] ?? self::temperature()) === self::temperature()) {
            $all[] = self::hash(['logic' => ['temperature' => self::temperature()] + $logic] + $plain);
            unset($logic['temperature']);
            $all[] = self::hash(['logic' => $logic] + $plain);
        }

        return array_values(array_unique($all));
    }

    /** @return array<string, mixed> */
    private static function plain(array $definition): array
    {
        // toArray 里空配置可能是对象，过一遍 JSON 变回纯数组再排序，两条路算出来才一样
        $json = json_encode(ToolDefinition::fromArray($definition)->toArray(), JSON_THROW_ON_ERROR);
        $plain = (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $pick = [];
        foreach (self::KEYS as $k) {
            $pick[$k] = $plain[$k] ?? null;
        }

        return $pick;
    }

    private static function hash(array $pick): string
    {
        return hash('sha256', json_encode(self::sorted($pick), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** 没写随机度时真正用的数，和 ModelRouter 取的是同一处 */
    private static function temperature(): float
    {
        return (float) config('tools.temperature', 0.1);
    }

    private static function settle(array $plain): array
    {
        foreach (['inputs', 'outputs'] as $side) {
            $plain[$side] = self::withoutEmptyDefaults((array) ($plain[$side] ?? []));
        }
        $logic = (array) ($plain['logic'] ?? []);
        if (in_array($logic['mode'] ?? '', ['prompt', 'ocr'], true)) {
            $logic = self::settleModel($logic);
        }
        foreach ((array) ($logic['workflow']['nodes'] ?? []) as $i => $node) {
            unset($node['pos']);
            if (($node['type'] ?? '') === 'llm') {
                $node['config'] = self::settleModel(['mode' => 'prompt'] + (array) ($node['config'] ?? []));
                $node['outputs'] = self::withoutEmptyDefaults((array) ($node['outputs'] ?? []));
            }
            $logic['workflow']['nodes'][$i] = $node;
        }

        return ['logic' => $logic] + $plain;
    }

    private static function settleModel(array $logic): array
    {
        $logic['temperature'] = (float) ($logic['temperature'] ?? self::temperature());
        if ($logic['mode'] === 'prompt') {
            unset($logic['ocr_template']);
        }

        return $logic;
    }

    /** 默认值是空的，运行时和没填一样 */
    private static function withoutEmptyDefaults(array $params): array
    {
        foreach ($params as $i => $p) {
            if (in_array($p['default'] ?? null, [null, '', []], true)) {
                unset($params[$i]['default']);
            }
            if (is_array($p['item'] ?? null)) {
                $params[$i]['item'] = self::withoutEmptyDefaults($p['item']);
            }
        }

        return $params;
    }

    private static function sorted(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map(self::sorted(...), $v);
    }
}
