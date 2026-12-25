<?php

namespace App\Domain\Composer\Http;

use App\Domain\Composer\ApproverCheck;
use App\Domain\Composer\DirectoryUnavailable;
use App\Domain\Composer\MentionRejected;
use App\Domain\Composer\Mentions;
use App\Domain\Composer\NamedPeople;
use App\Domain\Composer\PeopleDirectory;
use App\Domain\Generation\Approver\ApproverFix;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Turn\StudioSender;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 说话的接口：核实并登记这句话里 @ 的人；只写了名字没用 @ 的，先请用户选是谁，不开始干活。
 * 发布的接口：核实审批人（ApproverCheck）。
 *
 * 挂在哪些路由上见 routes/composer.php。排在 PlanGate 后面，这里拒了预占会退。
 */
class MentionGate
{
    public function __construct(
        private readonly Mentions $mentions,
        private readonly PeopleDirectory $people,
        private readonly ApproverCheck $approvers,
        private readonly BlueprintRepository $blueprints,
    ) {}

    /** @param string $field 这个接口里装着用户那句话的参数名；publish = 发布类接口 */
    public function handle(Request $request, Closure $next, string $field = 'text'): Response
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        $raw = $request->route('session');
        try {
            $session = is_numeric($raw) ? AiGenSession::query()->where('company_id', $companyId)->whereKey((int) $raw)->first() : null;
        } catch (QueryException) {
            return $next($request); // 没有会话表（只测导入引擎的用例），和 SessionOwner 同样处理
        }
        if ($raw !== null && $session === null) {
            return $next($request); // 会话不存在 / 是别人的：由控制器按原样回
        }

        return $field === 'publish'
            ? $this->publish($request, $next, $session, $companyId, $userId)
            : $this->say($request, $next, $session, $companyId, $userId, $field);
    }

    private function say(Request $request, Closure $next, ?AiGenSession $session, int $companyId, int $userId, string $field): Response
    {
        // 带了 mentions（空数组也算）才是支持 @ 的新界面；老界面、别的调用方完全照旧，也不会被问「是哪位」却没处选
        if (! $request->has('mentions')) {
            return $next($request);
        }
        $text = is_string($request->input($field)) ? trim($request->input($field)) : '';
        $client = $request->input('client_id');
        if ($text === '' || ($session !== null && is_string($client) && StudioSender::received($companyId, (int) $session->id, $client))) {
            return $next($request);
        }
        $data = $request->validate([
            'mentions' => ['sometimes', 'nullable', 'array'],
            'mentions.*.user_id' => ['required', 'integer', 'min:1'],
            'mentions.*.iam_user_id' => ['required', 'integer', 'min:1'],
            'mentions.*.label' => ['required', 'string', 'max:128'],
            'mentions.*.at' => ['required', 'integer', 'min:0'],
            // 用户看过候选、选了「不是指同事」
            'mention_plain' => ['sometimes', 'nullable', 'boolean'],
        ]);

        try {
            $mentions = $this->mentions->verify($companyId, $userId, $text, array_values($data['mentions'] ?? []));
            if (! ($data['mention_plain'] ?? false)) {
                $unsure = NamedPeople::ambiguous($this->people, $companyId, $userId, $text);
                if ($unsure !== []) {
                    $names = implode('」「', array_column($unsure, 'name'));

                    throw new MentionRejected('MENTION_AMBIGUOUS', '您说的「'.$names.'」是哪位同事？请用 @ 选一下，免得设错人。', ['names' => $unsure]);
                }
            }
            $registered = $session !== null ? $this->mentions->register($companyId, (int) $session->id, $mentions) : [];
        } catch (MentionRejected $e) {
            return $e->render();
        } catch (DirectoryUnavailable $e) {
            return (new MentionRejected('MENTION_UNAVAILABLE', $e->getMessage(), [], 503))->render();
        }

        $response = $next($request);
        if ($mentions === [] || $response->getStatusCode() >= 400) {
            return $response;
        }
        if ($session === null) {
            // 建会话：会话编号要等建好才有
            $body = json_decode((string) $response->getContent(), true);
            $id = (int) ($body['data']['id'] ?? $body['data']['session']['id'] ?? 0);
            if ($id > 0 && AiGenSession::query()->where('company_id', $companyId)->whereKey($id)->exists()) {
                $this->mentions->link($id, null, $this->mentions->register($companyId, $id, $mentions));
            }

            return $response;
        }
        $messageId = AiGenMessage::query()->where('session_id', $session->id)->where('role', 'user')->where('content', $text)->orderByDesc('id')->value('id');
        $this->mentions->link((int) $session->id, $messageId === null ? null : (int) $messageId, $registered);

        return $response;
    }

    private function publish(Request $request, Closure $next, ?AiGenSession $session, int $companyId, int $userId): Response
    {
        if ($session === null || $this->blueprints->latestRecord($session) === null) {
            return $next($request);
        }
        $p = $this->approvers->problem((int) $session->id, $this->blueprints->latest($session), $companyId, $userId, $request->boolean('ignore_mentions'));
        if ($p === null) {
            return $next($request);
        }

        if (($p['steps'] ?? []) !== []) {
            // 老界面只弹一下提示，刷新就没了：对话里留一条，照着回复就能改
            app(ApproverFix::class)->remind($session, $this->blueprints->latest($session), $p['gone'] ?? []);
        }

        return response()->json(array_diff_key($p, ['status' => 1, 'gone' => 1]), $p['status']);
    }
}
