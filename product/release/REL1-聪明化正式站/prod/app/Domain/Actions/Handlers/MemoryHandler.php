<?php

namespace App\Domain\Actions\Handlers;

use App\Domain\Actions\ActionAccess;
use App\Domain\Actions\ActionHandler;
use App\Domain\Actions\ActionOutcome;
use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\PendingAction;
use App\Domain\Memory\Memory;
use App\Domain\Memory\MemoryService;
use App\Models\AiGenSession;
use InvalidArgumentException;

/** 执行「记住」「忘掉」。企业级的要 AI 管理员。 */
class MemoryHandler implements ActionHandler
{
    public function __construct(private readonly MemoryService $memories, private readonly ActionAccess $access) {}

    public function kinds(): array
    {
        return [PendingAction::MEMORY_CREATE, PendingAction::MEMORY_DELETE];
    }

    public function execute(PendingAction $action, AiGenSession $session, callable $progress): ActionOutcome
    {
        $companyId = (int) $session->company_id;
        $userId = (int) $action->user_id;
        $p = $action->payload_json;

        if ($action->kind === PendingAction::MEMORY_DELETE) {
            $memory = Memory::query()->where('company_id', $companyId)->whereKey((int) ($p['memory_id'] ?? 0))
                ->where(fn ($q) => $q->where('scope', Memory::SCOPE_COMPANY)->orWhere('session_id', $session->id))->first();
            if ($memory === null) {
                throw new ActionRefused('这条记忆已经被删掉了。');
            }
            $this->assertScope($companyId, $userId, $memory->scope);
            if ($memory->content !== (string) ($p['content'] ?? '')) {
                throw new ActionRefused('这条记忆在预览之后被改过，没有删除。请重新说一遍。');
            }
            $this->memories->delete($memory);

            return ActionOutcome::done('已经忘掉：'.$memory->content);
        }

        $scope = (string) ($p['scope'] ?? Memory::SCOPE_SESSION);
        $this->assertScope($companyId, $userId, $scope);
        try {
            $memory = $this->memories->create($companyId, $scope, $session, (string) ($p['content'] ?? ''), $userId, Memory::SOURCE_CHAT);
        } catch (InvalidArgumentException $e) {
            throw new ActionRefused($e->getMessage());
        }

        return ActionOutcome::done('记住了：'.$memory->content, ['memory_id' => (int) $memory->id]);
    }

    private function assertScope(int $companyId, int $userId, string $scope): void
    {
        if ($scope === Memory::SCOPE_COMPANY && ! $this->access->isAdmin($companyId, $userId)) {
            throw new ActionRefused('整个企业都生效的记忆需要 AI 管理员来改，你现在没有这个权限，没有执行。');
        }
    }
}
