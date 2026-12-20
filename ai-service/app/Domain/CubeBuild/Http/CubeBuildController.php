<?php

namespace App\Domain\CubeBuild\Http;

use App\Acl\CompanyProbe;
use App\Billing\AiBilling;
use App\Domain\CubeBuild\BatchStore;
use App\Domain\CubeBuild\CubeAccess;
use App\Domain\CubeBuild\CubeError;
use App\Domain\CubeBuild\LeaseService;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\BoundSession;
use App\Domain\CubeBuild\CubeAudit;
use App\Domain\CubeBuild\Models\CubeBinding;
use App\Domain\CubeBuild\Models\CubeEvent;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeSystem;
use App\Domain\CubeBuild\RunService;
use App\Domain\CubeBuild\Summary;
use App\Domain\CubeBuild\SystemReader;
use App\Domain\CubeBuild\TicketService;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use App\Http\Middleware\PlanGate;
use App\Http\Support\SessionOwner;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** AI 鼠标搭建的接口（契约 37 · 6.4）。每个入口先过 enter()：开关、委托身份、频率、权限。 */
class CubeBuildController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly CubeAccess $access,
        private readonly LeaseService $leases,
        private readonly RunService $runs,
        private readonly BatchStore $store,
        private readonly SystemReader $reader,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $enabled = CubeAccess::enabled();
        $reason = $enabled ? null : 'AI 搭建还没有开放。';
        if ($enabled) {
            try {
                $this->notDelegated($request);
                $perm = $this->reader->permission($this->companyId($request), $this->userId($request));
                $apps = $request->attributes->get('ai_apps');
                $canCube = is_array($apps) ? ($apps['cube_build'] ?? false) === true : $perm['super'];
                if (! $perm['maintain'] || ! $canCube) {
                    $reason = '您没有使用 AI 搭建的权限，请联系企业超级管理员。';
                }
            } catch (CubeError $e) {
                $reason = $e->getMessage();
            }
        }

        return $this->ok(['enabled' => $enabled, 'can_use' => $enabled && $reason === null, 'reason' => $reason, 'limits' => [
            'max_forms' => (int) config('cube_build.max_forms'), 'lease_seconds' => (int) config('cube_build.lease_seconds'),
            'renew_seconds' => (int) config('cube_build.renew_seconds'), 'poll_ms' => (int) config('cube_build.poll_ms'),
        ]]);
    }

    public function system(Request $request, int $app): JsonResponse
    {
        [$companyId, $userId, $super] = $this->enter($request, $app);
        $system = $this->reader->system($companyId, $userId, $app);
        $lease = $this->leases->holder(CubeSystem::query()->where('company_id', $companyId)->where('system_app_id', $app)->first(), $userId);
        $fit = $this->access->eligibility($companyId, $userId, $app);
        $resume = CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app)->whereIn('status', CubeRun::ACTIVE)->orderByDesc('id')->first();
        // R1：别人那段会话上的搭建不给（会话只给创建人）
        if ($resume !== null && SessionOwner::othersSession($companyId, $userId, (int) $resume->session_id)) {
            $resume = null;
        }

        return $this->ok([
            'system' => ['id' => $app, 'name' => (string) ($system['name'] ?? '')], 'eligible' => $fit['block'] === null, 'block' => $fit['block'], 'forms_total' => $fit['forms_total'],
            // R1：别人的搭建对话不给编号（会话只给创建人）
            'binding' => ($bd = $this->binding($companyId, $app)) !== null && (int) $bd['bound_by'] !== $userId ? ['session_id' => null] + $bd : $bd,
            'lease' => $lease === null ? null : $lease + ['can_takeover' => $lease['is_me'] || $super],
            'resume' => $resume === null ? null : $this->store->presentRun($resume) + ['checklist' => $resume->checklist_json],
        ]);
    }

    public function open(Request $request, int $app, SessionService $sessions): JsonResponse
    {
        $data = $request->validate(['session_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        [$companyId, $userId] = $this->enter($request, $app);
        $this->feature($companyId, $userId);
        // R1：会话只给创建人。别人已经在给这个系统用 AI 搭建：不把那段对话的编号给出去
        if (($have = $this->binding($companyId, $app)) !== null && (int) $have['bound_by'] !== $userId) {
            throw new CubeError('CUBE_RUN_STATE', '这个系统正由同事用 AI 搭建，搭建对话只有发起的人能看。', 409);
        }
        if ($have !== null && in_array($data['session_id'] ?? $have['session_id'], [$have['session_id']], true)) {
            return $this->ok(['session_id' => $have['session_id'], 'binding' => $have]);
        }
        if ($have !== null) {
            throw new CubeError('CUBE_RUN_STATE', '这个系统已经有一段搭建对话了，请接着用那一段。', 409, ['session_id' => $have['session_id']]);
        }
        $this->access->assertEligible($companyId, $userId, $app);
        $name = (string) ($this->reader->system($companyId, $userId, $app)['name'] ?? '');
        $binding = DB::transaction(function () use ($companyId, $userId, $app, $data, $name, $sessions): CubeBinding {
            $this->leases->lockRow($companyId, $app);
            if (($again = CubeBinding::query()->where('company_id', $companyId)->where('system_app_id', $app)->first()) !== null) {
                return $again;
            }
            if (isset($data['session_id'])) {
                $session = AiGenSession::query()->where('company_id', $companyId)->lockForUpdate()->find($data['session_id']);
                // S11-6：只能绑自己开的会话，不能拿同事还没用的会话占住他的发布
                if ($session === null || ! $session->isStudio() || (int) $session->user_id !== $userId) {
                    throw CubeError::notFound('这段对话');
                }
                if ((int) $session->target_system_app_id > 0 || $session->importRuns()->exists() || CubeBinding::query()->where('session_id', $session->id)->exists()) {
                    throw CubeError::runState('这段对话已经用在别的系统上了，请新开一段。');
                }
            } else {
                $session = $sessions->create($companyId, $userId, '', SessionMode::Studio, $name !== '' ? mb_substr($name, 0, 50) : null);
            }

            return CubeBinding::query()->create(['company_id' => $companyId, 'session_id' => $session->id, 'system_app_id' => $app, 'bound_by' => $userId]);
        });

        if ($binding->wasRecentlyCreated) {
            CubeAudit::bound($request, $binding);
        }

        return $this->ok(['session_id' => $binding->session_id, 'binding' => $this->binding($companyId, $app)], 201);
    }

    public function unbind(Request $request, int $app): JsonResponse
    {
        $data = $request->validate(['session_id' => ['required', 'integer', 'min:1']]);
        $this->base($request);
        [$companyId, $userId] = [$this->companyId($request), $this->userId($request)];
        $binding = CubeBinding::query()->where('company_id', $companyId)->where('system_app_id', $app)->where('session_id', $data['session_id'])->first();
        if ($binding === null) {
            $this->enter($request, $app); // 没有这条绑定时，先按系统权限回话，不透露别人有没有绑定

            throw CubeError::notFound('这段搭建对话');
        }
        // S11 复测 1：解绑等于把会话放回「同企业都能看」，口径和会话的写权限一样：只给绑定人和企业超管。
        // 不先过 enter()：系统已经被删时，绑定人和超管也要能清掉这条绑定（S11 第三轮）
        BoundSession::assertMay($companyId, $userId, $binding, true);
        DB::transaction(function () use ($companyId, $app, $binding): void {
            $this->leases->lockRow($companyId, $app);
            if (CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app)->whereIn('status', CubeRun::ACTIVE)->exists()) {
                throw CubeError::runState('还有搭建没有结束，请先停掉再解除。');
            }
            CubeBinding::query()->whereKey($binding->id)->delete();
        });
        CubeAudit::unbound($request, $binding, $userId, $this->displayName($companyId, $userId));

        return $this->ok(['binding' => null]);
    }

    public function snapshot(Request $request, int $app): JsonResponse
    {
        $data = $request->validate(['level' => ['sometimes', 'in:catalog,summary,detail'], 'column_id' => ['required_if:level,detail', 'integer', 'min:1']]);
        [$companyId, $userId] = $this->enter($request, $app);
        $level = $data['level'] ?? 'catalog';
        if ($level !== 'detail') {
            $snap = $this->reader->catalog($companyId, $userId, $app, true);
            if ($level === 'catalog') {
                foreach ($snap['forms'] as $i => $f) {
                    unset($snap['forms'][$i]['fields']);
                }
            }

            return $this->ok($snap);
        }
        $column = (int) $data['column_id'];
        $form = collect(SystemReader::forms($this->reader->columns($companyId, $userId, $app)))->first(static fn ($c) => (int) $c['id'] === $column) ?? throw CubeError::notFound('这张表单');
        $def = $this->reader->definition($companyId, $userId, $app, $column);
        $flow = ($form['node_type'] ?? '') === 'flow_form' ? $this->reader->flow($companyId, $userId, $app, $column) : null;

        return $this->ok([
            'column_id' => $column, 'name' => (string) ($form['name'] ?? ''), 'node_type' => (string) $form['node_type'], 'definition_id' => $def['id'],
            // 认不出的字段类型只标出来，AI 不碰
            'fields' => array_map(static fn ($f) => $f + ['untouchable' => ! \App\Domain\Generation\Contract\FieldTypeVocabulary::isValid($f['type'])], $def['fields']),
            'flow' => $flow === null ? null : ['id' => $flow['id'], 'status' => $flow['status'], 'updated_at' => $flow['mark'], 'nodes' => count($flow['nodes'])],
        ]);
    }

    public function acquire(Request $request, int $app): JsonResponse
    {
        $data = $request->validate(['tab' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'], 'token' => ['sometimes', 'nullable', 'string', 'max:100'], 'takeover' => ['sometimes', 'boolean']]);
        [$companyId, $userId, $super] = $this->enter($request, $app);

        return $this->ok($this->leases->acquire($companyId, $userId, $this->displayName($companyId, $userId), $app, $data['tab'], $data['token'] ?? null, (bool) ($data['takeover'] ?? false), $super));
    }

    public function renew(Request $request, int $app): JsonResponse
    {
        $lease = $this->lease($request);
        [$companyId, $userId] = $this->enter($request, $app);

        return $this->ok($this->leases->renew($companyId, $userId, $app, $lease));
    }

    public function release(Request $request, int $app): JsonResponse
    {
        $lease = $this->lease($request);
        // 放手不要求权限还在：权限被收回的人也要能放开
        $this->base($request);
        $this->leases->release($this->companyId($request), $this->userId($request), $app, $lease);

        return $this->ok(['released' => true]);
    }

    public function requestLease(Request $request, int $app): JsonResponse
    {
        [$companyId, $userId] = $this->enter($request, $app);

        return $this->ok(['sent' => $this->leases->request($companyId, $userId, $this->displayName($companyId, $userId), $app)]);
    }

    public function preview(Request $request, int $app): JsonResponse
    {
        $data = $request->validate(['session_id' => ['required', 'integer', 'min:1']]);
        [$companyId, $userId] = $this->enter($request, $app);
        $this->access->assertEligible($companyId, $userId, $app);

        return $this->ok($this->checklist($companyId, $userId, $app, $this->ownBoundSession($companyId, $userId, $app, (int) $data['session_id'])));
    }

    /** 人点了「开始搭建」：建搭建记录，并让后台接着画没画完的图纸 */
    public function start(Request $request, SessionService $sessions, PipelineService $pipeline, AiBilling $billing): JsonResponse
    {
        $data = $request->validate([
            'system_app_id' => ['required', 'integer', 'min:1'], 'session_id' => ['required', 'integer', 'min:1'],
            'speed' => ['sometimes', 'in:slow,normal,fast'], 'client_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'max_forms' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.(int) config('cube_build.max_forms')],
        ]);
        $lease = $this->lease($request);
        $request->attributes->set(PlanGate::NO_CHARGE, true); // 真的派了画图任务才留预占
        $app = (int) $data['system_app_id'];
        [$companyId, $userId] = $this->enter($request, $app);
        $this->feature($companyId, $userId);
        $same = CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $app)->where('client_id', $data['client_id'])->first();
        if ($same !== null && ! SessionOwner::othersSession($companyId, $userId, (int) $same->session_id)) {
            return $this->ok(['run' => $this->store->presentRun($same)]);
        }
        $this->access->assertEligible($companyId, $userId, $app);
        $session = $this->ownBoundSession($companyId, $userId, $app, (int) $data['session_id']);
        $checklist = $this->checklist($companyId, $userId, $app, $session);
        if (count($checklist['forms'] ?? []) > (int) config('cube_build.max_forms')) {
            throw new CubeError('CUBE_TOO_MANY_FORMS', '这次要搭的表单太多了，建议用 AI 工作台来做。');
        }
        // 点数不够时可以只搭前几张；张数由规划方照着给，画图纸也在够数以后停
        $first = isset($data['max_forms']) ? (int) $data['max_forms'] : null;
        $checklist += ['max_forms' => $first];
        if (($checklist['points']['enough'] ?? true) === false && ($first === null || $first > (int) ($checklist['points']['affordable_forms'] ?? 0))) {
            throw new CubeError('CUBE_POINTS_LOW', '算力点不够搭完这一次，请先充值，或者减少要搭的表单。', 409, ['points' => $checklist['points']]);
        }
        $run = $this->runs->start($companyId, $userId, $app, $session, $data['client_id'], $data['speed'] ?? 'normal', $lease, $checklist);
        if ($run->wasRecentlyCreated) {
            $slot = false;
            try {
                if ($session->stage === Stage::Outline) {
                    $session = $sessions->confirmStage($session, $userId);
                }
                if (! in_array($session->stage, [Stage::Intent, Stage::Clarify], true) && ! $pipeline->isPipelineDone($session)) {
                    $slot = $billing->acquireRun($companyId, (int) $session->id, $userId);
                    if ($pipeline->start($session, $userId)) {
                        $request->attributes->set(PlanGate::NO_CHARGE, false);
                        $slot = false; // 画图任务结束时自己还
                    }
                }
            } catch (Throwable $e) {
                $this->runs->abortStart($run, '没能开始画图纸');
                if ($e instanceof \App\Support\Billing\BillingDenied) {
                    return $e->toResponse();
                }
                throw $e;
            } finally {
                if ($slot) {
                    $billing->releaseRun((int) $session->id);
                }
            }
        }

        return $this->ok(['run' => $this->store->presentRun($run)], $run->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['system_app_id' => ['required', 'integer', 'min:1']]);
        [$companyId, $userId] = $this->enter($request, (int) $data['system_app_id']);

        // R1：只列自己会话上的搭建（会话只给创建人）
        return $this->ok(CubeRun::query()->where('company_id', $companyId)->where('system_app_id', $data['system_app_id'])
            ->whereIn('session_id', AiGenSession::withTrashed()->where('company_id', $companyId)->where('user_id', $userId)->select('id'))->orderByDesc('id')->limit(20)->get()->map(fn ($r) => $this->store->presentRun($r))->all());
    }

    public function show(Request $request, int $run): JsonResponse
    {
        [$model] = $this->run($request, $run, false);
        $batches = CubeBatch::query()->where('run_id', $model->id)->orderBy('seq')->get()->map(fn ($b) => $this->store->brief($model, $b))->all();

        return $this->ok(['run' => $this->store->presentRun($model), 'batches' => $batches, 'todo' => array_values(array_filter($batches, static fn ($b) => in_array($b['status'], ['parked', 'blocked'], true)))]);
    }

    public function claim(Request $request, int $run): JsonResponse
    {
        $data = $request->validate(['fresh' => ['sometimes', 'boolean']]);
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($this->runs->claim($model, $userId, $lease, (bool) ($data['fresh'] ?? false)) + ['run' => $this->store->presentRun($model->refresh())]);
    }

    public function ticket(Request $request, int $run, string $step, TicketService $tickets): JsonResponse
    {
        $data = $request->validate(['base' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($tickets->issue($model, $this->runs->step($model, $step), $userId, $lease, isset($data['base']) ? (int) $data['base'] : null));
    }

    public function receipts(Request $request, int $run): JsonResponse
    {
        $data = $request->validate([
            'receipts' => ['required', 'array', 'min:1', 'max:50'],
            'receipts.*.id' => ['required', 'string', 'max:48'],
            'receipts.*.status' => ['required', 'in:done,failed,skipped,taken_over,undone'],
            'receipts.*.ms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3600000'],
            'receipts.*.refs' => ['sometimes', 'nullable', 'array', 'max:100'],
            // 栏目编号引擎报的是整数，字段编号是字符串，都收
            'receipts.*.refs.*' => [static function (string $at, mixed $v, \Closure $fail): void {
                if (! (is_int($v) && $v > 0) && ! (is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1)) {
                    $fail('编号格式不对');
                }
            }],
            'receipts.*.written' => ['sometimes', 'nullable', 'array', 'max:100'],
            'receipts.*.written.*' => ['string', 'max:500'],
            'receipts.*.observed' => ['sometimes', 'nullable', 'array', 'max:20'],
            'receipts.*.observed.*' => ['nullable', 'max:200'],
            'receipts.*.error' => ['sometimes', 'nullable', 'array:code,message'],
            'receipts.*.error.code' => ['required_with:receipts.*.error', 'in:TARGET_NOT_FOUND,BLOCKED,TIMEOUT,NETWORK,INVALID,CONFLICT,FORBIDDEN,UNSUPPORTED,PRECHECK,SKIPPED_BY_USER'],
            'receipts.*.error.message' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($this->runs->receipts($model, $userId, $lease, array_map(static fn ($r) => ['refs' => array_map('strval', $r['refs'] ?? [])] + $r, array_values($data['receipts']))) + ['run' => $this->store->presentRun($model->refresh())]);
    }

    public function verify(Request $request, int $run, string $step): JsonResponse
    {
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($this->runs->verify($model, $this->runs->step($model, $step), $userId, $lease));
    }

    public function replan(Request $request, int $run): JsonResponse
    {
        $data = $request->validate([
            'batch_id' => ['required', 'string', 'max:48'], 'reason' => ['required', 'in:takeover,conflict,failed'],
            'current' => ['sometimes', 'nullable', 'array'], 'current.fields' => ['sometimes', 'array', 'max:400'],
            'current.fields.*.id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'], 'current.fields.*.label' => ['sometimes', 'nullable', 'string', 'max:200'],
            'current.fields.*.type' => ['sometimes', 'nullable', 'string', 'max:32'], 'current.fields.*.parent' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        $current = $request->input('current');
        if (is_array($current) && strlen((string) json_encode($current)) > 400_000) {
            throw CubeError::step('画布内容太大，请先保存后再试。');
        }
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($this->runs->replan($model, $this->runs->batch($model, $data['batch_id']), $userId, $lease, $data['reason'], is_array($current) ? $current : null));
    }

    public function pause(Request $request, int $run): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'in:pause,takeover,away,failed,offline,lost'], 'text' => ['sometimes', 'nullable', 'string', 'max:300']]);
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);
        $this->runs->pause($model, $userId, $lease, $data['reason'], trim((string) ($data['text'] ?? '')));

        return $this->ok(['run' => $this->store->presentRun($model->refresh())]);
    }

    public function resume(Request $request, int $run): JsonResponse
    {
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);
        $changes = $this->runs->resume($model, $userId, $lease);

        return $this->ok(['run' => $this->store->presentRun($model->refresh()), 'changes' => $changes]);
    }

    /** 停止：不看执行权、不看搭建权限还在不在，只看是不是本人（或企业超管），而且马上生效 */
    public function stop(Request $request, int $run, PipelineService $pipeline): JsonResponse
    {
        $this->base($request);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $model = $this->ownRun($companyId, $userId, $this->runs->find($companyId, $run));
        $this->assertStarter($companyId, $userId, $model, '只有开始搭建的人或企业超级管理员可以停止。');
        $this->runs->stop($model);
        $session = AiGenSession::query()->where('company_id', $companyId)->find($model->session_id);
        if ($session !== null && PipelineProgress::isAlive($session)) {
            $pipeline->requestStop($session);
        }

        return $this->ok(['run' => $this->store->presentRun($model)]);
    }

    public function speed(Request $request, int $run): JsonResponse
    {
        $data = $request->validate(['speed' => ['required', 'in:slow,normal,fast']]);
        [$model, $userId] = $this->run($request, $run);
        // S11-2：同范围的同事不能改别人搭建的速度
        $this->assertStarter((int) $model->company_id, $userId, $model, '只有开始搭建的人或企业超级管理员可以调速度。');
        $model->update(['speed' => $data['speed']]);

        return $this->ok(['run' => $this->store->presentRun($model)]);
    }

    public function retract(Request $request, int $run, string $batch): JsonResponse
    {
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($this->runs->retract($model, $this->runs->batch($model, $batch), $userId, $lease) + ['run' => $this->store->presentRun($model->refresh())]);
    }

    public function retry(Request $request, int $run, string $batch): JsonResponse
    {
        $lease = $this->lease($request);
        [$model, $userId] = $this->run($request, $run);
        $this->runs->retry($model, $this->runs->batch($model, $batch), $userId, $lease);

        return $this->ok(['run' => $this->store->presentRun($model->refresh())]);
    }

    public function events(Request $request, int $run): JsonResponse
    {
        $data = $request->validate(['after' => ['sometimes', 'integer', 'min:0'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        [$model] = $this->run($request, $run, false);
        $after = (int) ($data['after'] ?? 0);
        $events = CubeEvent::query()->where('run_id', $model->id)->where('id', '>', $after)->orderBy('id')->limit((int) ($data['limit'] ?? 100))->get();

        return $this->ok([
            'events' => $events->map(static fn ($e) => ['id' => $e->id, 'type' => $e->type, 'at' => $e->created_at->toIso8601String(), 'data' => (object) ($e->data_json ?? [])])->all(),
            'next_after' => $events->last()?->id ?? $after, 'run' => $this->store->presentRun($model),
        ]);
    }

    public function summary(Request $request, int $run, Summary $summary): JsonResponse
    {
        [$model, $userId] = $this->run($request, $run);

        return $this->ok($summary->of($model, $userId));
    }

    // ---------------- 内部 ----------------

    /** @return array{0: int, 1: int, 2: bool} 企业、用户、是不是超管 */
    private function enter(Request $request, int $app, bool $live = true): array
    {
        $this->base($request);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);

        return [$companyId, $userId, $this->access->assert($companyId, $userId, $app, $live)['super']];
    }

    private function base(Request $request): void
    {
        CubeAccess::assertEnabled();
        $this->notDelegated($request);
        // 停止和放手不受频率限制：任何时候都要停得下来
        if (! $request->is('*/stop', '*/release') && ! RateLimiter::attempt('ai:cube:'.$this->companyId($request).':'.$this->userId($request), (int) config('cube_build.rate_per_minute', 180), static fn () => true)) {
            throw new CubeError('CUBE_RATE_LIMITED', '操作太频繁了，请稍等几秒再试。', 429);
        }
    }

    private function notDelegated(Request $request): void
    {
        if ((string) $request->headers->get('X-Delegate-Id', '') !== '') {
            throw new CubeError('CUBE_DELEGATE_FORBIDDEN', '代客户操作时不能使用 AI 搭建，请让客户自己的管理员来做。', 403);
        }
    }

    /** 开始搭建的人、现在拿着执行权的人、企业超管 */
    private function assertStarter(int $companyId, int $userId, CubeRun $model, string $message): void
    {
        $holder = CubeSystem::query()->where('company_id', $companyId)->where('system_app_id', $model->system_app_id)->value('lease_user_id');
        if ($model->user_id !== $userId && (int) $holder !== $userId && ! $this->reader->permission($companyId, $userId)['super']) {
            throw CubeError::forbidden($message);
        }
    }

    /** @return array{0: CubeRun, 1: int} */
    private function run(Request $request, int $id, bool $live = true): array
    {
        CubeAccess::assertEnabled();
        $run = $this->ownRun($this->companyId($request), $this->userId($request), $this->runs->find($this->companyId($request), $id));
        [, $userId] = $this->enter($request, $run->system_app_id, $live);

        return [$run, $userId];
    }

    /**
     * R1（会话只给创建人）：搭建记录跟着它那段会话走。别人会话上的搭建，回的跟「没有这次搭建」一字不差，
     * 而且排在系统权限检查之前，免得靠 403 / 404 分辨存不存在。会话已经删掉的老记录照旧。
     */
    private function ownRun(int $companyId, int $userId, CubeRun $run): CubeRun
    {
        if (SessionOwner::othersSession($companyId, $userId, (int) $run->session_id)) {
            throw CubeError::notFound('这次搭建');
        }

        return $run;
    }

    /** 绑定的会话也得是自己的；别人的跟没有绑定一样 */
    private function ownBoundSession(int $companyId, int $userId, int $app, int $sessionId): AiGenSession
    {
        if (SessionOwner::othersSession($companyId, $userId, $sessionId)) {
            throw CubeError::notFound('这个系统的搭建对话');
        }

        return RunService::boundSession($companyId, $app, $sessionId);
    }

    /** @return array<string, mixed> */
    private function lease(Request $request): array
    {
        return $request->validate(['lease' => ['required', 'array'], 'lease.token' => ['required', 'string', 'max:100'], 'lease.epoch' => ['required', 'integer', 'min:1']])['lease'];
    }

    /** @return array<string, mixed>|null */
    private function binding(int $companyId, int $app): ?array
    {
        $b = CubeBinding::query()->where('company_id', $companyId)->where('system_app_id', $app)->first();

        return $b === null ? null : ['session_id' => $b->session_id, 'system_app_id' => $b->system_app_id, 'bound_by' => $b->bound_by, 'bound_at' => $b->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function checklist(int $companyId, int $userId, int $app, AiGenSession $session): array
    {
        return RunService::planner()->preview($session, $this->runs->snapshot($companyId, $userId, $app, (int) $session->id));
    }

    private function feature(int $companyId, int $userId): void
    {
        app(AiBilling::class)->client()->feature($companyId, 'f_ai_studio', $userId);
    }

    /** 给同事看的名字用企业里的显示名，不用登录账号（可能是手机号） */
    private function displayName(int $companyId, int $userId): string
    {
        return (string) Cache::remember("ai:cube:name:{$companyId}:{$userId}", 600, static function () use ($companyId, $userId): string {
            foreach (app(CompanyProbe::class)->members($companyId, $userId) as $m) {
                if ($m['user_id'] === $userId && is_string($m['display_name'])) {
                    return mb_substr($m['display_name'], 0, 100);
                }
            }

            return '';
        });
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }
}
