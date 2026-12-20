<?php

namespace App\Pipeline;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsPmSession;
use App\Pm\Llm;
use App\Proto\ProtoFiles;
use App\Proto\ProtoLint;
use RuntimeException;
use Throwable;

/**
 * 前端代码：把评审通过的原型页（'@/proto/data' 假数据）改成真页面（'@/hs' 的 api 调后端），每页一次调用，
 * 保留页面结构与样式；router.ts 由程序按规格生成。模型只能写 web/src/pages/**、web/src/components/**。
 */
final class FrontendWriter
{
    public function __construct(private readonly Llm $llm, private readonly ParallelRunner $parallel) {}

    /**
     * @param  array<string, mixed>  $spec  代码规格
     * @param  array<string, mixed>  $proto  原型规格
     * @param  array<string, list<string>>  $protoFiles  页 key → 原型里这页的文件（相对原型 web 根）
     * @param  list<string>|null  $only
     * @return array<string, array{files: list<string>, error: ?string}>
     */
    public function pages(HsPmSession $s, string $root, string $protoWeb, array $spec, array $proto, array $protoFiles, ?array $only = null, ?callable $onPage = null): array
    {
        $pages = array_values(array_filter((array) $proto['pages'], fn (array $p): bool => $only === null || in_array($p['key'], $only, true)));
        $sessionId = $s->id;
        $tasks = [];
        foreach ($pages as $p) {
            $pf = $protoFiles[$p['key']] ?? [$p['file']];
            $tasks[$p['key']] = static function () use ($sessionId, $root, $protoWeb, $spec, $proto, $p, $pf): array {
                try {
                    $sess = HsPmSession::query()->findOrFail($sessionId);

                    return app(FrontendWriter::class)->onePage($sess, $root, $protoWeb, $spec, $proto, $p, $pf);
                } catch (Throwable $e) {
                    return ['files' => [], 'error' => mb_substr($e->getMessage(), 0, 500)];
                }
            };
        }
        $byKey = [];
        foreach ($pages as $p) {
            $byKey[$p['key']] = $p;
        }
        $results = $this->parallel->run($tasks, fn (string $key): array => $this->onePage($s, $root, $protoWeb, $spec, $proto, $byKey[$key], $protoFiles[$key] ?? [$byKey[$key]['file']]), $onPage);
        $s->refresh();

        return $results;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $proto
     * @param  array<string, mixed>  $page
     * @param  list<string>  $protoPageFiles
     * @return array{files: list<string>, error: ?string}
     */
    public function onePage(HsPmSession $s, string $root, string $protoWeb, array $spec, array $proto, array $page, array $protoPageFiles): array
    {
        try {
            $req = ChatRequest::of([ChatMessage::system(self::system()), ChatMessage::user($this->user($spec, $proto, $page, $protoWeb, $protoPageFiles))])->with(BackendWriter::opts());
            $j = $this->llm->json($s, 'frontend_code', $req, 'primary', 'frontend:'.$page['key']);

            return ['files' => $this->writeModelFiles($root, $page, $j), 'error' => null];
        } catch (Throwable $e) {
            return ['files' => [], 'error' => mb_substr($e->getMessage(), 0, 500)];
        }
    }

    /** 程序写 web/src/router.ts（与原型同构，meta.permission 守卫）。 @param array<string, mixed> $proto  @return list<string> */
    public function scaffold(string $root, array $proto, PipelineFiles $files): array
    {
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $routes = '';
        foreach ((array) $proto['pages'] as $p) {
            $meta = $p['permission'] ? ", meta: { permission: '{$p['permission']}', title: ".$json($p['title']).' }' : ', meta: { title: '.$json($p['title']).' }';
            $routes .= "  { path: '{$p['path']}', name: '{$p['key']}', component: () => import('./".substr($p['file'], 4)."'){$meta} },\n";
        }
        $first = $proto['menus'][0]['path'] ?? $proto['pages'][0]['path'];
        $ts = <<<TS
/** 路由（程序按代码规格生成）：hash 模式；meta.permission 对应 hardsys.json permissions[].key，没权限回第一个能进的菜单。 */
import { createRouter, createWebHashHistory, type RouteRecordRaw } from 'vue-router';
import { useHsStore } from './hs';

export const routes: RouteRecordRaw[] = [
  { path: '/', redirect: '{$first}' },
{$routes}  { path: '/403', name: 'forbidden', component: () => import('./pages/Forbidden.vue') },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({ history: createWebHashHistory(), routes });

router.beforeEach((to) => {
  const need = to.meta.permission as string | undefined;
  if (!need) return true;
  const store = useHsStore();
  if (need.split('|').some((p) => store.can(p))) return true;
  const fallback = store.menus[0]?.path;
  return fallback && fallback !== to.path ? fallback : { name: 'forbidden', query: { need } };
});

TS;

        return [$files->write($root, 'web/src/router.ts', $ts)];
    }

    /**
     * 前端静态红线：沿用 ProtoLint（去掉 no-api），加 no-proto-import。
     *
     * @param  list<string>  $files  相对 web 根
     * @return array{ok: bool, errors: list<array{file: string, line: int, rule: string, text: string}>}
     */
    public static function lint(string $webDir, array $files, ?string $pageFile = null): array
    {
        $lint = new ProtoLint;
        $errors = [];
        foreach (array_unique($files) as $rel) {
            if (! ProtoFiles::modelMayWrite($rel)) {
                continue;
            }
            $content = ProtoFiles::read($webDir, $rel);
            if ($content === null) {
                $errors[] = ['file' => $rel, 'line' => 0, 'rule' => 'missing', 'text' => '文件不存在'];

                continue;
            }
            foreach ($lint->checkContent($rel, $content, $rel === $pageFile) as $e) {
                if ($e['rule'] !== 'no-api') {
                    $errors[] = $e;
                }
            }
            if (preg_match('#[\'"]@/proto(/|[\'"])#', $content, $m, PREG_OFFSET_CAPTURE)) {
                $errors[] = ['file' => $rel, 'line' => substr_count(substr($content, 0, $m[0][1]), "\n") + 1, 'rule' => 'no-proto-import', 'text' => '真页面不能再引用 @/proto/*，数据必须经 @/hs 的 api 调后端'];
            }
        }

        return ['ok' => $errors === [], 'errors' => array_slice($errors, 0, 40)];
    }

    /** @param array<string, mixed> $page  @param array<string, mixed> $j  @return list<string> */
    private function writeModelFiles(string $root, array $page, array $j): array
    {
        $files = app(PipelineFiles::class);
        $written = [];
        $skipped = [];
        foreach ((array) ($j['files'] ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! is_string($f['content'] ?? null)) {
                continue;
            }
            $rel = PipelineFiles::clean($f['path']);
            if ($rel === null) {
                continue;
            }
            if (str_starts_with($rel, 'src/')) {
                $rel = 'web/'.$rel;   // 模型常按原型习惯写 src/...，补上 web/
            }
            if (! $files->mayWrite($rel) || ! str_starts_with($rel, 'web/src/') || strlen($f['content']) > 300_000) {
                $skipped[] = (string) $f['path'];

                continue;
            }
            $written[] = $files->write($root, $rel, $f['content']);
        }
        $need = 'web/'.$page['file'];
        if (! in_array($need, $written, true)) {
            throw new RuntimeException("模型没有输出页面文件 {$need}".($skipped !== [] ? '；被拒绝的路径：'.implode(', ', $skipped) : '').($written !== [] ? '；已写：'.implode(', ', $written) : ''));
        }

        return $written;
    }

    public static function system(): string
    {
        return <<<'SYS'
你是津点云「写死系统」的前端工程师。手里有一页评审通过的「原型页」（Vue 3 + Element Plus，数据来自 '@/proto/data' 假数据），现在后端接口已经生成，请把它改成真页面。只输出 JSON：{"files":[{"path":"web/src/pages/Xxx.vue","content":"..."}]}，不要解释。
硬规则（违反任何一条都会被拒收）：
- 保留原型的页面结构、布局、文案、按钮与样式；只把数据层换掉。页面文件路径必须是任务指定的那个（web/src/pages/...）；拆出来的子组件放同目录或 web/src/components/**，一并输出。
- 删除所有 '@/proto/data' 引用。数据只经 '@/hs' 的 api：api.get<T>(url: string, params?: Record<string, unknown>, opts?): Promise<T>；api.post<T>(url, data?, opts?)；api.put<T>(url, data?, opts?)；api.delete<T>(url, opts?)。url 用相对路径 'api/xxx'（不要以 / 开头）。写请求自动带 Idempotency-Key；失败会自动 ElMessage 提示（opts.toast=false 可关），所以 catch 里不要再弹第二次。
- 列表：<HsTable :fetch="fetch" :params="applied" ref="table">，fetch = (q) => api.get<Page<Row>>('api/{prefix}', q)，返回 {items,total,page,page_size}；筛选条件放 applied；增删改后 table.value?.reload()。
- 详情 / 新建 / 修改 / 状态流转按接口清单调用；修改与流转必须带 version（乐观锁），409 后提示并重新拉详情。
- 枚举值展示用后端返回的 {field}_text 字段（如 status_text），标签颜色按任务给的 states.tag；人员 / 部门字段用后端返回的 {key}_name。选人 <UserPicker v-model="form.xxx_id" />、选部门 <DeptPicker v-model="form.dept_id" />（全局组件，v-model 是 number | null）。
- 当前用户 useHsStore()（从 '@/hs' 导入）：store.user?.user_id、store.can('perm')、store.scope('perm')；按钮级权限 v-can="'perm.key'"。日期用 fmtDateTime / fmtDate（'@/hs'）。
- 仍然禁止：axios / fetch / XMLHttpRequest、外链 URL、写死十六进制 / rgb 颜色、console.log、TODO、iframe / script 标签；只能写 web/src/pages/** 与 web/src/components/**。
- TypeScript strict 下 vue-tsc 必须通过：给行数据定义 interface（含 id: number、version: number、各字段与 *_text），api 泛型写全；可选链判空。
- 类型签名：'@/hs' 导出 { api, platform, useHsStore, fmtDateTime, fmtDate, type Page<T> = {items: T[]; total: number; page: number; page_size: number}, type Me, type HsError = {code: string; message: string; status: number} }；useHsStore() 返回 { user: Ref<{user_id: number; name: string; level: 'super_admin'|'admin'|'employee'; dept_ids: number[]; primary_dept_id: number | null} | null>, can(p: string): boolean, scope(p: string): 'self'|'dept'|'all'|null, isAdmin: Ref<boolean>, menus: Ref<{key: string; title: string; path: string}[]> }。
SYS;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $proto
     * @param  array<string, mixed>  $page
     * @param  list<string>  $protoPageFiles
     */
    private function user(array $spec, array $proto, array $page, string $protoWeb, array $protoPageFiles): string
    {
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entity = isset($page['entity']) ? CodeSpec::entityByKey($spec, (string) $page['entity']) : null;
        $parts = [
            "## 系统\n{$spec['system']['name']}",
            "## 本页任务\n文件：web/{$page['file']}\n".$json(array_intersect_key($page, array_flip(['key', 'path', 'title', 'kind', 'permission', 'entity', 'description', 'columns', 'filters', 'actions']))),
        ];
        if ($entity !== null) {
            $parts[] = "## 实体 {$entity['key']}（{$entity['name']}）\n字段：".$json(array_map(fn (array $f): array => array_intersect_key($f, array_flip(['key', 'label', 'type', 'nullable', 'options'])), $entity['fields']))
                ."\n后端返回的行还带：id, version, created_by, dept_id, created_at, updated_at, 每个 enum 字段的 {key}_text, 每个 user 字段的 {key}_id / {key}_name"
                .($entity['state_machine'] ? "\n状态机：".$json($entity['state_machine']) : '')
                ."\n接口：".$json(array_map(fn (array $ep): array => array_intersect_key($ep, array_flip(['method', 'path', 'permission', 'idempotent', 'label', 'description'])), $entity['endpoints']))
                ."\n（url 写成 'api".$entity['endpoints'][0]['path']."' 这种相对路径；{id} 换成行 id）";
        } else {
            $parts[] = "## 全部接口（本页无主实体，比如看板 / 设置页：按需调多个列表接口取数统计，不要再用假数据）\n".$json(array_map(fn (array $ep): array => array_intersect_key($ep, array_flip(['method', 'path', 'permission', 'label', 'entity'])), CodeSpec::endpoints($spec)));
        }
        $parts[] = "## 其它页面（router.push）\n".$json(array_map(fn (array $p): array => ['key' => $p['key'], 'path' => $p['path'], 'title' => $p['title']], (array) $proto['pages']));
        $current = '';
        foreach (array_unique(array_merge([$page['file']], $protoPageFiles)) as $rel) {
            $c = ProtoFiles::read($protoWeb, $rel);
            if ($c !== null) {
                $current .= "\n\n### {$rel}\n```vue\n".mb_substr($c, 0, 24000)."\n```";
            }
        }
        $parts[] = '## 原型页当前代码（改这个）'.$current;

        return implode("\n\n", $parts);
    }
}
