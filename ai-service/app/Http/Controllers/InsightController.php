<?php

namespace App\Http\Controllers;

use App\Billing\QuotaException;
use App\Http\Concerns\LimitsStreams;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Middleware\PlanGate;
use App\Insight\InsightService;
use App\Insight\Semantic\SemanticCardRepository;
use App\Insight\Semantic\SemanticEnricher;
use App\Models\AiInsightSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * AI 问数：系统清单、语义卡刷新、会话与轮次、流式问答。
 * 网关把 /api/v1/ai-generator/insight/* 透传到这里的 /api/v1/ai/insight/*。
 */
class InsightController extends Controller
{
    use LimitsStreams;
    use ResolvesRequestContext;

    public function __construct(
        private readonly InsightService $insight,
        private readonly SemanticCardRepository $cards,
    ) {}

    // ---------- 系统 / 语义卡 ----------

    public function systems(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->insight->systems($this->companyId($request))]);
    }

    public function semantics(Request $request, int $app): JsonResponse
    {
        $companyId = $this->companyId($request);
        $cards = $this->insight->cardsFor($companyId, $app);

        return response()->json(['data' => $cards->map(fn ($card): array => [
            'form_key' => $card->formKey(),
            'name' => $card->name,
            'node_type' => $card->node_type,
            'column_id' => $card->column_id,
            'definition_id' => $card->definition_id,
            'source' => $card->source,
            'stale' => $card->stale,
            'purpose' => $card->card['purpose'] ?? '',
            'synonyms' => $card->card['synonyms'] ?? [],
            'business_date_field' => $card->card['business_date_field'] ?? null,
            'fields' => count($card->card['fields'] ?? []),
            'metrics' => $card->card['metrics'] ?? [],
            'dimensions' => $card->card['dimensions'] ?? [],
            'caveats' => $card->card['caveats'] ?? [],
            'updated_at' => $card->updated_at?->toIso8601String(),
        ])->values()]);
    }

    public function refreshSemantics(Request $request, int $app, SemanticEnricher $enricher): JsonResponse
    {
        $companyId = $this->companyId($request);
        $managed = $this->insight->managedSession($companyId, $app);
        if ($managed === null) {
            throw new NotFoundHttpException('系统不存在或不是 AI 托管系统');
        }

        $source = (string) $request->input('source', 'blueprint');
        $stats = $source === 'designer'
            ? $this->cards->refreshSystem($companyId, $app)
            : $this->cards->syncFromSession($managed);

        $enriched = 0;
        if ($request->boolean('enrich', true)) {
            $enriched = $enricher->enrich($this->cards->forSystem($companyId, $app), $this->insight->systemName($managed));
        }

        return response()->json(['data' => ['source' => $source, 'stats' => $stats, 'enriched' => $enriched]]);
    }

    // ---------- 会话 ----------

    public function sessions(Request $request): JsonResponse
    {
        $systemAppId = (int) $request->query('system', 0);
        $list = $this->insight->sessions($this->companyId($request), $this->userId($request), $systemAppId > 0 ? $systemAppId : null);

        return response()->json(['data' => $list->map(fn (AiInsightSession $s): array => $this->insight->presentSession($s))->values()]);
    }

    public function createSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'system_app_id' => 'required|integer|min:1',
            'title' => 'sometimes|nullable|string|max:100',
        ]);

        try {
            $session = $this->insight->createSession(
                $this->companyId($request),
                $this->userId($request),
                (int) $validated['system_app_id'],
                $validated['title'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->insight->presentSession($session)], 201);
    }

    public function showSession(Request $request, int $session): JsonResponse
    {
        $model = $this->requireSession($request, $session);

        return response()->json(['data' => $this->insight->presentSession($model) + [
            'turns' => $this->insight->turns($model)->map(fn ($t): array => $this->insight->presentTurn($t))->values(),
        ]]);
    }

    public function destroySession(Request $request, int $session): JsonResponse
    {
        $this->insight->deleteSession($this->requireSession($request, $session));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function turns(Request $request, int $session): JsonResponse
    {
        $model = $this->requireSession($request, $session);

        return response()->json(['data' => $this->insight->turns($model)->map(fn ($t): array => $this->insight->presentTurn($t))->values()]);
    }

    // ---------- 提问 ----------

    /** 非流式：一次返回整轮结果（给自动化测试与报告用） */
    public function chat(Request $request, int $session): JsonResponse
    {
        $model = $this->requireSession($request, $session);
        $validated = $request->validate(['question' => 'required|string|max:2000', 'client_id' => 'sometimes|nullable|string|max:64']);
        $clientId = $validated['client_id'] ?? null;
        if ($this->insight->numberTaken($model, $validated['question'], $clientId)) {
            return $this->numberTaken();
        }

        try {
            $turn = $this->insight->ask($model, $validated['question'], static fn () => null, null, $clientId, $request->attributes->get(PlanGate::REPLAY) !== true);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($turn->replayed) {
            // 这一问已经收过（流式那次在跑或跑完了）：没有新开工，这次冻结的点数还回去
            $request->attributes->set(PlanGate::NO_CHARGE, true);
        }

        return response()->json(['data' => $this->insight->presentTurn($turn)], $turn->status === 'failed' ? 502 : 200);
    }

    /**
     * 单轮当前状态。SSE 被中间链路（CDN / 代理）掐断时前端靠它轮询：
     * 运行中的轮次也会带上已落库的步骤、思考和半截回答（InsightService 边跑边存）。
     */
    public function turn(Request $request, int $session, int $turn): JsonResponse
    {
        $model = $this->requireSession($request, $session);
        $target = $this->insight->findTurn($model, $turn);
        if ($target === null) {
            throw new NotFoundHttpException('轮次不存在');
        }

        return response()->json(['data' => $this->insight->presentTurn($target)]);
    }

    /** 用户点「停止」：当前轮次停在半路，已查到的步骤和半截回答保留 */
    public function cancel(Request $request, int $session, int $turn): JsonResponse
    {
        $model = $this->requireSession($request, $session);
        $target = $this->insight->findTurn($model, $turn);
        if ($target === null) {
            throw new NotFoundHttpException('轮次不存在');
        }

        return response()->json(['data' => $this->insight->presentTurn($this->insight->cancel($target))]);
    }

    /** 流式：SSE 事件 turn / intent / thinking / step / answer / answer_reset / evidence / follow_ups / done / cancelled / error */
    public function stream(Request $request, int $session): Response
    {
        $model = $this->requireSession($request, $session);
        $question = (string) $request->input('question', '');
        $clientId = $request->validate(['client_id' => 'sometimes|nullable|string|max:64'])['client_id'] ?? null;
        if ($this->insight->numberTaken($model, $question, $clientId)) {
            return $this->numberTaken();
        }
        $mayRun = $request->attributes->get(PlanGate::REPLAY) !== true;

        /*
         * 并发名额（审计 Z-047）：问数是在 fpm 进程里同步跑 Agent 的，一条流就是一个被占住的进程。
         * 同一用户同一会话只留一条，每人 / 每企业有上限。Agent 跑的时候没有循环可以续期，
         * 所以每发一帧顺手续一次（见下面的 $emit），长时间不出帧的靠 slot_ttl 过期自愈。
         */
        // 只还原的不占名额：马上就回，也不能把还在跑的那一条挤掉
        $slot = $mayRun ? $this->acquireStream($request, 'insight:'.$model->id) : null;
        if ($mayRun && $slot === null) {
            return $this->tooManyStreams();
        }

        $response = new StreamedResponse(function () use ($request, $model, $question, $slot, $clientId, $mayRun): void {
            // 浏览器断开后脚本不能被 PHP 直接掐死，否则这一轮永远停在 running；断开以后会继续跑完（见下面的说明）
            ignore_user_abort(true);
            $gone = false;
            $touchedAt = time();
            $emit = function (string $event, array $payload) use (&$gone, &$touchedAt, $slot): void {
                if ($gone || connection_aborted() !== 0) {
                    $gone = true;

                    return;
                }
                $this->emit($event, $payload);
                if (connection_aborted() !== 0) {
                    $gone = true;
                }
                // 名额续期，最多每 10 秒一次（每帧都续会让缓存锁成为热点）
                if ($slot !== null && time() - $touchedAt >= 10) {
                    $touchedAt = time();
                    $this->streamAlive($slot);
                }
            };

            try {
                /*
                 * 注意：下面这个 $gone 永远是 false，手机断开并不会让 AI 停下，别当它有效。
                 * 箭头函数按值带入变量，后面改成 true 它看不到。2026-12-25 查出来后决定先不改：
                 * 手机网络一抖就断，断开就停会丢答案；现在让它跑完，页面带同一个编号回来接着拿，点数也只扣一次。
                 * 要停只有一条路：人点「停止」→ cancel 接口。
                 */
                $turn = $this->insight->ask($model, $question, $emit, static fn (): bool => $gone, $clientId, $mayRun);
                if ($turn->replayed) {
                    // 没有新开工：这次冻结、预占的点数由 PlanGate 收尾时还回去
                    $request->attributes->set(PlanGate::REPLAY, true);
                }
            } catch (QuotaException $e) {
                // 额度提示是写给用户看的
                $this->emit('error', ['message' => $e->getMessage(), 'code' => $e->errorCode]);
            } catch (\Throwable $e) {
                // 异常原文可能带 SQL、内部地址、上游报文，只进日志；浏览器只拿通用文案
                report($e);
                $this->emit('error', ['message' => '问数出错了，请稍后重试']);
            } finally {
                if ($slot !== null) {
                    $this->releaseStream($slot);
                }
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    // ---------- 内部 ----------

    private function numberTaken(): JsonResponse
    {
        return response()->json(['code' => 'INSIGHT_CLIENT_ID_REUSED', 'message' => '这个编号已经用在另一个问题上，请重新提问。'], 409);
    }

    private function requireSession(Request $request, int $sessionId): AiInsightSession
    {
        $model = $this->insight->findSession($this->companyId($request), $this->userId($request), $sessionId);
        if ($model === null) {
            throw new NotFoundHttpException('会话不存在');
        }

        return $model;
    }

    private function emit(string $event, array $payload): void
    {
        // 域名前面的 CDN 会把小块响应攒着不下发、攒太久还会掐断；开头和每次心跳垫一段 SSE 注释把它的缓冲冲出去。
        // 注释行客户端按规范忽略。大小由 AI_SSE_PADDING_BYTES 控制，0 关闭。
        $padding = (int) config('deepseek.sse_padding_bytes', 0);
        if ($padding > 0 && in_array($event, ['turn', 'ping'], true)) {
            echo ': '.str_repeat(' ', $padding)."\n";
        }
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";
        @ob_flush();
        flush();
    }
}
