<?php

namespace App\Billing;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Models\AiGenSession;
use App\Support\Billing\BillingDenied;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * 统一点数的 AI 闸门（config/points.php，AI_POINTS_MODE）：PlanGate 在点数模式下用它代替「算力点判额 + 预占」。
 *
 *  开工前：按动作向 billing 冻结点数（点数不够 → 402，原样透给前端，不开工）；
 *  请求结束：
 *    - 失败（4xx / 5xx / 控制器说没开工）→ 全退；
 *    - 同步、流式：这次请求里真的调成了模型 → 结算（问答按实际读写字数，超长加点）；一次模型都没调成 → 全退；
 *    - 202 已受理（后台跑的批量小工具等）→ 按受理时的单位数结算；
 *    - 搭系统（流水线开工）：冻结留着，后台任务跑完（RunPipelineJob → finishBuild）成了结算、失败 / 停止全退。
 *  重试只扣一次：冻结的幂等键按「同一个人 + 同一个操作 + 客户端带的 Idempotency-Key / X-Request-Id」取；
 *  搭系统同一个会话同时只有一笔冻结，推进 / 重连流不再冻结。
 */
class PointsGate
{
    public const ATTR = 'ai_points_hold';

    public function __construct(
        private readonly PointsClient $client,
        private readonly UsageContext $context,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('points.enabled');
    }

    /** 这个请求扣哪个动作；null = 不扣点 */
    public static function actionFor(string $rel, string $scene): ?string
    {
        foreach ((array) config('points.route_actions', []) as $pattern => $action) {
            if (preg_match($pattern, $rel) === 1) {
                return $action;
            }
        }
        $map = (array) config('points.scene_actions', []);

        return array_key_exists($scene, $map) ? $map[$scene] : 'ai_ask';
    }

    public static function buildCacheKey(int $sessionId): string
    {
        return 'points:build:'.$sessionId;
    }

    /**
     * 开工前冻结。返回 null = 放行（冻结信息挂在请求属性上）；返回 Response = 拦下（点数不够 / billing 不通的大任务）。
     */
    public function begin(Request $request, string $rel, string $scene, int $companyId, int $userId, string $actionKey): ?Response
    {
        $action = self::actionFor($rel, $scene);
        if (! $this->client->enabled()) {
            return null;
        }
        $overFree = false;
        if ($action === null && $scene === 'generate' && ($cap = (int) config('points.generate_free_monthly', 300)) > 0) {
            // 复测 M7：搭系统前的规划 / 澄清 / 空白会话第一句话算在搭系统报价里，不单独扣点；
            // 但每家企业每月只免费 N 次（看不见的防滥用线），超过后每次按「问答」扣点——只聊不搭不能无限白用模型
            $k = 'points:gen-free:'.$companyId.':'.now()->format('Ym');
            Cache::add($k, 0, 40 * 86400);
            if ((int) Cache::increment($k) > $cap) {
                $action = 'ai_ask';
                $overFree = true;
            }
        }
        if ($action === null) {
            return null;
        }
        $units = 1.0;
        $body = ['action' => $action, 'request_id' => $this->requestId($request)];
        $build = $action === 'ai_build';
        $sessionId = (int) $request->route('session', 0);
        if ($build && $sessionId > 0) {
            // 同一个会话已经有一笔搭建冻结：推进 / 重连不再冻结
            if (Cache::get(self::buildCacheKey($sessionId)) !== null) {
                return null;
            }
            $forms = $this->formsToBuild($companyId, $sessionId);
            if ($forms === null) {
                return null; // 字段已经生成过（改完一句话接着重查）：改动按「改系统」收过了，这里不再收
            }
            $units = (float) max((int) config('points.build_default_forms', 0), $forms);
            $body['description'] = 'AI 搭建系统，'.$forms.' 张表单';
            $body['ref_type'] = 'gen_session';
            $body['ref_id'] = (string) $sessionId;
        } elseif ($action === 'ai_build') {
            $body['description'] = 'AI 搭建系统';
        } elseif ($overFree) {
            $body['description'] = '搭系统前的规划、澄清对话（本月免费次数已用完，按问答计）';
        }
        if ($rel === 'tools/*/batch') {
            $units = (float) max(1, count((array) $request->input('items', [])));
        }
        $body['units'] = $units;
        if (($hp = (int) config('points.hold_points.'.$action, 0)) > 0) {
            $body['hold_points'] = $hp;
        }
        // 搭系统、小工具（可能进后台跑）冻结一天，跑完收尾；其他半小时
        $body['ttl_seconds'] = $build || str_starts_with($rel, 'tools/') ? (int) config('points.build_hold_ttl', 86400) : (int) config('points.hold_ttl', 1800);
        $client = trim((string) ($request->headers->get('Idempotency-Key') ?? $request->headers->get('X-Request-Id') ?? ''));
        $body['idempotency_key'] = $build && $sessionId > 0
            ? 'ai:build:'.$sessionId.':'.($client !== '' ? sha1($client) : Str::ulid())
            : 'ai:'.($client !== '' && strlen($client) <= 200 ? sha1($actionKey.'|'.$client) : Str::ulid());

        // 复测 M3：同一个 Idempotency-Key 的请求同时只放一个进来开工（占位锁），
        // 其余直接 409，免得几个并发请求共用一笔冻结、一次扣点换多次 AI 回答
        $inflight = null;
        if (! $build && $client !== '') {
            $inflight = 'points:inflight:'.sha1($body['idempotency_key']);
            if (! Cache::add($inflight, 1, (int) config('points.inflight_ttl', 900))) {
                return response()->json(['code' => 'REQUEST_IN_PROGRESS', 'message' => '同一个请求正在处理，请等它完成后再试', 'data' => null], 409);
            }
        }
        try {
            $r = $this->client->hold($companyId, $userId, $body);
        } catch (BillingDenied $e) {
            $inflight !== null && Cache::forget($inflight);

            return $e->toResponse();
        } catch (Throwable $e) {
            $inflight !== null && Cache::forget($inflight);

            throw $e;
        }
        if ($r === null) {
            // billing 不通：大任务（搭系统、报告）不开工，小操作放行（这一次不扣点，日志留痕）
            if ($build || $action === 'ai_report') {
                return BillingDenied::unavailable()->toResponse();
            }
            Log::warning('ai.points.hold_skipped', ['company_id' => $companyId, 'action' => $action]);

            return null;
        }
        if (! empty($r['free']) || empty($r['hold_id'])) {
            // 不扣点 / billing 不通放行：占位锁留到 TTL 也无妨，这里先放掉
            $inflight !== null && Cache::forget($inflight);

            return null;
        }
        $request->attributes->set(self::ATTR, [
            'hold_id' => (int) $r['hold_id'], 'company_id' => $companyId, 'user_id' => $userId, 'action' => $action,
            'build' => $build && $sessionId > 0, 'session_id' => $sessionId, 'units' => $units, 'done' => false, 'inflight' => $inflight,
        ]);
        if ($build && $sessionId > 0) {
            Cache::put(self::buildCacheKey($sessionId), ['hold_id' => (int) $r['hold_id'], 'company_id' => $companyId, 'user_id' => $userId], (int) config('points.build_hold_ttl', 86400));
        }

        return null;
    }

