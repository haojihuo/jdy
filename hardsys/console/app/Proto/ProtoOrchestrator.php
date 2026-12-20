<?php

namespace App\Proto;

use App\Jobs\BuildPrototypeJob;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsSystem;
use App\Pm\Emitter;
use RuntimeException;
use Throwable;

/**
 * 设计级原型的状态机（里程碑 §4）：
 *   generating（规格 + 逐页生成）→ building（lint + vue-tsc + vite，报错回修）→ shooting（Playwright 容器截图）
 *   → judging（多模态打分）→ [fixing（看图改最差的页 → 重建 → 重截 → 重评，≤ max_rounds）] → ready → approved
 * 全程事件 / 消息走 PM 会话的 Emitter，工作台轮询 pm/events 就能看到进度。
 */
final class ProtoOrchestrator
{
    public function __construct(
        private readonly ProtoGenerator $gen,
        private readonly ProtoBuilder $builder,
        private readonly ProtoLint $lint,
        private readonly Screenshotter $shots,
        private readonly ProtoJudge $judge,
        private readonly Emitter $emit,
    ) {}

    /** 新开一版（首次生成或对话改原型）。有正在跑的版本就拒绝。 */
    public function start(HsSystem $system, HsPmSession $s, HsPlan $plan, int $userId, ?string $note = null, ?HsPrototype $base = null): HsPrototype
    {
        if (HsPrototype::query()->where('system_id', $system->id)->whereIn('status', HsPrototype::BUSY)->exists()) {
            throw new RuntimeException('上一版原型还在生成中，等它结束再改');
        }
        $version = (int) HsPrototype::query()->where('system_id', $system->id)->max('version') + 1;
        $p = HsPrototype::query()->create([
            'system_id' => $system->id, 'session_id' => $s->id, 'plan_id' => $plan->id, 'version' => $version, 'status' => 'generating',
            'spec' => $base?->spec, 'revision_note' => $note !== null && trim($note) !== '' ? trim($note) : null, 'rounds' => 0,
        ]);
        $system->forceFill(['current_prototype_id' => $p->id])->save();
        if ($p->revision_note !== null) {
            $this->emit->message($s, 'user', 'text', $p->revision_note, ['prototype_id' => $p->id, 'kind' => 'proto_revise']);
        }
        $this->emit->emit($s, 'prototype', ['id' => $p->id, 'version' => $version, 'status' => 'generating', 'step' => '排队中']);
        $this->emit->card($s, 'prototype', "原型 v{$version} 开始生成", ['prototype_id' => $p->id, 'version' => $version]);
        BuildPrototypeJob::dispatch($p->id)->onQueue('hardsys');

        return $p;
    }

