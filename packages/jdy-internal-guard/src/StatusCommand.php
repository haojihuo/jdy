<?php

declare(strict_types=1);

namespace Jdy2\InternalGuard;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

/**
 * 看这个服务现在是哪一档、口令配了没有、哪些接口不要口令。只报「有 / 没有」，不打印口令。
 * 退出码 1 = 服务没登记，或主口令（default 那几把）没配：这时切到拦截档，正常业务会全部被拒。
 * 统计、客户运维、市场这类接口另有专用口令，对应的服务没装时就是空的；它们各自的检查在口令为空时本来就拒绝，所以只列出来，不算失败。
 */
final class StatusCommand extends Command
{
    protected $signature = 'jdy2:internal-guard {--json : 输出 JSON} {--routes : 列出白名单里的接口}';

    protected $description = '内部口令检查：当前档位、口令是否配好、白名单';

    public function handle(): int
    {
        $spec = InternalGuard::spec();
        $tokens = [];
        foreach ($spec['tokens'] ?? [] as $name => $token) {
            $set = array_filter(array_slice($token, 1), static fn ($key) => is_string($v = config($key)) && trim($v) !== '');
            $tokens[$name] = ['header' => $token[0], 'configured' => $set !== []];
        }
        $public = [];
        $protected = 0;
        $dead = [];
        $optional = [];
        $main = array_filter(array_map(static fn ($n) => $tokens[$n]['configured'] ?? false, $spec['default'] ?? [])) !== [];
        $defaultKeys = array_merge(...array_map(static fn ($n) => array_slice($spec['tokens'][$n], 1), $spec['default'] ?? []) ?: [[]]);
        foreach (Route::getRoutes() as $route) {
            $label = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
            if (($why = InternalGuard::publicReason($route, $spec)) !== null) {
                $public[$label] = $why;

                continue;
            }
            $protected++;
            $cred = InternalGuard::credentials($route, $spec);
            $ok = array_filter($cred, static fn ($c) => is_string($v = config($c[1])) && trim($v) !== '');
            if ($ok === []) {
                array_intersect(array_column($cred, 1), $defaultKeys) !== [] ? $dead[] = $label : $optional[] = $label;
            }
        }
        $out = [
            'service' => InternalGuard::service(), 'registered' => $spec !== [], 'mode' => InternalGuard::mode(),
            'tokens' => $tokens, 'protected' => $protected, 'public' => count($public), 'no_token_routes' => $dead, 'feature_off_routes' => $optional,
        ] + ($this->option('routes') ? ['public_routes' => $public] : []);

        if ($this->option('json')) {
            $this->line((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $label = ['off' => '关', 'log' => '只记录', 'enforce' => '拦截'][$out['mode']];
            $this->line($out['service'].'：'.($out['registered'] ? $label : '没有登记').'，要口令的接口 '.$protected.' 个，白名单 '.count($public).' 个');
            foreach ($tokens as $name => $t) {
                $this->line('  口令 '.$name.'（'.$t['header'].'）：'.($t['configured'] ? '已配' : '没配'));
            }
            foreach ($this->option('routes') ? $public : [] as $route => $why) {
                $this->line('  公开 '.$route.' —— '.$why);
            }
            if ($dead !== []) {
                $this->warn('  主口令没配：拦截档下会全部拒绝的接口 '.count($dead).' 个');
            }
            if ($optional !== []) {
                $this->line('  专用口令没配（对应功能没装就是正常的，这些接口现在也调不通）'.count($optional).' 个');
            }
            foreach ($this->option('routes') ? array_merge($dead, $optional) : [] as $route) {
                $this->line('    '.$route);
            }
        }

        return $spec === [] || ! $main ? self::FAILURE : self::SUCCESS;
    }
}
