# P-A 接入点补丁（D3-1～D3-5）

契约 43 的 A 块要在 `ChatService` / `ProposalService` 里接 5 个点。做 A 块时这两个文件由 D3 在改，所以**没动**，先用过渡办法跑通（见下面「过渡办法」）。D3 已经结束，这里是合并的人照着贴的补丁，精确到方法和代码片段。行号按 2026-12-17 工作区的版本，仅供定位，以锚点代码为准。

前置：A 块文件都已在工作区（`app/Domain/Generation/Plan/*`、`AiGenPlan`、两个迁移、`PlanController`、`routes/studio_plan.php`）。`PlanService` 可直接注入，构造参数只有 `BlueprintRepository`、`SessionService`。

---

## D3-1 `ChatService::chat()`：计划模式下 QUICK_EDIT 也出方案卡

位置：`app/Domain/Generation/Chat/ChatService.php`，`chat()` 里 `$intent = $this->router->route($session, $context);` 之后、`Log::info('ai.chat.routed', …)` 之前（约 112 行）。

```php
use App\Domain\Generation\Plan\EditMode;   // 文件头

        $intent = $this->router->route($session, $context);

        // 契约 43 · 5.1 / D3-1：计划模式下「直接改」也先出方案卡（原型能看），其它意图不变
        if ($intent->kind === Intent::QUICK_EDIT && EditMode::effective($session) === EditMode::PLAN) {
            $intent = new Intent(Intent::PROPOSAL, $intent->confidence, $intent->reason.'（计划模式：先出方案）', $intent->reply, 'plan_mode');
        }
```

注：`Intent` 是只读值对象（`kind, confidence, reason, reply, source`），没有 `withKind()`，所以 new 一个；`source='plan_mode'` 方便日志区分。`EditMode::effective()` 在不适用阶段（首次搭建、流水线中、有工作稿）返回 `direct`，所以不会影响首次搭建。

测试（接上后补）：T-A3——`PUT edit-mode = plan` 后发一句会被判成 QUICK_EDIT 的话（StudioChatTest 里现成的那几句），断言出的是 `kind=proposal` 的方案卡、`ai_gen_blueprints` 行数不变。

## D3-2 `ProposalService::generate()`：出方案时就存计划 + 给模型看引用关系

1）构造函数加一个依赖（约 34 行）：

```php
use App\Domain\Generation\Plan\PlanService;   // 文件头

    public function __construct(
        private readonly GenerationRunner $runner,
        ...
        private readonly PlanService $plans,     // 新增，放最后
    ) {}
```

2）`generate()` 里拼完 `$context` 之后（约 256 行 `$context['refinement'] = $refinement;` 下一行）：

```php
        // 契约 43 · 9.2：单据之间谁用了谁。键名用 plan_reference_text，
        // 不能用契约原写的 reference_text——那是 ModifyService::context() 已有的附件 / 硬要求段，会被覆盖
        $context['plan_reference_text'] = $this->plans->referenceText($current);
```

`ProposalPrompt` 已经会渲染这个键（A 块改好了），没有这个键时什么都不加。

3）`AiGenProposal::query()->create([...])` 之后、`recordMessage` 之前（约 322 行）：

```php
        // 契约 43 · D3-2：方案落库就存计划（失败只记日志，不影响方案本身；读原型时 ensure() 会补建）
        $this->plans->capture($session, $proposal, $current, $value['preview'] ?? null, $previous);
```

`$value['preview']` 是 interpret 时已经试应用好的候选蓝图（`disclose()` 也在用），传进去可以省一次试应用；不是 `Blueprint` 实例时 `capture()` 自己再试一次。确认卡（`confirm_destructive`）`capture()` 自己会跳过。

## D3-3 `ProposalService::accept()`：执行前拦（过期 / 有会失效项 / 原型对不上）

1）签名加可选参数：

```php
    public function accept(AiGenProposal $proposal, ?int $userId, ?string $previewHash = null): array
```

