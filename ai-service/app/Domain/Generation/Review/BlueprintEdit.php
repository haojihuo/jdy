<?php

namespace App\Domain\Generation\Review;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\PrecheckService;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/** 程序改蓝图（一键修、补审批人）：没有别的事在跑才改，存成新的一版，重新自检 */
class BlueprintEdit
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PrecheckService $precheck,
        private readonly ImportRunService $runs,
    ) {}

    /** @throws StageConflictException */
    public function assertIdle(AiGenSession $session, bool $inTurn = false): void
    {
        if (PipelineProgress::isAlive($session) || (! $inTurn && TurnStream::isRunning($session)) || $this->runs->importInFlight($session)) {
            throw StageConflictException::busy($session->status, $session->stage);
        }
    }

    /**
     * 记在产物那一格：预检的上游就是它，撤回时也回得来。
     *
     * @param  bool  $inTurn  就在对话回合里改（回合是自己的，不算别人占着）
     *
     * @throws StageConflictException
     */
    public function save(AiGenSession $session, Blueprint $bp, ?int $userId, bool $inTurn = false): AiGenBlueprint
    {
        $this->assertIdle($session, $inTurn);
        // 自检没过时会话停在「失败」，那是要人来修的状态，照样能存
        $this->sessions->beginGeneration($session, Stage::Precheck);
        try {
            $saved = $this->blueprints->save($session, Stage::Artifacts, $bp, 'human', $userId);
            $this->blueprints->confirm($saved);
        } finally {
            $session->update(['status' => SessionStatus::Active->value]);
        }
        $this->precheck->run($session, $userId);
        $session->refresh();

        return $saved;
    }
}
