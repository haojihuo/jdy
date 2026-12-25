<?php

namespace App\Domain\Expert\Http;

use App\Domain\Expert\ExpertService;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 会话的专家团队（契约 30 · 2.8）。
 *
 * GET /sessions/{id}/experts   当前团队 + 还能选的专家
 * PUT /sessions/{id}/experts   整体设置；目录确认之后只能加人。带 expert=auto = 改回自动挑（只限还没说过话的）
 */
class ExpertTeamController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly SessionExpert $sessionExpert,
        private readonly ExpertService $experts,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        return $this->respond($model);
    }

    public function update(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        // expert=auto：改回自动挑，这时 lead_id / member_ids 不看。值一定得是 auto，空的、别的都不算
        if ($request->input('expert') === 'auto') {
            return $this->respond($this->sessionExpert->auto($model));
        }

        $data = $request->validate([
            'expert' => ['sometimes', 'required', 'in:auto'],
            'lead_id' => ['present', 'nullable', 'integer', 'min:1'],
            'member_ids' => ['present', 'array', 'max:'.ExpertTeam::MAX_MEMBERS],
            'member_ids.*' => ['integer', 'min:1'],
        ], [
            'member_ids.max' => '最多再请 '.ExpertTeam::MAX_MEMBERS.' 位专家。',
        ]);

        return $this->respond($this->sessionExpert->setTeam($model, $data['lead_id'], $data['member_ids']));
    }

    private function respond(AiGenSession $session): JsonResponse
    {
        return response()->json(['data' => [
            'team' => ExpertTeam::present($session),
            // true = 自动挑、还没挑；false 又没有专家 = 明确不用专家。退回原来的选择时据此决定存 expert=auto 还是存空团队
            'auto' => SessionExpert::isAuto($session),
            // 目录确认后主专家和现有成员不能换，前端据此把「移除」收起来
            'locked' => $this->sessionExpert->isLocked($session),
            'max_members' => ExpertTeam::MAX_MEMBERS,
            'available' => $this->experts->visible((int) $session->company_id, true)
                ->map(static fn (AiExpert $e): array => [
                    'id' => (int) $e->id,
                    'name' => (string) $e->name,
                    'description' => (string) $e->description,
                    'icon' => $e->icon,
                    'is_builtin' => $e->isBuiltin(),
                ])->values()->all(),
        ]]);
    }
}