2）位置：`$after` / `$diff` 算完之后、`ChangeGuard::inspect(...)` 之前（约 157～161 行之间）：

```php
        // 契约 43 · 5.1 / D3-3：计划过期、还有会失效项没处理、原型和现在对不上 → 不落版本，回一句话
        if (($blocked = $this->plans->blockAccept($proposal, $previewHash)) !== null) {
            return $blocked;
        }
```

`blockAccept()` 的返回值和 `accept()` 失败分支同形（`proposal / record=null / reply / ops / notes / resume_stage / rejected[]`），另带 `focus_form`、`preview_hash` 两个键；它自己落一条 system 回复消息。它内部会 `ensure()` + `rebase()`，不依赖这里的 `$after`，所以放在 interpret 失败分支之后即可。

3）`ChatController::accept()` 改成把 `preview_hash` 传下去，并**删掉过渡拦截**（否则查两遍、落两条消息）：

```php
        // 删掉这一段 ↓
        if ($target->isPending()) {
            $blocked = $this->plans->blockAccept($target, $data['preview_hash'] ?? null);
            ...
        }
        // 改成
        $result = $this->proposals->accept($target, $this->userId($request), $data['preview_hash'] ?? null);
```

`respond()` 里 `focus_form` / `preview_hash` 两个键照留：`acceptedPayload($result)` 之后用 `+ ['focus_form' => $result['focus_form'] ?? null, 'preview_hash' => $result['preview_hash'] ?? null]` 带出去。

## D3-4 `ProposalService::accept()`：和原型对账 + 标 confirmed

1）`$report = ExecutionReport::build(...)` 之后、`$value['reply'] = $report['reply'];` 之前（约 192 行）：

```php
        // 契约 43 · 6.4 / D3-4：「和原型对账」插在撤回提示之前，结果写进 payload.audit.plan
        $report = $this->plans->reconcile($proposal, $current, $after, $diff, $report);
```

2）`$proposal->update(['status' => STATUS_ACCEPTED, ...])` 之后（约 210 行）：

```php
        $this->plans->confirm($proposal, $result['record'], $userId);
```

3）`ChatController::accept()` 里过渡期的 `$this->plans->confirm(...)` 那三行删掉（`confirm()` 本身幂等，留着也不出错，但没必要）。

接上后 `ExecutionReport::recheckText` 若要用「新单据是预计的」，读 `audit.plan.estimated_forms`（A 块没改 `ExecutionReport.php`，不是我的文件）。

## D3-5 `ProposalService::reject()`：标 abandoned

`$proposal->update(['status' => STATUS_REJECTED]);` 之后：

```php
        $this->plans->abandon($proposal);
```

然后 `ChatController::reject()` 里过渡期的 `$this->plans->abandon($rejected);` 删掉（同样幂等）。

---

## 过渡办法（现在的样子，接上后哪些要删）

| 接入点 | 现在由谁兜着 | 接上后 |
|---|---|---|
| D3-1 | 无（计划模式下 QUICK_EDIT 仍直接改） | — |
| D3-2 | `PlanService::ensure()` 读原型 / 方案卡 / 点「就这样做」时懒建计划；基准取「创建时间不晚于方案」的最近蓝图版本 | 懒建保留（老方案还要用） |
| D3-3 | `ChatController::accept()` 先调 `blockAccept()` | 删 ChatController 里那段 |
| D3-4 | `ChatController::accept()` 成功后调 `confirm()`；对账结果只存进 `ai_gen_plans.reconcile_json`，回复里没有对账段 | 删 ChatController 里那三行 |
| D3-5 | `ChatController::reject()` 调 `abandon()`；另外 `ensure()` 按方案状态补标 | 删 ChatController 里那行 |

另外 `ensure()` 里「方案还在、蓝图在方案之后又变过、没人看过原型」时直接拿当前蓝图当基准（不标 base_changed 过期），这是为了让过渡期老入口（说「行」）不被意外拦住；D3-2 接上后计划在出方案时就建好，这个分支基本走不到。