    /** 队列里跑的整条链。 */
    public function run(HsPrototype $p): void
    {
        $p->refresh();
        if (! $p->isBusy()) {
            return;
        }
        $system = HsSystem::query()->findOrFail($p->system_id);
        $s = HsPmSession::query()->findOrFail($p->session_id);
        $plan = HsPlan::query()->findOrFail($p->plan_id);
        $slug = $system->slug;
        $prevStatus = $s->status;
        $startedAt = microtime(true);
        $this->emit->status($s, 'prototyping', "原型 v{$p->version}");
        try {
            // 1. 规格
            $base = $p->spec;
            $this->step($s, $p, 'generating', '提炼页面规格');
            $spec = $this->gen->spec($s, $system, $plan, $p->revision_note, is_array($base) ? $base : null);
            $p->forceFill(['spec' => $spec, 'pages' => $spec['pages'], 'roles' => $spec['roles']])->save();
            $this->emit->log($s, '原型规格：'.count($spec['pages']).' 页、'.count($spec['roles']).' 个角色、'.count($spec['entities']).' 个实体');
            if ($p->revision_note !== null) {
                $this->syncPlan($s, $plan, $p, $spec);
            }

            // 2. 工作区 + 逐页生成
            $web = $this->builder->prepare($slug, $p->version);
            $files = $this->gen->scaffold($web, $spec);
            $n = count($spec['pages']);
            $done = 0;
            $results = $this->gen->pages($s, $web, $spec, null, function (string $key, array $r) use ($s, $p, $n, &$done): void {
                $done++;
                $this->step($s, $p, 'generating', "生成页面 {$done}/{$n}：{$key}".($r['error'] ? '（失败）' : ''), $done / max(1, $n) * 0.4);
                if ($r['error']) {
                    $this->emit->log($s, "页面 {$key} 生成失败：{$r['error']}", 'warn');
                }
            });
            $failed = array_keys(array_filter($results, fn (array $r): bool => $r['error'] !== null));
            if ($failed !== []) {
                $this->emit->log($s, '重试失败页面：'.implode(', ', $failed));
                $retry = $this->gen->pages($s, $web, $spec, $failed);
                $results = array_merge($results, $retry);
                $still = array_keys(array_filter($results, fn (array $r): bool => $r['error'] !== null));
                if ($still !== []) {
                    throw new RuntimeException('页面生成失败：'.implode(', ', $still).'（'.($results[$still[0]]['error'] ?? '').'）');
                }
            }
            $pageFiles = [];
            foreach ($results as $key => $r) {
                $pageFiles[$key] = $r['files'];
            }
            $scaffold = $files;
            $p->forceFill(['files' => $this->fileList($web, array_merge($scaffold, ...array_values($pageFiles)))])->save();

            // 3. lint + 构建（报错回修）
            $this->step($s, $p, 'building', '静态检查与构建', 0.45);
            $pageFiles = $this->lintAndBuild($s, $p, $spec, $web, $pageFiles);
            $p->forceFill(['dist_path' => $this->builder->publish($slug, $p->version), 'files' => $this->fileList($web, array_merge($scaffold, ...array_values($pageFiles)))])->save();

            // 4. 截图 → 打分 → 自修正
            $round = 0;
            $minScore = (float) config('hardsys.proto.min_score', 0.75);
            $maxRounds = max(0, (int) config('hardsys.proto.max_rounds', 3));
            $budget = max(600, (int) config('hardsys.proto.time_budget', 4200));
            while (true) {
                $this->step($s, $p, 'shooting', '截图', 0.6);
                $judge = $this->shootAndJudge($s, $p, $spec, $slug);
                $p->refresh();
                $scores = (array) $p->scores;
                $scores['judge'] = $judge;
                $scores['history'][] = ['round' => $round, 'avg' => $judge['avg'], 'at' => now()->toIso8601String()];
                $p->forceFill(['scores' => $scores, 'rounds' => $round])->save();
                $this->emit->log($s, sprintf('原型 v%d 第 %d 轮评审：平均 %.2f（阈值 %.2f）', $p->version, $round + 1, $judge['avg'], $minScore));
                $worst = ProtoJudge::worst($judge, $minScore);
                if ($judge['avg'] >= $minScore && $worst === []) {
                    break;
                }
                if ($round >= $maxRounds || $worst === []) {
                    $this->emit->log($s, '达到最大修正轮数，按当前版本交付', 'warn');
                    break;
                }
                $elapsed = (int) (microtime(true) - $startedAt);
                if ($elapsed > $budget) {
                    $this->emit->log($s, sprintf('已用时 %d 分钟，超过时间预算（%d 分钟），不再开新一轮修正，按当前版本交付', intdiv($elapsed, 60), intdiv($budget, 60)), 'warn');
                    break;
                }
                $round++;
                $this->step($s, $p, 'fixing', "第 {$round} 轮修正：".implode('、', array_column($worst, 'page')), 0.7);
                $shotsDir = $this->builder->shotsDir($slug, $p->version);
                foreach ($worst as $w) {
                    $page = $this->pageByKey($spec, $w['page']);
                    if ($page === null) {
                        continue;
                    }
                    $shot = is_file($shotsDir.'/'.$w['file']) ? ProtoJudge::dataUrl($shotsDir.'/'.$w['file']) : null;
                    $r = $this->gen->fixPage($s, $web, $spec, $page, $w['problem'], $pageFiles[$w['page']] ?? [], $shot);
                    if ($r['error']) {
                        $this->emit->log($s, "修正 {$w['page']} 失败：{$r['error']}", 'warn');
                    } else {
                        $pageFiles[$w['page']] = array_values(array_unique(array_merge($pageFiles[$w['page']] ?? [], $r['files'])));
                    }
                }
                $this->step($s, $p, 'building', '重新构建', 0.75);
                $pageFiles = $this->lintAndBuild($s, $p, $spec, $web, $pageFiles);
                $this->builder->publish($slug, $p->version);
            }

            // 5. ready
            $p->refresh();
            $p->forceFill(['status' => 'ready', 'error' => null])->save();
            HsPrototype::query()->where('system_id', $p->system_id)->whereKeyNot($p->id)->where('status', 'ready')->update(['status' => 'superseded']);
            $avg = (float) (($p->scores['judge']['avg'] ?? 0));
            $this->emit->emit($s, 'prototype', ['id' => $p->id, 'version' => $p->version, 'status' => 'ready', 'step' => '完成', 'progress' => 1, 'avg' => $avg]);
            $this->emit->card($s, 'prototype', "原型 v{$p->version} 已就绪", ['prototype_id' => $p->id, 'version' => $p->version, 'avg' => $avg, 'pages' => count($spec['pages']), 'rounds' => $p->rounds]);
            $typeErrors = (int) ($p->scores['build']['type_errors'] ?? 0);
            $this->emit->message($s, 'assistant', 'text', sprintf('原型 v%d 做好了：%d 个页面、%d 个角色视角，评审平均分 %.2f%s%s。右侧「预览」里可以切换角色逐页看；哪里不对直接在这里说，我改完会出 v%d。满意就点「批准原型」，进入开发。',
                $p->version, count($spec['pages']), count($spec['roles']), $avg, $p->rounds > 0 ? "（自修正 {$p->rounds} 轮）" : '',
                $typeErrors > 0 ? "；注意：还剩 {$typeErrors} 处类型错误没修掉（不影响预览，开发阶段会再修）" : '', $p->version + 1));
            $this->emit->status($s, $prevStatus === 'prototyping' ? 'approved' : $prevStatus, '原型就绪');
        } catch (Throwable $e) {
            $this->fail($s, $p, $e->getMessage(), $prevStatus);
        }
    }