    /** 还没生成字段的会话要建几张表单；已经生成过返回 null */
    private function formsToBuild(int $companyId, int $sessionId): ?int
    {
        try {
            $session = AiGenSession::query()->where('company_id', $companyId)->whereKey($sessionId)->first();
            if ($session === null) {
                return 0;
            }
            $bp = app(BlueprintRepository::class)->latest($session);

            return $bp->forms() !== [] ? null : count($bp->formColumns());
        } catch (Throwable) {
            return 0;
        }
    }

    private function requestId(Request $request): string
    {
        $id = trim((string) ($request->headers->get('X-Request-Id') ?? ''));

        return mb_substr($id !== '' ? $id : (string) Str::uuid(), 0, 128);
    }

    /** 控制器返回以后：失败退；同步做完的结算；流式的等 terminate；搭系统留给后台任务 */
    public function afterResponse(Request $request, Response $response, bool $noCharge): void
    {
        $h = $request->attributes->get(self::ATTR);
        if (! is_array($h) || $h['done']) {
            return;
        }
        if ($response->getStatusCode() >= 400 || $noCharge) {
            $this->cancel($request, $h);

            return;
        }
        if ($h['build']) {
            return; // RunPipelineJob 跑完结算
        }
        if ($response instanceof StreamedResponse) {
            return; // 流式：回答在发送过程中才生成，terminate 再算
        }
        $this->finish($request, $response);
    }

    /** 请求整个结束（流式回答已经推完）：还没结算的在这里结算 / 退回 */
    public function terminate(Request $request, Response $response): void
    {
        $h = $request->attributes->get(self::ATTR);
        if (! is_array($h) || $h['done'] || $h['build']) {
            return;
        }
        $this->finish($request, $response);
    }

    /** 请求抛了异常：全退（搭系统那一笔也退，后台任务没派出去） */
    public function abort(Request $request): void
    {
        $h = $request->attributes->get(self::ATTR);
        if (is_array($h) && ! $h['done']) {
            $this->cancel($request, $h);
        }
    }

