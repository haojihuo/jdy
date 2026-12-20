<?php

namespace App\Domain\Guide\Http;

use App\Domain\Guide\Config\Caller;
use App\Domain\Guide\Config\CardStore;
use App\Domain\Guide\Config\GuideFiles;
use App\Domain\Guide\GuideService;
use App\Domain\Guide\Models\GuideCard;
use App\Domain\Guide\Models\GuideImage;
use App\Domain\Guide\Models\GuideSession;
use App\Domain\Guide\Models\GuideTurn;
use App\Domain\PlatformContent\ContentException;
use App\Http\Concerns\LimitsStreams;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 教程问答：会话、流式提问、停止、反馈、配图。前缀 platform-content/guide。会话只有本人看得到。 */
class GuideChatController extends Controller
{
    use GuideGate;
    use LimitsStreams;

    public function __construct(private readonly GuideService $guide, private readonly CardStore $store, private readonly GuideFiles $files) {}

    public function sessions(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => $this->mine($request)->orderByDesc('last_active_at')->orderByDesc('id')->limit(100)->get(['id', 'title', 'turn_count', 'last_active_at']));
    }

    public function create(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            // 空会话复用，避免反复点「新对话」堆一串空的
            $empty = $this->mine($request)->where('turn_count', 0)->whereDoesntHave('turns')->orderByDesc('id')->first();
            $s = $empty ?? GuideSession::query()->create(['company_id' => (int) $request->headers->get('X-Company-Id', 0), 'user_id' => $this->actorId($request), 'last_active_at' => now()]);

            return $s->only(['id', 'title', 'turn_count']);
        }, 201);
    }

    public function show(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);

            return $s->only(['id', 'title', 'turn_count']) + ['turns' => GuideTurn::query()->where('session_id', $s->id)->orderBy('id')->get()->map(fn (GuideTurn $t): array => $this->guide->present($this->guide->sweep($t)))];
        });
    }

    public function destroy(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);
            // 等审核、正在执行的改动不能跟着对话一起消失；没点过的卡作废，卡和审计记录都留着
            if (GuideCard::query()->where('session_id', $s->id)->whereIn('status', ['executing', 'reviewing', 'unknown'])->exists()) {
                throw new ContentException(409, 'CARD_BUSY', '这个对话里还有改动在执行或等审核，请先等它结束或撤回');
            }
            foreach (GuideCard::query()->where('session_id', $s->id)->where('status', 'pending')->get() as $card) {
                $this->store->move($card, ['pending'], 'rejected', ['next' => '对话已删除'], Caller::from($request));
            }
            $this->files->purge((int) $s->id);
            GuideTurn::query()->where('session_id', $s->id)->delete();
            $s->delete();
            \App\Domain\Context\Conversation\ConversationContext::forget(\App\Domain\Context\Conversation\ConversationContext::KIND_GUIDE, (int) $s->company_id, (int) $s->id);

            return ['deleted' => true];
        });
    }

    /** 非流式提问（SSE 被代理掐断时的后备，也给自动化测试用） */
    public function ask(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, fn () => $this->guide->present($this->guide->ask($this->session($request, $session), (string) $request->string('question'), static fn () => null, self::mode($request), Caller::from($request), GuideFiles::ids($request->input('attachment_ids')))));
    }

    /** SSE：turn / step / verdict / answer / answer_reset / ping / done / cancelled / error */
    public function stream(Request $request, int $session): Response
    {
        try {
            $this->assertPlatformAdmin($request);
            $model = $this->session($request, $session);
            $files = GuideFiles::ids($request->input('attachment_ids'));
        } catch (ContentException $e) {
            return $e->toResponse();
        }
        $slot = $this->acquireStream($request, 'guide:'.$model->id);
        if ($slot === null) {
            return $this->tooManyStreams();
        }
        $question = (string) $request->string('question');
        $mode = self::mode($request);
        $by = Caller::from($request);

        return new StreamedResponse(function () use ($model, $question, $mode, $slot, $by, $files): void {
            ignore_user_abort(true);
            $gone = false;
            $touched = time();
            $emit = function (string $event, array $payload) use (&$gone, &$touched, $slot): void {
                // 浏览器断了也继续答完并存下来，名额照样续着：同一个人不能靠反复断开绕过并发上限
                if (time() - $touched >= 10) {
                    $touched = time();
                    $this->streamAlive($slot);
                }
                if ($gone || connection_aborted() !== 0) {
                    $gone = true;

                    return;
                }
                self::send($event, $payload);
            };
            try {
                $this->guide->ask($model, $question, $emit, $mode, $by, $files);
            } catch (ContentException $e) {
                self::send('error', ['message' => $e->getMessage(), 'code' => $e->errorCode]);
            } catch (\Throwable $e) {
                report($e);
                self::send('error', ['message' => '回答出错了，请稍后重试']);
            } finally {
                $this->releaseStream($slot);
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache, no-transform', 'X-Accel-Buffering' => 'no']);
    }

    public function turn(Request $request, int $turn): JsonResponse
    {
        return $this->guard($request, fn () => $this->guide->present($this->guide->sweep($this->findTurn($request, $turn))));
    }

    public function cancel(Request $request, int $turn): JsonResponse
    {
        return $this->guard($request, fn () => $this->guide->present($this->guide->cancel($this->findTurn($request, $turn))));
    }

    public function feedback(Request $request, int $turn): JsonResponse
    {
        return $this->guard($request, function () use ($request, $turn) {
            $value = (string) $request->input('value');
            if (! in_array($value, ['up', 'down'], true)) {
                throw new ContentException(422, 'GUIDE_BAD_FEEDBACK', '反馈只能是「有帮助」或「没帮上忙」');
            }
            $note = $request->input('note');

            return $this->guide->present($this->guide->feedback($this->findTurn($request, $turn), $value, is_string($note) ? $note : null));
        });
    }

    public function image(Request $request, string $name): Response
    {
        try {
            $this->assertPlatformAdmin($request);
        } catch (ContentException $e) {
            return $e->toResponse();
        }
        $img = GuideImage::query()->where('name', $name)->first();
        if ($img === null) {
            return $this->missing('图片不存在')->toResponse();
        }

        return response($img->data, 200, ['Content-Type' => $img->mime, 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** analysis = 用户点了「分析需求」；其余由模型自己判断 */
    private static function mode(Request $request): string
    {
        return in_array($request->input('mode'), ['analysis', 'config'], true) ? $request->input('mode') : 'auto';
    }

    private function mine(Request $request)
    {
        return GuideSession::query()->where('company_id', (int) $request->headers->get('X-Company-Id', 0))->where('user_id', $this->actorId($request));
    }

    private function session(Request $request, int $id): GuideSession
    {
        return $this->mine($request)->whereKey($id)->first() ?? throw $this->missing('会话不存在');
    }

    private function findTurn(Request $request, int $id): GuideTurn
    {
        return GuideTurn::query()->where('company_id', (int) $request->headers->get('X-Company-Id', 0))->where('user_id', $this->actorId($request))->whereKey($id)->first() ?? throw $this->missing('这条问答不存在');
    }

    private static function send(string $event, array $payload): void
    {
        $padding = (int) config('deepseek.sse_padding_bytes', 0);
        if ($padding > 0 && in_array($event, ['turn', 'ping'], true)) {
            echo ': '.str_repeat(' ', $padding)."\n";
        }
        echo 'event: '.$event."\n".'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
        @ob_flush();
        flush();
    }
}
