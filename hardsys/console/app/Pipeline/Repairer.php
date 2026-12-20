<?php

namespace App\Pipeline;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsPmSession;
use App\Pm\Llm;

/**
 * 回修：自检某项失败 → 只把报错 + 点到的文件（≤ max_files）+ 对应侧的精确签名喂给模型，要求输出修正后的完整文件。
 * 模型逐级升级：第 1 轮 repair 阶段 primary（deepseek-flash），之后按 stages.repair.escalate（kimi-k2.7-code-highspeed → glm-5.3）。
 * routes/business.php 由程序按规格生成，模型不许改（缺方法就去补控制器）。
 */
final class Repairer
{
    private const MAX_FILES = 6;

    public function __construct(private readonly Llm $llm, private readonly PipelineFiles $files) {}

    /**
     * @param  list<array{name: string, label: string, detail: string, files: list<string>}>  $failures
     * @param  array<string, mixed>  $spec
     * @return array{files: list<string>, model: string, error: ?string}
     */
    public function repair(HsPmSession $s, string $root, array $spec, array $failures, int $round): array
    {
        $targets = [];
        foreach ($failures as $f) {
            foreach ($f['files'] as $rel) {
                $rel = PipelineFiles::clean($rel);
                if ($rel !== null && $rel !== 'routes/business.php' && $this->files->mayWrite($rel) && is_file("{$root}/{$rel}")) {
                    $targets[$rel] = true;
                }
            }
        }
        $targets = array_slice(array_keys($targets), 0, self::MAX_FILES);
        if ($targets === []) {
            // 报错没点到具体文件：按失败项猜范围
            $targets = $this->guess($root, $failures);
        }
        if ($targets === []) {
            return ['files' => [], 'model' => '-', 'error' => '报错里没有可修的业务文件'];
        }
        $isFrontend = (bool) array_filter($targets, fn (string $f): bool => str_starts_with($f, 'web/'));
        $isBackend = (bool) array_filter($targets, fn (string $f): bool => ! str_starts_with($f, 'web/'));
        $sys = "你是津点云「写死系统」的回修工程师。下面是自检报错与相关文件，请修到报错消失。只输出 JSON：{\"files\":[{\"path\":\"相对工作区根的路径\",\"content\":\"修正后的完整文件内容\"}]}，不要解释。\n"
            ."规则：只改必要的地方、保持其它功能不变；可以新增文件但只能在允许的位置；routes/business.php 与 src/hs/**、app/Hs/** 等 base-kit 文件不许改（报错指向它们时改你这边的用法；路由缺方法就在控制器里补方法）；不要留 TODO / console.log / dd()。\n\n";
        if ($isBackend) {
            $sys .= "## 后端约定\n".BackendWriter::system()."\n\n";
        }
        if ($isFrontend) {
            $sys .= "## 前端约定\n".FrontendWriter::system()."\n";
        }
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $problem = '';
        foreach ($failures as $f) {
            $problem .= "\n### {$f['label']}（{$f['name']}）\n{$f['detail']}\n";
        }
        $current = '';
        foreach ($targets as $rel) {
            $c = (string) PipelineFiles::read($root, $rel);
            $current .= "\n\n### {$rel}\n```\n".mb_substr($c, 0, 24000)."\n```";
        }
        $user = "## 系统\n{$spec['system']['name']}\n\n## 代码规格（节选：实体 / 接口 / 权限点）\n".$json([
            'entities' => array_map(fn (array $e): array => array_intersect_key($e, array_flip(['key', 'table', 'model', 'controller', 'route_prefix', 'fields', 'state_machine', 'endpoints'])), (array) $spec['entities']),
            'permissions' => array_column((array) $spec['permissions'], 'key'),
        ])."\n\n## 自检报错{$problem}\n## 当前文件{$current}\n\n请输出修正后的文件（完整内容）。";
        $req = ChatRequest::of([ChatMessage::system($sys), ChatMessage::user($user)])->with(['maxTokens' => max(8000, (int) config('hardsys.pipeline.unit_max_tokens', 32000)), 'effort' => 'high']);

        $stageCfg = (array) config('models.stages.repair', []);
        $escalate = array_values((array) ($stageCfg['escalate'] ?? []));
        $model = $round <= 1 ? (string) ($stageCfg['primary'] ?? 'primary') : (string) ($escalate[$round - 2] ?? end($escalate) ?: ($stageCfg['primary'] ?? 'primary'));
        try {
            $j = $round <= 1 || ! isset($escalate[$round - 2])
                ? $this->llm->json($s, 'repair', $req, 'primary', "repair:{$round}")
                : $this->llm->jsonWith($s, $model, 'repair', $req, "repair:{$round}");
        } catch (\Throwable $e) {
            return ['files' => [], 'model' => $model, 'error' => mb_substr($e->getMessage(), 0, 500)];
        }
        $written = [];
        $skipped = [];
        foreach ((array) ($j['files'] ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! is_string($f['content'] ?? null)) {
                continue;
            }
            $rel = PipelineFiles::clean($f['path']);
            if ($rel !== null && str_starts_with($rel, 'src/')) {
                $rel = 'web/'.$rel;
            }
            if ($rel === null || $rel === 'routes/business.php' || ! $this->files->mayWrite($rel) || strlen($f['content']) > 300_000) {
                $skipped[] = (string) $f['path'];

                continue;
            }
            $written[] = $this->files->write($root, $rel, $f['content']);
        }
        if ($written === []) {
            return ['files' => [], 'model' => $model, 'error' => '模型没有输出可写文件'.($skipped !== [] ? '；被拒绝：'.implode(', ', $skipped) : '')];
        }

        return ['files' => $written, 'model' => $model, 'error' => null];
    }

    /** @param list<array{name: string, label: string, detail: string, files: list<string>}> $failures  @return list<string> */
    private function guess(string $root, array $failures): array
    {
        $names = array_column($failures, 'name');
        $globs = [];
        if (array_intersect($names, ['php', 'routes', 'phpunit', 'smoke'])) {
            $globs[] = 'app/Http/Controllers/Biz/*.php';
        }
        if (array_intersect($names, ['tsc', 'vite'])) {
            $globs[] = 'web/src/pages/*.vue';
        }
        $out = [];
        foreach ($globs as $g) {
            foreach (glob("{$root}/{$g}") ?: [] as $abs) {
                $out[] = str_replace('\\', '/', substr($abs, strlen($root) + 1));
            }
        }

        return array_slice($out, 0, self::MAX_FILES);
    }
}