    private function finish(Request $request, Response $response): void
    {
        $h = $request->attributes->get(self::ATTR);
        if ($response->getStatusCode() === 202) {
            // 已受理、后台跑（批量小工具、工作流 / 隐患识别小工具）：冻结交给后台任务收尾，
            // 跑完按成功的条数结算、失败的退（RunToolBatchJob / RunToolWorkflowJob → finishToolBatch / finishToolRun）
            if ($this->deferToJob($request, $response, $h)) {
                return;
            }
            $this->settle($request, $h, 0);

            return;
        }
        $spent = $this->context->hasCompany() ? $this->context->spent() : 0.0;
        if ($spent <= 0.0) {
            $this->cancel($request, $h); // 一次模型都没调成：AI 没答出来，冻结全退

            return;
        }
        $tpp = max(1, (int) config('deepseek.quota.tokens_per_point', 1000));
        $this->settle($request, $h, (int) round($spent * $tpp * (float) config('points.chars_per_token', 1)));
    }

    /** @param array<string, mixed> $h */
    private static function releaseInflight(array $h): void
    {
        if (! empty($h['inflight'])) {
            Cache::forget((string) $h['inflight']);
        }
    }

    public static function toolRunKey(int $runId): string
    {
        return 'points:tool-run:'.$runId;
    }

    public static function toolBatchKey(int $batchId): string
    {
        return 'points:tool-batch:'.$batchId;
    }

