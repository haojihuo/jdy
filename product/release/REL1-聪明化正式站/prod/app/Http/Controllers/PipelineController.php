<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Http\Concerns\LimitsStreams;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * 工作台（studio）专属：目录确认之后的无人值守推进。
 *
 * POST /sessions/{id}/pipeline/advance  推进一个阶段（前端连着调直到 done）
 * POST /sessions/{id}/pipeline/stream   一口气推到底，每跑完一段推一条 SSE
 * POST /sessions/{id}/pipeline/autofix  把没生成出来的表单补跑一遍
 * POST /sessions/{id}/pipeline/fill-missing  照行业蓝本补齐缺的模块与字段
 *
 * advance 和 stream 推的是同一条流水线，区别只在谁来控制节奏：advance 由前端
 * 连着调，stream 由服务端连着跑。两个都留着不是冗余 —— 流式链路上任何一段
 * （网关、nginx、公司代理）把响应缓冲住，SSE 就退化成一次漫长的空等，这时
 * 前端要能无声地退回 advance 轮询。
 *
 * 老向导的会话调这几个接口会拿到 422 —— 它的交互契约是逐阶段人工确认，
 * 不该被自动推进偷偷改掉状态。
 */
class PipelineController extends Controller
{
    use LimitsStreams;
    use ResolvesRequestContext;

    public function __construct(
        private readonly PipelineService $pipeline,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function advance(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $result = $this->pipeline->advance($model, $this->userId($request));

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'ran_stage' => $result['stage']->value,
                'ran_stage_label' => $result['stage']->label(),
                'version' => $result['record']?->version,
                'done' => $result['done'],
            ],
        ]);
    }

    /**
     * POST /sessions/{id}/pipeline/start —— 把流水线丢进后台队列，立刻返回 202。
     *
     * 幂等：后台已经在跑就只回当前进度，不会再派一个。刷新页面、多开标签页、
     * 网关超时重试，都只会有一条流水线在跑。
     */
    public function start(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $dispatched = $this->pipeline->start($model, $this->userId($request));
        $model->refresh();

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'progress' => PipelineProgress::present($model),
                'dispatched' => $dispatched,
                'done' => $this->pipeline->isPipelineDone($model) && ! PipelineProgress::isAlive($model),
            ],
        ], 202);
    }

    /** GET /sessions/{id}/pipeline/status —— 轮询用；顺手把失联的会话放出来 */
    public function status(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $healed = $this->pipeline->healStale($model);
        $model->refresh();

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'progress' => PipelineProgress::present($model),
                'healed' => $healed,
                'done' => ! PipelineProgress::isAlive($model),
            ],
        ]);
    }

    /** POST /sessions/{id}/pipeline/stop —— 下一段开始前停下 */
    public function stop(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $this->pipeline->requestStop($model);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'progress' => PipelineProgress::present($model),
            ],
        ]);
    }

    /**
     * 只读的进度流。
     *
     * 流水线本身在队列 worker 里跑（见 RunPipelineJob），这里只是每秒看一眼会话上的
     * progress_json，有变化就推一帧。浏览器断开不影响后台 —— 以前「关页签 = 停止生成」
     * 的副作用没了，要停请调 /pipeline/stop。
     *
     * 后台没在跑（没有进度、或者已经结束）时，先派一次任务再开始看：这样老前端
     * 直接调 stream 也能正常工作。
     */
    public function stream(Request $request, int $session): Response
    {
        $model = $this->findSession($request, $session);
        $userId = $this->userId($request);

        // 并发名额：同一用户同一会话只留一条，每人 / 每企业有上限（审计 Z-047）
        $slot = $this->acquireStream($request, 'pipeline:'.$model->id);
        if ($slot === null) {
            return $this->tooManyStreams();
        }

        $response = new StreamedResponse(function () use ($model, $userId, $slot): void {
            try {
                $this->pumpProgress($model, $userId, $slot);
            } finally {
                $this->releaseStream($slot);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        // nginx 默认会把上游响应攒够一块再发，SSE 必须显式关掉
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /** @param  array{company: int, token: string}  $slot */
    private function pumpProgress(\App\Models\AiGenSession $model, int $userId, array $slot): void
    {
        try {
            $this->pipeline->start($model, $userId);
        } catch (StageConflictException $e) {
            // 阶段冲突的文案本来就是写给用户看的
            $this->emit('error', ['stage' => $model->stage->value, 'message' => $e->getMessage()]);

            return;
        } catch (Throwable $e) {
            // 其它异常只回通用文案，原文进日志（可能带表名、内部地址）
            report($e);
            $this->emit('error', ['stage' => $model->stage->value, 'message' => '启动生成失败，请稍后重试']);

            return;
        }

        $tick = 0;

        $lastFingerprint = '';
        $deadline = time() + 25 * 60;

        while (time() < $deadline) {
            if (connection_aborted() !== 0) {
                return;
            }

            $model->refresh();
            $progress = PipelineProgress::present($model);
            $fingerprint = json_encode($progress);

            if ($fingerprint !== $lastFingerprint) {
                $lastFingerprint = $fingerprint;
                $this->emit('progress', [
                    'progress' => $progress,
                    'session' => $this->presenter->session($model),
                ]);
            }

            $status = (string) ($progress['status'] ?? '');

            if ($status === PipelineProgress::DONE) {
                $this->emit('done', ['session' => $this->presenter->session($model)]);

                return;
            }

            if ($status === PipelineProgress::ABORTED) {
                $this->emit('aborted', ['reason' => 'stop_requested']);

                return;
            }

            if ($status === PipelineProgress::FAILED) {
                $this->emit('error', ['stage' => $progress['stage'] ?? '', 'message' => $progress['message'] ?? '生成失败']);

                return;
            }

            // 进程失联：放出来并告诉浏览器
            if ($this->pipeline->healStale($model)) {
                $model->refresh();
                $this->emit('error', ['stage' => $model->stage->value, 'message' => (string) $model->last_error]);

                return;
            }

            // 每 5 秒给名额续期；被同一用户的新连接顶掉了就收尾（后台任务不受影响）
            if (++$tick % 5 === 0 && ! $this->streamAlive($slot)) {
                return;
            }

            // 心跳帧：让中间的代理知道连接还活着
            echo ": ping\n\n";
            @ob_flush();
            flush();

            sleep(1);
        }

        $this->emit('error', ['message' => '等待生成超时，请刷新页面查看最新进度']);
    }

    /** 写一帧 SSE 并立刻冲出去，不然内容会攒在 PHP 的输出缓冲里 */
    private function emit(string $event, array $payload): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";

        // @ 是因为在测试里（没有输出缓冲层）ob_flush 会报 notice
        @ob_flush();
        flush();
    }

    public function autofix(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $result = $this->pipeline->autofix($model, $this->userId($request));

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'retried' => $result['retried'],
                'stage' => $result['stage']->value,
                'precheck' => $this->presenter->precheck($this->blueprints->latest($model)),
            ],
        ]);
    }

    /** 让专家照行业蓝本补齐缺项。remaining > 0 时前端可以再点一次 */
    public function fillMissing(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $result = $this->pipeline->fillMissing($model, $this->userId($request));

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'filled' => $result['filled'],
                'remaining' => $result['remaining'],
                'stage' => $result['stage']->value,
            ],
        ]);
    }
}
