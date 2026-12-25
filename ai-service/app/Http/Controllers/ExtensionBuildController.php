<?php

namespace App\Http\Controllers;

use App\Billing\UsageContext;
use App\Extensions\Build\BuildGate;
use App\Extensions\Build\BuildInput;
use App\Extensions\Build\BuildPresenter;
use App\Extensions\Build\BuildService;
use App\Extensions\Build\BuildSession;
use App\Extensions\ExtException;
use App\Extensions\ExtName;
use App\Extensions\SecretScanner;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Middleware\PlanGate;
use App\Tools\Runtime\ToolException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 说话生成扩展（契约 product/76 第 4 节）。搭建权限由 AiAccessControl 按「AI 小工具」判；
 * 会话只有本企业里建它的人能看、能动，别人一律 404。每个写接口都同步返回整个会话。
 */
class ExtensionBuildController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly BuildService $service,
        private readonly BuildPresenter $presenter,
        private readonly UsageContext $usage,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertOn();
        $rows = BuildSession::query()->where('company_id', $this->companyId($request))->where('user_id', $this->userId($request))
            ->where('status', BuildSession::ACTIVE)->where('rev', '>', 1)->orderByDesc('updated_at')->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $rows->map(BuildPresenter::brief(...))->all(), 'meta' => ['ext' => ExtName::meta()]]);
    }

    public function show(Request $request, int $build): JsonResponse
    {
        $this->assertOn();

        return $this->reply($request, $this->mine($request, $build));
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertOn();
        // 先看清楚内容、拦下密钥，再建会话
        $open = BuildInput::open($request);
        $in = BuildInput::message($request);
        $s = $this->service->open($this->companyId($request), $this->userId($request), $open);
        // 只有第一次才接着处理；同一个编号重发时，原来的会话是什么样就返回什么样
        if ($s->rev !== 1 || $s->busy() || ($in['text'] === '' && $in['images'] === [] && $open['template_key'] === '')) {
            return $this->reply($request, $s);
        }
        $in['target'] = null; // 建会话时已经记下
        BuildInput::remember($s, SecretScanner::mentions($in['text']));

        return $this->act($request, $s, fn (): BuildSession => $this->service->say($s, $in, 1, $open['client_token'], $this->isFree($request)));
    }

    public function message(Request $request, int $build): JsonResponse
    {
        $s = $this->mine($request, $build);

        return $this->act($request, $s, function () use ($request, $s): BuildSession {
            try {
                $in = BuildInput::message($request, $s);
            } catch (ExtException $e) {
                if ($e->errorCode === 'EXT_SECRET_IN_TEXT') {
                    BuildInput::remember($s, true); // 刚拦下一句，下一句单发一串也不行
                }
                throw $e;
            }
            if ($in['text'] === '' && $in['answers'] === [] && $in['images'] === [] && $in['target'] === null) {
                throw ExtException::invalid('请说一句话，或者点一个选项');
            }

            BuildInput::remember($s, SecretScanner::mentions(implode(' ', [$in['text'], ...array_values($in['answers'])])));

            return $this->service->say($s, $in, BuildInput::rev($request), BuildInput::token($request), $this->isFree($request));
        });
    }

    public function trial(Request $request, int $build): JsonResponse
    {
        $s = $this->mine($request, $build);

        return $this->act($request, $s, fn (): BuildSession => $this->service->trial($s, BuildInput::trial($request), BuildInput::rev($request), BuildInput::token($request)));
    }

    public function confirm(Request $request, int $build): JsonResponse
    {
        $s = $this->mine($request, $build);

        return $this->act($request, $s, function () use ($request, $s): BuildSession {
            $data = $request->validate([
                'run_id' => ['required', 'integer', 'min:1'], 'ok' => ['required', 'boolean'],
                'wrong_keys' => ['nullable', 'array', 'max:100'], 'wrong_keys.*' => ['string', 'max:64'],
            ]);
            if (SecretScanner::hitAny($data['wrong_keys'] ?? [])) {
                throw ExtException::secret();
            }

            return $this->service->confirm($s, (int) $data['run_id'], $request->boolean('ok'), array_values($data['wrong_keys'] ?? []), BuildInput::rev($request));
        });
    }

    public function publish(Request $request, int $build): JsonResponse
    {
        $s = $this->mine($request, $build);

        return $this->act($request, $s, fn (): BuildSession => $this->service->publish($s, BuildInput::rev($request), BuildInput::token($request)));
    }

    public function bound(Request $request, int $build): JsonResponse
    {
        $s = $this->mine($request, $build);

        return $this->act($request, $s, fn (): BuildSession => $this->service->bound($s, BuildInput::bound($request)));
    }

    public function close(Request $request, int $build): JsonResponse
    {
        $s = $this->mine($request, $build);

        return $this->act($request, $s, fn (): BuildSession => $this->service->close($s));
    }

    // ---------- 内部 ----------

    private function assertOn(): void
    {
        if (! (bool) config('extensions.chat', false)) {
            throw ExtException::disabled();
        }
    }

    private function mine(Request $request, int $build): BuildSession
    {
        $this->assertOn();

        return $this->service->find($this->companyId($request), $this->userId($request), $build);
    }

    private function isFree(Request $request): bool
    {
        return $request->attributes->get(BuildGate::FREE) === true;
    }

    /** 做一步；没做成也把最新的会话带回去，页面不用再取一次 */
    private function act(Request $request, BuildSession $s, Closure $do): JsonResponse
    {
        try {
            $done = $do();
        } catch (ToolException $e) {
            $extra = ['message' => BuildService::plain($e), 'data' => $this->presenter->full($s->refresh(), $this->canGrant($request)), 'meta' => ['ext' => ExtName::meta()]];
            if (! $e instanceof ExtException) {
                $extra['charged'] = false;
            }

            return response()->json($extra + $e->toResponse(), $e->status);
        }
        if ($this->usage->spent() <= 0) {
            $request->attributes->set(PlanGate::NO_CHARGE, true); // 没调模型：预占的马上还
        }

        return $this->reply($request, $done);
    }

    private function reply(Request $request, BuildSession $s): JsonResponse
    {
        return response()->json(['data' => $this->presenter->full($s, $this->canGrant($request)), 'meta' => ['ext' => ExtName::meta()]]);
    }

    private function canGrant(Request $request): bool
    {
        $level = $request->attributes->get('ai_permission_level');

        return is_string($level) ? $level === 'super_admin' : ! (bool) config('atomic.acl_enabled', true);
    }
}
