<?php

namespace App\Domain\Composer\Http;

use App\Domain\Generation\Approver\ApproverFix;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Publishing\PublishChat;
use App\Http\Presenters\GenerationPresenter;
use App\Domain\Composer\CapabilityMenu;
use App\Domain\Composer\DirectoryUnavailable;
use App\Domain\Composer\MentionRejected;
use App\Domain\Composer\Mentions;
use App\Domain\Composer\PeopleDirectory;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use App\Models\AiGenMention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** 输入框的「/」菜单和「@」选人。全是读接口。 */
class ComposerController extends Controller
{
    use ResolvesRequestContext;

    public function menu(Request $request, int $session, CapabilityMenu $menu): JsonResponse
    {
        $model = $this->findSession($request, $session);
        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }
        $role = $request->attributes->get('ai_role');

        return response()->json(['data' => $menu->for(
            $model, $this->userId($request), is_string($role) ? $role : null, (array) $request->attributes->get('ai_apps', []),
            $request->query('client') === 'h5' ? 'h5' : 'pc',
        )]);
    }

    public function startMenu(Request $request, CapabilityMenu $menu): JsonResponse
    {
        $role = $request->attributes->get('ai_role');

        return response()->json(['data' => $menu->forStart($this->companyId($request), $this->userId($request), is_string($role) ? $role : null, $request->query('client') === 'pc' ? 'pc' : 'h5')]);
    }

    public function people(Request $request, PeopleDirectory $people): JsonResponse
    {
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:32']]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        // 边打边搜，正常人一分钟到不了这么多；挡住拿脚本把通讯录一页页刷走的
        if (! RateLimiter::attempt("composer:people:{$companyId}:{$userId}", 120, static fn (): bool => true, 60)) {
            return response()->json(['code' => 'TOO_MANY', 'message' => '找得太快了，歇一下再试。'], 429);
        }
        try {
            return response()->json(['data' => $people->search($companyId, $userId, (string) ($data['q'] ?? ''))]);
        } catch (DirectoryUnavailable $e) {
            return response()->json(['code' => 'DIRECTORY_UNAVAILABLE', 'message' => $e->getMessage()], 503);
        }
    }

    /** 没有审批人的步骤：选一个人 / 改成企业管理员 / 去掉。不调模型、不扣点、不发布 */
    public function approverFix(Request $request, int $session, ApproverFix $fix): JsonResponse
    {
        $data = $request->validate([
            'form' => ['required', 'string', 'max:128'], 'node' => ['required', 'string', 'max:128'],
            'choice' => ['required', 'in:person,admin,remove'],
            'user_id' => ['required_if:choice,person', 'integer', 'min:1'], 'iam_user_id' => ['required_if:choice,person', 'integer', 'min:1'],
        ]);
        $model = $this->findSession($request, $session);
        $bp = Blueprint::fromArray($model->latestBlueprint()?->blueprint_json);
        // 只认现在真没有审批人的步骤，不能借这个口改别的步骤
        $gaps = array_values(array_filter(ApproverFix::gaps($model, $bp), static fn (array $g): bool => $g['form'] === $data['form'] && $g['node'] === $data['node']));
        if ($gaps === []) {
            return response()->json(['code' => 'APPROVER_STEP_GONE', 'message' => '这一步已经有审批人了，或者已经不在了，请重新点发布看看。'], 409);
        }
        $r = $fix->apply($model, $gaps, $data['choice'], $data['choice'] === 'person' ? [['user_id' => (int) $data['user_id'], 'iam_user_id' => (int) $data['iam_user_id']]] : [], $this->userId($request));
        if (! $r['done']) {
            return response()->json(['code' => 'APPROVER_NOT_SET', 'message' => $r['reply']], 422);
        }
        $message = PublishChat::note($model->refresh(), $r['reply']);

        return response()->json(['data' => ['message' => (string) ($message?->content ?? $r['reply']), 'blueprint_id' => $model->latestBlueprint()?->id, 'session' => app(GenerationPresenter::class)->session($model)]]);
    }

    /** 这个会话里艾特过谁、分别在哪条消息的哪个位置：历史消息据此显示成标签 */
    public function mentions(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $messages = [];
        foreach (DB::table('ai_gen_message_mentions')->where('session_id', $model->id)->whereNotNull('message_id')->orderBy('at')->get() as $r) {
            $messages[(int) $r->message_id][] = ['user_id' => (int) $r->user_id, 'name' => $r->name, 'at' => (int) $r->at, 'len' => (int) $r->len];
        }

        return response()->json(['data' => [
            'people' => Mentions::of((int) $model->id)->map(static fn (AiGenMention $m): array => ['user_id' => $m->user_id, 'iam_user_id' => $m->iam_user_id, 'name' => $m->name, 'labels' => $m->spellings()])->values()->all(),
            'messages' => (object) $messages,
        ]]);
    }
}