    /**
     * 202 回包里认出后台任务（data.run_id = 单次异步运行，tools/{id}/batch 的 data.id = 批量），把冻结挂到它上面。
     *
     * @param  array<string, mixed>  $h
     */
    private function deferToJob(Request $request, Response $response, array $h): bool
    {
        $json = json_decode((string) $response->getContent(), true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $rel = \App\Http\Support\RouteRel::of($request) ?? '';
        $key = null;
        if ($rel === 'tools/*/batch' && (int) ($data['id'] ?? 0) > 0) {
            $key = self::toolBatchKey((int) $data['id']);
        } elseif ((int) ($data['run_id'] ?? 0) > 0) {
            $key = self::toolRunKey((int) $data['run_id']);
        }
        if ($key === null) {
            return false;
        }
        $h['done'] = true;
        $request->attributes->set(self::ATTR, $h);
        self::releaseInflight($h);
        Cache::put($key, ['hold_id' => (int) $h['hold_id'], 'company_id' => (int) $h['company_id'], 'user_id' => (int) $h['user_id'], 'units' => (float) $h['units']],
            (int) config('points.build_hold_ttl', 86400));
        // 任务可能在回包之前就已经跑完（同步队列）：那时它找不到冻结，这里补一次收尾
        if ($rel === 'tools/*/batch') {
            self::finishToolBatch((int) $data['id']);
        } else {
            self::finishToolRun((int) $data['run_id']);
        }

        return true;
    }

    /** 异步单次运行结束：成了结算，失败退；还在跑的不动 */
    public static function finishToolRun(int $runId): void
    {
        if (! self::enabled() || $runId <= 0 || ! is_array($h = Cache::get(self::toolRunKey($runId)))) {
            return;
        }
        try {
            $status = (string) \App\Models\AiToolRun::query()->whereKey($runId)->value('status');
            $client = app(PointsClient::class);
            if ($status === \App\Models\AiToolRun::STATUS_SUCCEEDED) {
                $client->settle((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id']);
            } elseif ($status === \App\Models\AiToolRun::STATUS_FAILED || $status === '') {
                $client->cancel((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id']);
            } else {
                return;
            }
            Cache::forget(self::toolRunKey($runId));
        } catch (Throwable $e) {
            Log::error('ai.points.tool_run_finish_failed', ['run_id' => $runId, 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }

    /** 批量运行结束：按成功的条数结算（失败、取消没跑的不收），一条都没成就全退；还在跑的不动 */
    public static function finishToolBatch(int $batchId): void
    {
        if (! self::enabled() || $batchId <= 0 || ! is_array($h = Cache::get(self::toolBatchKey($batchId)))) {
            return;
        }
        try {
            $b = \App\Models\AiToolBatch::query()->find($batchId);
            $done = [\App\Models\AiToolBatch::STATUS_SUCCEEDED, \App\Models\AiToolBatch::STATUS_FAILED, \App\Models\AiToolBatch::STATUS_CANCELLED];
            if ($b !== null && ! in_array($b->status, $done, true)) {
                return;
            }
            $ok = $b === null ? 0 : (int) $b->succeeded_count;
            $client = app(PointsClient::class);
            if ($ok > 0) {
                $client->settle((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id'], ['units' => min($ok, max(1, (int) $h['units']))]);
            } else {
                $client->cancel((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id']);
            }
            Cache::forget(self::toolBatchKey($batchId));
        } catch (Throwable $e) {
            Log::error('ai.points.tool_batch_finish_failed', ['batch_id' => $batchId, 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }

    /**
     * 隐患识别（HazardStep）：调外部接口前单独冻结 hazard 5 点，成了结算、失败退；余额不够抛 BillingDenied。
     * 返回冻结号；不在点数模式 / billing 不通返回 null（照常跑，不扣）。
     *
     * @throws \App\Support\Billing\BillingDenied
     */
    public static function holdFixed(int $companyId, int $userId, string $action, string $key, string $description): ?int
    {
        if (! self::enabled() || $companyId <= 0) {
            return null;
        }
        $client = app(PointsClient::class);
        $r = $client->hold($companyId, $userId, ['action' => $action, 'units' => 1, 'idempotency_key' => $key, 'description' => $description,
            'ttl_seconds' => (int) config('points.hold_ttl', 1800)]);
        if ($r === null || ! empty($r['free']) || empty($r['hold_id'])) {
            return null;
        }

        return (int) $r['hold_id'];
    }

    public static function finishFixed(int $companyId, int $userId, ?int $holdId, bool $ok): void
    {
        if ($holdId === null) {
            return;
        }
        try {
            $client = app(PointsClient::class);
            $ok ? $client->settle($companyId, $userId, $holdId) : $client->cancel($companyId, $userId, $holdId);
        } catch (Throwable $e) {
            Log::error('ai.points.fixed_finish_failed', ['hold_id' => $holdId, 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }

    /** @param array<string, mixed> $h */
    private function settle(Request $request, array $h, int $chars): void
    {
        $h['done'] = true;
        $request->attributes->set(self::ATTR, $h);
        self::releaseInflight($h);
        try {
            $this->client->settle((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id'], $chars > 0 ? ['chars' => $chars] : []);
        } catch (Throwable $e) {
            Log::error('ai.points.settle_failed', ['hold_id' => $h['hold_id'], 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }

    /** @param array<string, mixed> $h */
    private function cancel(Request $request, array $h): void
    {
        $h['done'] = true;
        $request->attributes->set(self::ATTR, $h);
        self::releaseInflight($h);
        if ($h['build'] && $h['session_id'] > 0) {
            Cache::forget(self::buildCacheKey((int) $h['session_id']));
        }
        try {
            $this->client->cancel((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id']);
        } catch (Throwable $e) {
            Log::warning('ai.points.cancel_failed', ['hold_id' => $h['hold_id'], 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }

    /**
     * 搭系统的后台任务结束（RunPipelineJob 的 finally）：做完了结算，失败 / 停止全退，还没做完（等客户确认等）留着。
     */
    public static function finishBuild(int $sessionId): void
    {
        if (! self::enabled() || $sessionId <= 0) {
            return;
        }
        $h = Cache::get(self::buildCacheKey($sessionId));
        if (! is_array($h)) {
            return;
        }
        try {
            $session = AiGenSession::query()->find($sessionId);
            $status = $session === null ? PipelineProgress::FAILED : (string) (PipelineProgress::current($session)['status'] ?? '');
            $client = app(PointsClient::class);
            if ($status === PipelineProgress::DONE) {
                $client->settle((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id']);
            } elseif (in_array($status, [PipelineProgress::FAILED, PipelineProgress::ABORTED], true)) {
                $client->cancel((int) $h['company_id'], (int) $h['user_id'], (int) $h['hold_id']);
            } else {
                return;
            }
            Cache::forget(self::buildCacheKey($sessionId));
        } catch (Throwable $e) {
            Log::error('ai.points.build_finish_failed', ['session_id' => $sessionId, 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);
        }
    }

    /** 目录确认卡用：这么多张表单报价多少点（价目表问 billing，问不到按 2 点 / 张、起步 20 点） */
    public function buildPoints(int $forms): int
    {
        $p = $this->client->prices()['ai_build'] ?? null;
        $per = (int) ($p['points'] ?? 2);
        $min = (int) ($p['min_points'] ?? 20);

        return max($min, max(0, $forms) * $per);
    }

    /** 现在还能用多少点（不限 / 问不到 = null；缓存 15 秒） */
    public function available(int $companyId): ?float
    {
        try {
            $r = Cache::remember('points:avail:'.$companyId, 15, fn () => $this->client->quote($companyId, 'ai_ask', 1));
        } catch (Throwable) {
            return null;
        }
        $a = is_array($r) ? (int) ($r['available'] ?? -1) : -1;

        return $a < 0 ? null : (float) $a;
    }
}
