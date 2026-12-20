<?php

namespace App\Domain\Guide\Http;

use App\Billing\UsageContext;
use App\Domain\Guide\Config\Caller;
use App\Domain\Guide\Config\CardService;
use App\Domain\Guide\Config\GuideFiles;
use App\Domain\Guide\Models\GuideAttachment;
use App\Domain\Guide\Models\GuideCard;
use App\Domain\Guide\Models\GuideCardEvent;
use App\Domain\Guide\Models\GuideSession;
use App\Domain\PlatformContent\ContentException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 平台 AI 配置助手（product/34 第 7 节）：附件、确认卡、第二个人审核、审计。 */
class GuideConfigController extends Controller
{
    use GuideGate;

    public function __construct(private readonly CardService $cards, private readonly GuideFiles $files) {}

    // ---------- 附件 ----------

    public function files(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);
            $this->files->sweep((int) $s->id);

            return ['files' => GuideAttachment::query()->where('session_id', $s->id)->orderBy('id')->get(GuideAttachment::CARD_COLUMNS)->map(static fn (GuideAttachment $a): array => $a->toCard())->all(), 'rules' => $this->files->rules((int) $s->company_id)];
        });
    }

    public function upload(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);
            $name = $request->input('filename');
            $data = $request->input('content_base64');
            if (! is_string($name) || ! is_string($data) || $data === '') {
                throw new ContentException(422, 'ATTACHMENT_BAD_ENCODING', '没有收到文件');
            }
            $a = $this->files->store($s, mb_substr($name, 0, 200), $data, $request->input('origin') === 'paste');
            $a->status === 'done' || $this->readLater($a);

            return $a->toCard();
        }, 201);
    }

    public function retry(Request $request, int $session, int $attachment): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session, $attachment) {
            $a = $this->file($request, $session, $attachment);
            $a->status === 'failed' && $this->readLater($a);

            return ['status' => 'pending', 'error' => null] + $a->toCard();
        });
    }

    public function deleteFile(Request $request, int $session, int $attachment): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session, $attachment) {
            $this->files->delete($this->file($request, $session, $attachment));

            return ['deleted' => true];
        });
    }

    // ---------- 确认卡：只有发起人能看能点 ----------

    public function cards(Request $request, int $session): JsonResponse
    {
        return $this->guard($request, function () use ($request, $session) {
            $s = $this->session($request, $session);
            $by = Caller::from($request);

            return GuideCard::query()->where('session_id', $s->id)->orderBy('turn_id')->orderBy('step')->get()->map(fn (GuideCard $c): array => $this->cards->present($this->cards->refresh($by, $c)))->all();
        });
    }

    public function card(Request $request, int $card): JsonResponse
    {
        return $this->guard($request, fn () => $this->cards->present($this->cards->refresh(Caller::from($request), $this->mine($request, $card))));
    }

    public function approve(Request $request, int $card): JsonResponse
    {
        return $this->guard($request, function () use ($request, $card) {
            $this->on();

            return $this->cards->present($this->cards->approve(Caller::from($request), $this->mine($request, $card), $this->version($request)));
        });
    }

    public function reject(Request $request, int $card): JsonResponse
    {
        return $this->guard($request, fn () => $this->cards->present($this->cards->decline(Caller::from($request), $this->mine($request, $card), $this->version($request))));
    }

    // ---------- 第二个人审核：平台管理员都能看 ----------

    public function changes(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $this->on();
            $by = Caller::from($request);
            $q = GuideCard::query()->where('company_id', $by->companyId)->where('review_channel', CardService::LOCAL)->whereNotNull('review_at')->orderByDesc('id');
            $status = (string) $request->query('status', 'pending');
            match ($status) {
                'pending' => $q->where('status', 'reviewing'),
                'history' => $q->where('status', '!=', 'reviewing'),
                default => null,
            };
            $items = $q->limit(min(200, max(1, (int) $request->query('limit', 50))))->get()->map(fn (GuideCard $c): GuideCard => $this->cards->refresh($by, $c));
            if ($status === 'pending') {
                $items = $items->where('status', 'reviewing')->values();
            }

            return ['items' => $items->map(fn (GuideCard $c): array => $this->cards->presentChange($c, $by))->all()];
        });
    }

    public function reviewApprove(Request $request, int $change): JsonResponse
    {
        return $this->review($request, $change, function (Caller $by, GuideCard $c) use ($request): GuideCard {
            $this->on();

            return $this->cards->reviewApprove($by, $c, self::text($request, 'note') ?: null);
        });
    }

    public function reviewReject(Request $request, int $change): JsonResponse
    {
        return $this->review($request, $change, fn (Caller $by, GuideCard $c): GuideCard => $this->cards->reviewReject($by, $c, self::text($request, 'reason')));
    }

    public function withdraw(Request $request, int $change): JsonResponse
    {
        return $this->review($request, $change, fn (Caller $by, GuideCard $c): GuideCard => $this->cards->withdraw($by, $c, self::text($request, 'reason')));
    }

    /** 按对话查：谁说了什么、AI 提了什么、谁同意、谁复核、结果 */
    public function audit(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $ids = GuideCard::query()->where('company_id', Caller::from($request)->companyId)
                ->when((int) $request->query('session') > 0, static fn ($q) => $q->where('session_id', (int) $request->query('session')))
                ->when((int) $request->query('card') > 0, static fn ($q) => $q->whereKey((int) $request->query('card')))
                ->orderByDesc('id')->limit(100)->pluck('id');

            return ['items' => GuideCardEvent::query()->whereIn('card_id', $ids)->orderBy('id')->get()->map(static fn (GuideCardEvent $e): array => $e->only(['id', 'card_id', 'session_id', 'user_id', 'user_name', 'event', 'detail']) + ['created_at' => $e->created_at?->toIso8601String()])->all()];
        });
    }

    // ---------- 内部 ----------

    private function review(Request $request, int $id, callable $fn): JsonResponse
    {
        return $this->guard($request, function () use ($request, $id, $fn) {
            $by = Caller::from($request);
            $c = GuideCard::query()->where('company_id', $by->companyId)->where('review_channel', CardService::LOCAL)->whereKey($id)->first() ?? throw new ContentException(404, 'CHANGE_NOT_FOUND', '没有这张审核单');

            return $this->cards->presentChange($fn($by, $c), $by);
        });
    }

    /** 读附件放在响应发出之后，不占队列 */
    private function readLater(GuideAttachment $a): void
    {
        $files = $this->files;
        $id = (int) $a->id;
        [$company, $user] = [(int) $a->company_id, (int) $a->user_id];
        app()->terminating(static function () use ($files, $id, $company, $user): void {
            @set_time_limit(300);
            $usage = UsageContext::current();
            $usage->hasCompany() || $usage->set($company, $user);
            $usage->tag(UsageContext::SCENE_GUIDE, 'guide_attachment', $id);
            $files->analyze($id);
        });
    }

    private function on(): void
    {
        if (! CardService::enabled()) {
            throw new ContentException(503, 'GUIDE_CONFIG_DISABLED', '配置功能还没有开启，现在只能问教程');
        }
    }

    private function version(Request $request): int
    {
        $v = $request->input('version');

        return is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : 0;
    }

    private static function text(Request $request, string $key): string
    {
        $v = $request->input($key);

        return is_string($v) ? trim(mb_substr($v, 0, 500)) : '';
    }

    private function mine(Request $request, int $id): GuideCard
    {
        return GuideCard::query()->where('company_id', (int) $request->headers->get('X-Company-Id', 0))->where('user_id', $this->actorId($request))->whereKey($id)->first()
            ?? throw new ContentException(404, 'CARD_NOT_FOUND', '没有这张卡');
    }

    private function session(Request $request, int $id): GuideSession
    {
        return GuideSession::query()->where('company_id', (int) $request->headers->get('X-Company-Id', 0))->where('user_id', $this->actorId($request))->whereKey($id)->first() ?? throw $this->missing('会话不存在');
    }

    private function file(Request $request, int $session, int $id): GuideAttachment
    {
        return GuideAttachment::query()->where('session_id', $this->session($request, $session)->id)->whereKey($id)->first() ?? throw new ContentException(404, 'ATTACHMENT_NOT_FOUND', '附件不存在');
    }
}
