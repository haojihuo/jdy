<?php

namespace App\Proto;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsSystem;
use App\Pm\Emitter;
use App\Pm\Llm;
use Illuminate\Foundation\Application;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Laravel\SerializableClosure\SerializableClosure;
use Throwable;

/**
 * 计划书 → 原型源码。两步走：
 *   1. spec()：一次 JSON 调用，把计划书的角色 / 实体 / 页面压成「原型规格」（页面清单、字段、假数据、查看角色），程序校验补全（ProtoSpec）；
 *   2. scaffold()：程序直接写 manifest.ts / data.ts / router.ts / hardsys.json（这些不该让模型发挥）；
 *   3. pages()：每页一次 JSON 调用产出 .vue（路径白名单），可并行；
 *   4. fixPage()：构建报错 / 打分问题回喂同一页重写。
 * 模型只碰 src/pages/**、src/components/**；壳（hs/**、main.ts、App.vue）永远是 base-kit 的。
 */
final class ProtoGenerator
{
    public function __construct(private readonly Llm $llm, private readonly Emitter $emit) {}

    // ------------------------------------------------------------------ 1. 规格

    /** @param array<string, mixed>|null $prev 上一版规格（对话改原型时保持页面 key 稳定）  @return array<string, mixed> */
    public function spec(HsPmSession $s, HsSystem $system, HsPlan $plan, ?string $note = null, ?array $prev = null): array
    {
        $data = (array) $plan->data;
        $sys = <<<'SYS'
你是前端原型设计师。把《系统计划书》压成一份可直接生成 Vue 页面的「原型规格」JSON。只输出 JSON，不要解释。
结构：
{"system":{"name":"系统名"},"theme":{"primary":"#2F7BFF"},
 "permissions":[{"key":"hazard.view","label":"查看隐患"}],
 "roles":[{"key":"admin","name":"安全管理员","level":"admin|super_admin|employee","data_scope":"all|dept|self","permissions":["hazard.view"],"user_name":"张伟","dept_name":"安全环保部"}],
 "depts":[{"name":"安全环保部"}],
 "users":[{"display_name":"张伟","level":"admin","dept_name":"安全环保部"}],
 "entities":[{"key":"hazard","name":"隐患","fields":[{"key":"no","label":"单号","type":"string|text|number|money|date|datetime|enum|bool|user|dept|attachment","options":[{"value":"open","label":"待整改","tag":"warning"}]}],"rows":[{"no":"YH-2026-0001","title":"...","status":"open"}]}],
 "pages":[{"key":"hazards","path":"/hazards","title":"隐患台账","kind":"list|form|detail|board|calendar|settings","icon":"Warning","permission":"hazard.view","entity":"hazard","description":"这页给谁看、看什么、能做什么（给页面生成模型的说明，具体到筛选条件、列、按钮、弹窗、状态流转）","columns":["no","title","status"],"filters":["status","level"],"actions":[{"key":"report","label":"上报隐患","permission":"hazard.report","kind":"primary"}],"in_menu":true,"refs":["PG-01"]}]}
硬规则：
- 页面来自计划书第 5 节「页面清单」，一个菜单项一页，6～14 页为宜；按钮级权限来自 actions；每页 refs 写计划书里的需求编号。
- 角色来自第 2 节：每个角色一个 key，permissions 只写该角色能用的权限点；至少一个 admin 级全权限角色排第一；user_name / dept_name 从 users / depts 里取（要像真实中国企业员工与部门名）。
- 实体来自第 3 节：每个实体 6～14 个字段，字段 key 用英文蛇形；枚举字段给 options（value 英文、label 中文、tag 用 success/warning/danger/info/primary 之一表示状态颜色）；rows 给 12～20 行逼真的中文假数据（单号、人名、部门、日期要像真的，日期用 2026 年，状态分布均匀，不要 Lorem）。user 类型字段的值写 users 里的 display_name，dept 类型写 depts 里的 name。
- 图标只能用 Element Plus 图标名：Document Tickets List Grid Warning Tools CircleCheck DataAnalysis DataLine PieChart Histogram Calendar Clock User UserFilled OfficeBuilding Setting Files Folder Bell Message Notebook Memo Finished Checked Edit Search Monitor Box Goods ShoppingCart Van Location Money Wallet Coin Odometer TrendCharts Star Flag HomeFilled Menu Operation Postcard Stamp Briefcase Collection Management Reading School Suitcase Timer Printer Upload Download Link Lock Key Promotion Present FirstAidKit Help InfoFilled QuestionFilled Cpu SetUp Aim Compass。
- 第一页建议是「工作台 / 概览」看板（kind=board，无 entity 也可以），让人一眼看到系统全貌。
SYS;
        $parts = [
            "## 系统\n名称：{$system->name}\nslug：{$system->slug}",
            "## 计划书 JSON（节选：roles / entities / flows / pages）\n".json_encode(array_intersect_key($data, array_flip(['roles', 'entities', 'flows', 'pages'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($prev !== null) {
            $parts[] = "## 上一版原型规格（保持页面 key / path / 实体 key 不变，只按修改意见调整）\n".json_encode(array_intersect_key($prev, array_flip(['roles', 'pages', 'entities'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($note !== null && trim($note) !== '') {
            $parts[] = "## 用户的修改意见\n".trim($note);
        }
        $this->emit->log($s, '原型：提炼页面规格');
        $raw = $this->llm->json($s, 'prototype', ChatRequest::prompt(implode("\n\n", $parts), $sys)->with(['maxTokens' => 24000, 'effort' => 'high']), 'primary', 'proto_spec');

        return ProtoSpec::normalize($raw, $system->name, $system->slug);
    }

    // ------------------------------------------------------------------ 2. 程序写的文件

    /** @param array<string, mixed> $spec  @return list<string> 写了哪些文件 */
    public function scaffold(string $webDir, array $spec): array
    {
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $written = [];

        $written[] = ProtoFiles::write($webDir, 'src/proto/manifest.ts', "/** 原型清单（程序生成，勿改）：有这个文件就是原型模式，/api/me 由 hs/proto.ts 按当前角色拼出来。 */\n"
            ."import type { ProtoManifest } from '@/hs/proto';\n\n"
            .'export const manifest: ProtoManifest = '.$json([
                'system' => $spec['system'],
                'menus' => $spec['menus'],
                'roles' => array_map(fn (array $r): array => array_filter($r, fn ($v): bool => $v !== null), $spec['roles']),
                'users' => $spec['users'],
                'depts' => $spec['depts'],
            ]).";\n");

        $written[] = ProtoFiles::write($webDir, 'src/proto/data.ts', $this->dataTs($spec, $json));

        $routes = '';
        foreach ($spec['pages'] as $p) {
            $meta = $p['permission'] ? ", meta: { permission: '{$p['permission']}', title: ".$json($p['title']).' }' : ', meta: { title: '.$json($p['title']).' }';
            $routes .= "  { path: '{$p['path']}', name: '{$p['key']}', component: () => import('./".substr($p['file'], 4)."'){$meta} },\n";
        }
        $first = $spec['menus'][0]['path'] ?? $spec['pages'][0]['path'];
        $written[] = ProtoFiles::write($webDir, 'src/router.ts', <<<TS
/** 路由（程序按原型规格生成）：hash 模式；meta.permission 对应 hardsys.json permissions[].key，没权限跳 /403。 */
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
  // 原型模式切角色后当前页没权限：回第一个能进的菜单，而不是 403
  const fallback = store.menus[0]?.path;
  return fallback && fallback !== to.path ? fallback : { name: 'forbidden', query: { need } };
});

TS);

        $written[] = ProtoFiles::write($webDir, 'hardsys.json', $json([
            'name' => $spec['system']['name'], 'slug' => $spec['system']['slug'], 'version' => '0.1.0-proto',
            'description' => '设计级原型（第 3 批）：纯前端静态站，假数据。',
            'resources' => ['cpus' => 1, 'memory_mb' => 1024, 'pids_limit' => 256],
            'permissions' => array_map(fn (array $p): array => $p + ['default' => ['levels' => ['super_admin', 'admin', 'employee']]], $spec['permissions']),
            'menus' => $spec['menus'],
        ])."\n");

        return $written;
    }

    /** @param array<string, mixed> $spec */
    private function dataTs(array $spec, callable $json): string
    {
        $entities = [];
        foreach ($spec['entities'] as $e) {
            $entities[$e['key']] = $e;
        }

        return <<<TS
/**
 * 原型假数据（程序生成，勿改）。业务页只从这里取数，不发任何 HTTP 请求。
 *   import { rows, pageOf, options, label, users, depts, type Row } from '@/proto/data';
 *   const fetch = (q: Record<string, unknown>) => pageOf(rows('hazard'), q);   // 给 <HsTable :fetch>
 */
import type { Page } from '@/hs';

export type Row = Record<string, any> & { id: number };
export interface FieldOption { value: string; label: string; type?: string }
export interface Field { key: string; label: string; type: string; options?: FieldOption[] }
export interface Entity { key: string; name: string; fields: Field[]; rows: Row[] }

export const entities: Record<string, Entity> = {$json($entities)};
export const users = {$json($spec['users'])};
export const depts = {$json($spec['depts'])};

/** 某实体的全部假数据（拷贝一份，页面可随意增删改，刷新即复原） */
const live: Record<string, Row[]> = {};
export function rows(entity: string): Row[] {
  if (!live[entity]) live[entity] = (entities[entity]?.rows ?? []).map((r) => ({ ...r }));
  return live[entity];
}
export function fields(entity: string): Field[] {
  return entities[entity]?.fields ?? [];
}
/** 枚举字段的选项 */
export function options(entity: string, field: string): FieldOption[] {
  return fields(entity).find((f) => f.key === field)?.options ?? [];
}
/** 枚举值 → 中文 */
export function label(entity: string, field: string, value: unknown): string {
  return options(entity, field).find((o) => o.value === value)?.label ?? String(value ?? '');
}
/** 枚举值 → el-tag type */
export function tagType(entity: string, field: string, value: unknown): '' | 'success' | 'warning' | 'danger' | 'info' | 'primary' {
  return (options(entity, field).find((o) => o.value === value)?.type as any) || '';
}
export function userName(id: number | null | undefined): string {
  return users.find((u) => u.user_id === id)?.display_name ?? '';
}
export function deptName(id: number | null | undefined): string {
  return depts.find((d) => d.id === id)?.name ?? '';
}
/**
 * 模拟服务端分页：q 里的 keyword 对所有字符串字段模糊匹配；其它键按字段精确匹配（逗号分隔 = 任一）；page / page_size 分页。
 * 带 120ms 延迟，让 loading 态能看见。
 */
export function pageOf<T extends Row>(list: T[], q: Record<string, unknown>): Promise<Page<T>> {
  let out = list;
  for (const [k, v] of Object.entries(q)) {
    if (v === undefined || v === null || v === '' || k === 'page' || k === 'page_size') continue;
    if (k === 'keyword') {
      const kw = String(v);
      out = out.filter((r) => Object.values(r).some((x) => typeof x === 'string' && x.includes(kw)));
      continue;
    }
    const set = String(v).split(',');
    out = out.filter((r) => k in r && set.includes(String(r[k])));
  }
  const page = Number(q.page ?? 1);
  const size = Number(q.page_size ?? 20);
  const items = out.slice((page - 1) * size, page * size);
  return new Promise((resolve) => setTimeout(() => resolve({ items, total: out.length, page, page_size: size }), 120));
}
/** 新增一行（id 自增），返回新行 */
export function insert(entity: string, data: Record<string, unknown>): Row {
  const list = rows(entity);
  const row = { ...data, id: Math.max(0, ...list.map((r) => r.id)) + 1 } as Row;
  list.unshift(row);
  return row;
}
export function update(entity: string, id: number, data: Record<string, unknown>): Row | undefined {
  const row = rows(entity).find((r) => r.id === id);
  if (row) Object.assign(row, data);
  return row;
}
export function remove(entity: string, id: number): void {
  const list = rows(entity);
  const i = list.findIndex((r) => r.id === id);
  if (i >= 0) list.splice(i, 1);
}
/** 按某字段分组计数（看板 / 统计页用） */
export function countBy(entity: string, field: string): Array<{ value: string; label: string; count: number }> {
  const map = new Map<string, number>();
  for (const r of rows(entity)) map.set(String(r[field] ?? ''), (map.get(String(r[field] ?? '')) ?? 0) + 1);
  const opts = options(entity, field);
  return [...map.entries()].map(([value, count]) => ({ value, label: opts.find((o) => o.value === value)?.label ?? value, count }));
}

TS;
    }

    // ------------------------------------------------------------------ 3. 页面

    /**
     * 对 spec.pages（或指定子集）各生成一次。返回 [pageKey => ['files' => [...rel], 'error' => ?string]]。
     *
     * @param  array<string, mixed>  $spec
     * @param  list<string>|null  $only
     * @return array<string, array{files: list<string>, error: ?string}>
     */
    public function pages(HsPmSession $s, string $webDir, array $spec, ?array $only = null, ?callable $onPage = null): array
    {
        $pages = array_values(array_filter($spec['pages'], fn (array $p): bool => $only === null || in_array($p['key'], $only, true)));
        $concurrency = max(1, (int) config('hardsys.proto.concurrency', 1));
        $results = [];
        if ($concurrency <= 1 || count($pages) <= 1) {
            foreach ($pages as $p) {
                $results[$p['key']] = $this->onePage($s, $webDir, $spec, $p);
                $onPage && $onPage($p['key'], $results[$p['key']]);
            }

            return $results;
        }

        // 并行：子进程里重新 resolve 依赖（闭包只捕获标量 / 数组），每批 $concurrency 个
        $sessionId = $s->id;
        foreach (array_chunk($pages, $concurrency) as $batch) {
            $tasks = [];
            foreach ($batch as $p) {
                $tasks[$p['key']] = static function () use ($sessionId, $webDir, $spec, $p): array {
                    try {
                        $sess = HsPmSession::query()->findOrFail($sessionId);

                        return app(ProtoGenerator::class)->onePage($sess, $webDir, $spec, $p);
                    } catch (Throwable $e) {
                        return ['files' => [], 'error' => mb_substr($e->getMessage(), 0, 500)];
                    }
                };
            }
            try {
                $out = $this->runParallel($tasks);
            } catch (Throwable $e) {
                // 并行驱动本身挂了（找不到 php、序列化失败…）→ 退回串行
                $out = [];
                foreach ($batch as $p) {
                    $out[$p['key']] = $this->onePage($s, $webDir, $spec, $p);
                }
            }
            foreach ($batch as $p) {
                $results[$p['key']] = $out[$p['key']] ?? ['files' => [], 'error' => '并行任务没有返回'];
                $onPage && $onPage($p['key'], $results[$p['key']]);
            }
        }
        $s->refresh();

        return $results;
    }

    /**
     * 自己起子进程池而不用 Concurrency::run：框架的 ProcessDriver 用默认 60 s 超时，一页模型调用 1~4 分钟，
     * 第一个子进程到点被杀、异常抛出后其余子进程成了孤儿继续跑（白花一次调用），而且结果不按任务键返回。
     * 这里按键 `as($key)`、超时取 hardsys.proto.page_timeout，子进程里的异常原样带回。
     *
     * @param  array<string, \Closure>  $tasks
     * @return array<string, array{files: list<string>, error: ?string}>
     */
    private function runParallel(array $tasks): array
    {
        $command = Application::formatCommandString('invoke-serialized-closure');
        $timeout = max(120, (int) config('hardsys.proto.page_timeout', 900));
        $results = Process::pool(function (Pool $pool) use ($tasks, $command, $timeout): void {
            foreach ($tasks as $key => $task) {
                $pool->as((string) $key)->path(base_path())->timeout($timeout)->env([
                    'LARAVEL_INVOKABLE_CLOSURE' => serialize(new SerializableClosure($task)),
                ])->command($command);
            }
        })->start()->wait();

        $out = [];
        foreach ($results->collect() as $key => $result) {
            if ($result->failed()) {
                $out[$key] = ['files' => [], 'error' => '子进程退出码 '.$result->exitCode().'：'.mb_substr(trim($result->errorOutput()), 0, 300)];

                continue;
            }
            $decoded = json_decode($result->output(), true);
            if (! is_array($decoded) || ! ($decoded['successful'] ?? false)) {
                $out[$key] = ['files' => [], 'error' => '子进程异常：'.mb_substr((string) ($decoded['message'] ?? $result->output()), 0, 300)];

                continue;
            }
            $r = unserialize((string) $decoded['result']);
            $out[$key] = is_array($r) ? $r : ['files' => [], 'error' => '子进程返回不可用'];
        }

        return $out;
    }

    /**
     * 页面生成 / 回修的请求参数。glm-5.3-flash 在 effort=high 下思考常占掉大半输出额度（设置页首发两次 finish=length），
     * maxTokens 从 16000 放到 24000；effort 默认跟阶段（high），想提速用 HS_PROTO_PAGE_EFFORT=low 实验，再看 hs:eval prototype 的分。
     *
     * @return array<string, mixed>
     */
    public static function pageOpts(): array
    {
        $opts = ['maxTokens' => max(8000, (int) config('hardsys.proto.page_max_tokens', 24000))];
        $effort = (string) config('hardsys.proto.page_effort', 'medium');
        if ($effort !== '') {
            $opts['effort'] = $effort;
        }

        return $opts;
    }

    /** @param array<string, mixed> $spec  @param array<string, mixed> $page  @return array{files: list<string>, error: ?string} */
    public function onePage(HsPmSession $s, string $webDir, array $spec, array $page): array
    {
        try {
            $req = ChatRequest::of([ChatMessage::system(self::pageSystem()), ChatMessage::user($this->pageUser($spec, $page))])->with(self::pageOpts());
            $j = $this->llm->json($s, 'prototype', $req, 'primary', 'proto_page:'.$page['key']);

            return ['files' => $this->writeModelFiles($webDir, $page, $j), 'error' => null];
        } catch (Throwable $e) {
            return ['files' => [], 'error' => mb_substr($e->getMessage(), 0, 500)];
        }
    }

    /**
     * 回修一页：把报错 / 评审问题 +（可选）截图 + 当前文件内容喂回去，要求输出修正后的完整文件。
     *
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $page
     * @param  list<string>  $files  当前这页相关文件（相对路径）
     * @return array{files: list<string>, error: ?string}
     */
    public function fixPage(HsPmSession $s, string $webDir, array $spec, array $page, string $problem, array $files, ?string $shotDataUrl = null): array
    {
        try {
            $current = '';
            foreach (array_unique(array_merge([$page['file']], $files)) as $rel) {
                $c = ProtoFiles::read($webDir, $rel);
                if ($c !== null) {
                    $current .= "\n\n### {$rel}\n```\n".mb_substr($c, 0, 20000)."\n```";
                }
            }
            $text = $this->pageUser($spec, $page)."\n\n## 当前文件{$current}\n\n## 需要解决的问题\n{$problem}\n\n"
                .'请修正后输出这页涉及的全部文件（完整内容，不要省略）：{"files":[{"path":"src/pages/...","content":"..."}]}。只改必要的地方，保持其它功能不变。';
            $msg = $shotDataUrl !== null ? ChatMessage::userWithImages($text, [$shotDataUrl]) : ChatMessage::user($text);
            $req = ChatRequest::of([ChatMessage::system(self::pageSystem()), $msg])->with(self::pageOpts());
            $j = $this->llm->json($s, 'prototype', $req, 'primary', 'proto_fix:'.$page['key']);

            return ['files' => $this->writeModelFiles($webDir, $page, $j), 'error' => null];
        } catch (Throwable $e) {
            return ['files' => [], 'error' => mb_substr($e->getMessage(), 0, 500)];
        }
    }

    /** @param array<string, mixed> $page  @param array<string, mixed> $j  @return list<string> */
    private function writeModelFiles(string $webDir, array $page, array $j): array
    {
        $files = is_array($j['files'] ?? null) ? $j['files'] : [];
        $written = [];
        $skipped = [];
        foreach ($files as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! is_string($f['content'] ?? null)) {
                continue;
            }
            $rel = ProtoFiles::clean($f['path']);
            if ($rel === null || ! ProtoFiles::modelMayWrite($rel)) {
                $skipped[] = (string) $f['path'];

                continue;
            }
            if (strlen($f['content']) > 200_000) {
                $skipped[] = $rel.'(too large)';

                continue;
            }
            $written[] = ProtoFiles::write($webDir, $rel, $f['content']);
        }
        if (! in_array($page['file'], $written, true)) {
            throw new \RuntimeException('模型没有输出页面文件 '.$page['file'].($skipped !== [] ? '；被拒绝的路径：'.implode(', ', $skipped) : '').($written !== [] ? '；已写：'.implode(', ', $written) : ''));
        }

        return $written;
    }

    /** 页面生成的 system prompt（公开给 evals/prototype 用，评测与线上同一份） */
    public static function pageSystem(): string
    {
        return <<<'SYS'
你是津点云「写死系统」的前端工程师，为设计级原型写 Vue 3 页面。只输出 JSON：{"files":[{"path":"src/pages/Xxx.vue","content":"文件内容"}]}，不要解释。
技术栈与约束（违反任何一条都会被拒收）：
- Vue 3.5 `<script setup lang="ts">` + Element Plus 2.11（组件全局注册，直接用 el-xxx）+ TypeScript strict。图标全局注册为 `IconXxx`（如 <IconPlus />），不要 import 图标。
- 页面骨架用 `<HsPage title="..." description="...">`（全局组件），右上角按钮放 `<template #actions>`；列表用 `<HsTable :fetch="fetch" :params="applied" ref="table">`（全局组件，fetch 收 {page,page_size,...params} 返回 {items,total}）+ el-table-column。
- 按钮级权限用指令 `v-can="'perm.key'"`；当前用户用 `useHsStore()`（从 '@/hs' 导入：store.user、store.can(p)、store.scope(p)）。
- 数据只能来自 '@/proto/data'（rows/pageOf/options/label/tagType/userName/deptName/insert/update/remove/countBy/fields/users/depts），禁止 axios / fetch / XMLHttpRequest / 任何 http 请求，禁止 import '@/hs/api' 的 api 对象发请求。
- 只允许写 src/pages/** 与 src/components/**（.vue/.ts）；路由与菜单由程序生成，不要写 router。页面文件路径必须是任务指定的那个。
- 样式：只用 Element Plus 组件与 CSS 变量（var(--el-color-primary)、var(--el-text-color-secondary)、var(--el-border-color) 等），禁止写死十六进制 / rgb 颜色；禁止外链字体、图片、CDN。页面留白、卡片、表格密度与 Element Plus 默认一致，看起来像真实企业后台而不是营销页。
- 列表页：筛选条（el-form inline）+ HsTable + 状态 el-tag（用 tagType）+ 操作列；点击标题打开详情 el-drawer / el-dialog；新增 / 编辑用 el-dialog 内 el-form（有必填校验），提交后 insert/update 假数据并 ElMessage.success，表格 reload。
- 看板页：el-row/el-col 指标卡（el-statistic）+ 状态分布（countBy 渲染为 el-progress 或简单条形）+ 最近记录表；不要引入图表库。
- 表单页：el-form label-width 120px，分组用 el-divider；选人用 <UserPicker v-model>，选部门用 <DeptPicker v-model>（全局组件）。
- 日期格式化用 '@/hs' 的 fmtDateTime。文案全部中文，按钮文案与规格里的 actions.label 一致。
- 不要留 TODO / console.log / 空函数；每个按钮点了都要有反馈（弹窗、抽屉、ElMessage 或 ElMessageBox.confirm）。
- 文件不超过 350 行；一页拆多个组件时放 src/pages/<pageKey>/ 目录下并在 files 里一并给出。整页输出控制在 600 行 / 3 个文件以内：原型只要看得出布局与流程，多 Tab 的设置页每个 Tab 一张简表即可，不要把每个 Tab 都写成完整增删改查。
- 可用 API 的精确签名（vue-tsc strict 会按这些检查，别猜）：
  '@/proto/data'：type Row = Record<string, any> & { id: number }；rows(entity: string): Row[]；fields(entity): {key,label,type,options?}[]；options(entity, field): {value: string; label: string; type?: string}[]；
    label(entity, field, value: unknown): string；tagType(entity, field, value: unknown): '' | 'success' | 'warning' | 'danger' | 'info' | 'primary'；userName(id: number | null | undefined): string；deptName(id: number | null | undefined): string；
    pageOf<T extends Row>(list: T[], q: Record<string, unknown>): Promise<{items: T[]; total: number; page: number; page_size: number}>（q 里的 keyword 做全文模糊、其它键做等值筛选）；
    insert(entity, data: Record<string, unknown>): Row；update(entity, id: number, data): Row | undefined；remove(entity, id: number): void；countBy(entity, field): {value: string; label: string; count: number}[]；users: {user_id: number; display_name: string; primary_dept_id: number | null}[]；depts: {id: number; name: string; children?: ...}[]。
  '@/hs'：useHsStore() 返回 { user: Ref<{user_id: number; name: string; level: 'super_admin'|'admin'|'employee'; dept_ids: number[]; primary_dept_id: number | null} | null>, can(p: string): boolean, scope(p: string): 'self'|'dept'|'all'|null, isAdmin: Ref<boolean> }（当前用户 id 要写 store.user?.user_id，不要把 store.user 整个传给 userName）；fmtDateTime(v?: string | null): string；fmtDate(v?: string | null): string（只收字符串，new Date() 要先 toISOString()）。
  组件：<HsPage title description? plain?>；<HsTable :fetch :params? ref="table"> 的 fetch: (q: Record<string, unknown>) => Promise<{items,total}>，实例方法 reload()；模板 ref 写 const table = ref<{ reload: () => void } | null>(null)；<UserPicker v-model: number | number[] | null multiple? />；<DeptPicker v-model: number | number[] | null multiple? />。
- 类型要点：Row.id 是 number（业务单号在 no / code 字段）；数字 id 别和字符串比较；数组 / 对象字段先判空再取下标；不要给 countBy 的结果做加法（用 .count）。
- 枚举 / 状态 / 人员 / 部门字段展示一律经 label() / tagType() / userName() / deptName()，页面上不许出现 closed / pending 这类英文原始值；countBy 返回的 label 已是中文。统计数字之间要自洽（闭环率 = 已闭环 / 总数）。
- 布局只用 el-row / el-col / el-card / el-space / flex，不要写 writing-mode、固定超大宽高、负 margin；每块内容高度随内容走，不要把卡片撑满整屏。
SYS;
    }

    /** @param array<string, mixed> $spec  @param array<string, mixed> $page */
    private function pageUser(array $spec, array $page): string
    {
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entity = null;
        foreach ($spec['entities'] as $e) {
            if ($e['key'] === ($page['entity'] ?? null)) {
                $entity = $e;
            }
        }
        $parts = [
            "## 系统\n{$spec['system']['name']}（主色 {$spec['theme']['primary']}，由壳注入，页面不用管）",
            "## 本页任务\n文件：{$page['file']}\n".$json(array_diff_key($page, array_flip(['file']))),
            "## 角色（原型可切换视角；按钮用 v-can 控制可见）\n".$json(array_map(fn (array $r): array => array_intersect_key($r, array_flip(['key', 'name', 'level', 'data_scope', 'permissions'])), $spec['roles'])),
            "## 其它页面（可用 router.push 跳转）\n".$json(array_map(fn (array $p): array => ['key' => $p['key'], 'path' => $p['path'], 'title' => $p['title']], $spec['pages'])),
        ];
        if ($entity !== null) {
            $parts[] = "## 实体 {$entity['key']}（{$entity['name']}）字段\n".$json($entity['fields'])."\n### 示例数据（前 3 行；全部通过 rows('{$entity['key']}') 取，共 ".count($entity['rows']).' 行）'."\n".$json(array_slice($entity['rows'], 0, 3));
        } else {
            $parts[] = "## 可用实体\n".$json(array_map(fn (array $e): array => ['key' => $e['key'], 'name' => $e['name'], 'fields' => array_column($e['fields'], 'key'), 'rows' => count($e['rows'])], $spec['entities']));
        }

        return implode("\n\n", $parts);
    }
}