    public function fail(HsPmSession $s, HsPrototype $p, string $error, string $restoreStatus = 'approved'): void
    {
        $p->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 500)])->save();
        $this->restoreLastGood($s, $p);
        $this->emit->emit($s, 'prototype', ['id' => $p->id, 'version' => $p->version, 'status' => 'failed', 'error' => $p->error]);
        $this->emit->message($s, 'assistant', 'error', "原型 v{$p->version} 生成失败：{$p->error}", ['prototype_id' => $p->id]);
        $this->emit->status($s, $restoreStatus === 'prototyping' ? 'approved' : $restoreStatus, '原型失败');
    }

    /**
     * 失败版本不能留在台前：构建成功后 current 已经指向它（评审 / 修正在 publish 之后），
     * 系统的 current_prototype_id 也在 start() 时指向了它。这里都退回上一个 ready / approved 的版本（没有就保持原样）。
     */
    private function restoreLastGood(HsPmSession $s, HsPrototype $failed): void
    {
        $good = HsPrototype::query()->where('system_id', $failed->system_id)->whereKeyNot($failed->id)
            ->whereIn('status', ['ready', 'approved'])->orderByDesc('version')->first();
        $system = HsSystem::query()->find($failed->system_id);
        if ($system === null) {
            return;
        }
        if ($good === null) {
            if ((int) $system->current_prototype_id === (int) $failed->id) {
                $system->forceFill(['current_prototype_id' => null])->save();
            }

            return;
        }
        if ((int) $system->current_prototype_id === (int) $failed->id) {
            $system->forceFill(['current_prototype_id' => $good->id])->save();
        }
        if ($failed->dist_path !== null) {
            try {
                $this->builder->publish($system->slug, (int) $good->version);
                $this->emit->log($s, "预览已退回原型 v{$good->version}");
            } catch (Throwable $e) {
                $this->emit->log($s, "预览退回 v{$good->version} 失败：{$e->getMessage()}", 'warn');
            }
        }
    }

    public function approve(HsPrototype $p, int $userId): void
    {
        if ($p->status !== 'ready') {
            throw new RuntimeException('只有 ready 状态的原型能批准');
        }
        $p->forceFill(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now()])->save();
        HsPrototype::query()->where('system_id', $p->system_id)->whereKeyNot($p->id)->whereIn('status', ['ready', 'approved'])->update(['status' => 'superseded']);
        $system = HsSystem::query()->findOrFail($p->system_id);
        $system->current_prototype_id = $p->id;
        if (in_array($system->status, ['prototyping', 'planning', 'draft'], true)) {
            $system->status = 'developing';
        }
        $system->save();
        $s = HsPmSession::query()->find($p->session_id);
        if ($s !== null) {
            $this->emit->emit($s, 'prototype', ['id' => $p->id, 'version' => $p->version, 'status' => 'approved']);
            $this->emit->card($s, 'prototype', "原型 v{$p->version} 已批准", ['prototype_id' => $p->id, 'version' => $p->version, 'approved' => true]);
            $this->emit->message($s, 'assistant', 'text', "原型 v{$p->version} 已批准，系统进入开发阶段（第 4 批）。");
        }
    }

    // ------------------------------------------------------------------

    /**
     * lint → 回修 → vue-tsc + vite → 报错回修，最多 max_build_fixes 轮；修不好抛异常。
     *
     * @param  array<string, list<string>>  $pageFiles  page key → files
     * @return array<string, list<string>>
     */
    private function lintAndBuild(HsPmSession $s, HsPrototype $p, array $spec, string $web, array $pageFiles): array
    {
        $maxFix = max(0, (int) config('hardsys.proto.max_build_fixes', 2));
        $slug = HsSystem::query()->whereKey($p->system_id)->value('slug');
        $builds = 0;
        $lintFixes = 0;
        for ($attempt = 0; ;) {
            // lint：按页（lint 回修不占构建回修的次数，各自最多 maxFix 轮）
            $lintErrors = [];
            foreach ($pageFiles as $key => $files) {
                $page = $this->pageByKey($spec, $key);
                $r = $this->lint->check($web, $files, $page['file'] ?? null);
                if (! $r['ok']) {
                    $lintErrors[$key] = $r['errors'];
                }
            }
            if ($lintErrors !== []) {
                if ($lintFixes >= $maxFix) {
                    throw new RuntimeException('静态检查未通过：'.ProtoLint::describe(array_merge(...array_values($lintErrors))));
                }
                $lintFixes++;
                $this->emit->log($s, '静态检查发现问题（'.implode(', ', array_keys($lintErrors)).'），回修');
                foreach ($lintErrors as $key => $errs) {
                    $page = $this->pageByKey($spec, $key);
                    if ($page === null) {
                        continue;
                    }
                    $r = $this->gen->fixPage($s, $web, $spec, $page, "静态检查未通过（必须全部消除）：\n".ProtoLint::describe($errs), $pageFiles[$key]);
                    if (! $r['error']) {
                        $pageFiles[$key] = array_values(array_unique(array_merge($pageFiles[$key], $r['files'])));
                    }
                }

                continue;
            }
            // 构建
            $builds++;
            $b = $this->builder->build((string) $slug, $p->version);
            $typeOk = (bool) ($b['typecheck'] ?? $b['ok']);
            $scores = (array) $p->scores;
            $scores['build'] = ['ok' => $b['ok'], 'typecheck' => $typeOk, 'ms' => $b['ms'], 'stage' => $b['stage'], 'attempt' => $builds,
                'type_errors' => $typeOk ? 0 : preg_match_all('/error TS\d+/', $b['output'])];
            $p->forceFill(['scores' => $scores])->save();
            if ($b['ok'] && $typeOk) {
                $this->emit->log($s, sprintf('构建通过（%.1fs）', $b['ms'] / 1000));

                return $pageFiles;
            }
            if ($attempt >= $maxFix) {
                if ($b['ok']) {
                    // vite 出了产物、只是类型没过：原型是给人看的，降级放行，错误留在 scores.build 里给工作台展示
                    $this->emit->log($s, sprintf('类型检查仍有 %d 处错误，回修次数用完，按 vite 产物继续（%.1fs）', $scores['build']['type_errors'], $b['ms'] / 1000), 'warn');

                    return $pageFiles;
                }
                throw new RuntimeException("构建失败（{$b['stage']}）：\n".mb_substr($b['output'], 0, 1500));
            }
            $attempt++;
            // 报错里提到的文件 → 归属到页；归不到的喂给第一个页
            $errFiles = ProtoBuilder::filesInErrors($b['output']);
            $targets = [];
            foreach ($pageFiles as $key => $files) {
                foreach ($errFiles as $f) {
                    if (in_array($f, $files, true) || str_starts_with($f, 'src/pages/'.strtolower($key))) {
                        $targets[$key] = true;
                    }
                }
            }
            if ($targets === []) {
                $targets[array_key_first($pageFiles)] = true;
            }
            $this->emit->log($s, "构建失败（{$b['stage']}），回修：".implode(', ', array_keys($targets)), 'warn');
            foreach (array_keys($targets) as $key) {
                $page = $this->pageByKey($spec, $key);
                if ($page === null) {
                    continue;
                }
                // 只给这页自己文件的报错（别的页的错会让模型去「修」不归它管的文件）；一行都筛不出来才给全文
                $own = array_values(array_filter(preg_split('/\R/', $b['output']) ?: [], function (string $line) use ($pageFiles, $key): bool {
                    foreach ($pageFiles[$key] as $f) {
                        if (str_contains($line, $f)) {
                            return true;
                        }
                    }

                    return false;
                }));
                $errText = $own !== [] ? implode("\n", array_slice($own, 0, 40)) : $b['output'];
                $r = $this->gen->fixPage($s, $web, $spec, $page, "构建报错（{$b['stage']}），请修到能通过 vue-tsc --noEmit 与 vite build（src/proto/*、src/hs/* 是壳文件不可改，报错指向它们时改你这边的用法）：\n".$errText, $pageFiles[$key]);
                if (! $r['error']) {
                    $pageFiles[$key] = array_values(array_unique(array_merge($pageFiles[$key], $r['files'])));
                }
            }
        }
    }

    /** @return array{avg: float, pages: array<string, mixed>, failed: list<string>} */
    private function shootAndJudge(HsPmSession $s, HsPrototype $p, array $spec, string $slug): array
    {
        $plan = Screenshotter::plan($spec);
        $shotsDir = $this->builder->shotsDir($slug, $p->version);
        $r = $this->shots->shoot($slug, $p->version, $this->builder->distDir($slug, $p->version), $shotsDir, $plan);
        $scores = (array) $p->scores;
        $scores['shots'] = ['ok' => $r['ok'], 'ms' => $r['ms'], 'error' => $r['error']];
        $p->forceFill(['shots' => array_map(fn (array $x): array => ['page' => $x['page'], 'role' => $x['role'], 'file' => $x['file'], 'ok' => $x['ok'], 'errors' => $x['errors']], $r['shots']), 'scores' => $scores])->save();
        if ($r['shots'] === []) {
            throw new RuntimeException('截图失败：'.($r['error'] ?? '无输出'));
        }
        $okCount = count(array_filter($r['shots'], fn (array $x): bool => $x['ok']));
        $this->emit->log($s, sprintf('截图 %d/%d 张成功（%.1fs）', $okCount, count($r['shots']), $r['ms'] / 1000));
        $this->step($s, $p, 'judging', '评审打分', 0.65);
        $previous = is_array($scores['judge'] ?? null) ? $scores['judge'] : null;
        $judge = $this->judge->judge($s, $spec, $shotsDir, $r['shots'], $previous);
        if ($judge['carried'] !== []) {
            $this->emit->log($s, '评审漏回 '.count($judge['carried']).' 张（'.implode(', ', $judge['carried']).'），沿用上一轮分数', 'warn');
        } elseif ($judge['failed'] !== []) {
            $this->emit->log($s, '评审漏回 '.count($judge['failed']).' 张（'.implode(', ', $judge['failed']).'），本轮不计入平均', 'warn');
        }

        return $judge;
    }

    /** 对话改原型：把新规格的页面清单回写成计划书新版本（程序生成第 5 节，不再问模型） */
    private function syncPlan(HsPmSession $s, HsPlan $plan, HsPrototype $p, array $spec): void
    {
        $data = (array) $plan->data;
        $data['pages'] = array_map(fn (array $pg): array => [
            'menu' => $pg['title'], 'name' => $pg['title'], 'features' => array_values(array_filter([$pg['description']])),
            'actions' => array_map(fn (array $a): array => ['action' => $a['label'], 'roles' => array_values(array_map(fn (array $r): string => $r['name'], array_filter($spec['roles'], fn (array $r): bool => $a['permission'] === null || in_array($a['permission'], $r['permissions'], true))))], $pg['actions']),
            'refs' => $pg['refs'],
        ], $spec['pages']);
        $md = "## 5. 页面清单\n\n";
        foreach ($spec['pages'] as $pg) {
            $md .= "- **{$pg['title']}**（{$pg['path']}，{$pg['kind']}）".($pg['permission'] ? "，权限 `{$pg['permission']}`" : '').($pg['description'] !== '' ? "：{$pg['description']}" : '');
            if ($pg['actions'] !== []) {
                $md .= '；按钮：'.implode('、', array_map(fn (array $a): string => $a['label'].($a['permission'] ? "(`{$a['permission']}`)" : ''), $pg['actions']));
            }
            $md .= ($pg['refs'] !== [] ? ' ['.implode('] [', $pg['refs']).']' : '')."\n";
        }
        $md .= "\n> 本节由原型 v{$p->version} 回写（用户修改意见：".mb_substr((string) $p->revision_note, 0, 200).'）'."\n\n";
        $markdown = (string) $plan->markdown;
        $new = preg_match('/^## 5\. 页面清单.*?(?=^## 6\. )/ms', $markdown) ? preg_replace('/^## 5\. 页面清单.*?(?=^## 6\. )/ms', $md, $markdown, 1) : $markdown."\n\n".$md;
        HsPlan::query()->where('system_id', $plan->system_id)->where('status', 'approved')->update(['status' => 'superseded']);
        $np = HsPlan::query()->create([
            'system_id' => $plan->system_id, 'session_id' => $plan->session_id, 'version' => (int) HsPlan::query()->where('system_id', $plan->system_id)->max('version') + 1,
            'markdown' => $new, 'data' => $data, 'status' => 'approved', 'approved_by' => $plan->approved_by, 'approved_at' => now(),
            'review' => ['source' => 'prototype', 'prototype_id' => $p->id, 'note' => $p->revision_note, 'based_on' => $plan->id],
        ]);
        HsSystem::query()->whereKey($plan->system_id)->update(['current_plan_id' => $np->id]);
        $p->forceFill(['plan_id' => $np->id])->save();
        $this->emit->emit($s, 'plan', ['id' => $np->id, 'version' => $np->version, 'status' => 'approved', 'source' => 'prototype']);
        $this->emit->log($s, "计划书第 5 节已按原型修改回写为 v{$np->version}");
    }

    private function step(HsPmSession $s, HsPrototype $p, string $status, string $step, ?float $progress = null): void
    {
        if ($p->status !== $status) {
            $p->forceFill(['status' => $status])->save();
        }
        $this->emit->emit($s, 'prototype', ['id' => $p->id, 'version' => $p->version, 'status' => $status, 'step' => $step, 'progress' => $progress]);
    }

    /** @return array<string, mixed>|null */
    private function pageByKey(array $spec, string $key): ?array
    {
        foreach ($spec['pages'] as $p) {
            if ($p['key'] === $key) {
                return $p;
            }
        }

        return null;
    }

    /** @param list<string> $files  @return list<array{path: string, bytes: int}> */
    private function fileList(string $web, array $files): array
    {
        $out = [];
        foreach (array_unique($files) as $f) {
            $abs = $web.'/'.$f;
            $out[] = ['path' => $f, 'bytes' => is_file($abs) ? (int) filesize($abs) : 0];
        }

        return $out;
    }
}
