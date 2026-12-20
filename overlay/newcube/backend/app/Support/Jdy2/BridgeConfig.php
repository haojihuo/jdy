<?php

namespace App\Support\Jdy2;

use Illuminate\Contracts\Foundation\Application;

/**
 * 把 config/jdy2_bridge.php 里的值并进 config('atomic.*')（overlay 新增文件）。
 *
 * 各 Bridge Provider 原来在 register() 里直接 env()，config:cache 之后取不到 .env 的值。
 * 现在 env() 只出现在配置文件里，Provider 调这里做合并；读 config('atomic.xxx') 的代码都不用动。
 * $defaults 是「配置文件没叠上」时的兜底（与配置文件里的缺省值相同），正常情况下用不到。
 */
final class BridgeConfig
{
    /** @param array<string, mixed> $defaults atomic 下的键名 => 兜底缺省值 */
    public static function mergeIntoAtomic(Application $app, array $defaults): void
    {
        $config = $app['config'];
        $atomic = $config->get('atomic', []);
        if (! is_array($atomic)) {
            $atomic = [];
        }
        foreach ($defaults as $key => $default) {
            $atomic[$key] = $config->get('jdy2_bridge.'.$key, $default);
        }
        $config->set('atomic', $atomic);
    }
}
