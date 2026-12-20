<?php

namespace App\Domain\Actions\Data;

use App\Domain\Actions\ActionRefused;
use App\Domain\CubeBuild\BoundSession;
use App\Domain\Generation\ImportRunStatus;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Publish\DemoData\DemoDataSeeder;
use Illuminate\Support\Facades\Cache;

/**
 * 演示数据能不能生成 / 清除。判断口径与 PublishController 的按钮一致（同一个开关、同一把锁、同一本账）。
 */
class DemoGate
{
    /** @return array{app_id: int, id_map: array<string, mixed>, live: int} */
    public function check(AiGenSession $session): array
    {
        if (! (bool) config('atomic.demo_data_enabled')) {
            throw new ActionRefused('演示数据功能没有开启，请联系平台管理员。');
        }
        if (BoundSession::bound((int) $session->company_id, (int) $session->id)) {
            throw new ActionRefused('这段对话正在帮您搭「CUBE系统设置」里的系统，不能从这里处理演示数据。');
        }
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)->where('company_id', $session->company_id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->orderByDesc('id')->first();
        $appId = (int) $session->target_system_app_id;
        if ($run === null || $appId <= 0 || ! in_array($run->status, [ImportRunStatus::Succeeded, ImportRunStatus::PartiallySucceeded], true)) {
            throw new ActionRefused('这套系统还没有发布成功，没法处理演示数据。请先点「发布」。');
        }
        $running = AiGenImportRun::query()
            ->where('company_id', $session->company_id)->where('session_id', $session->id)
            ->where('kind', AiGenImportRun::KIND_DEMO)->where('status', ImportRunStatus::Running->value)->exists();
        if ($running) {
            throw new ActionRefused('演示数据正在生成中，等它做完再操作。');
        }
        $probe = $this->lock($session, 5);
        if (! $probe->get()) {
            throw new ActionRefused('演示数据正在清除中，请稍后再试。');
        }
        $probe->release();

        return [
            'app_id' => $appId,
            'id_map' => is_array($run->id_map_json) ? $run->id_map_json : [],
            'live' => (int) DemoDataSeeder::summary((int) $session->company_id, (int) $session->id, $appId)['live'],
        ];
    }

    /** 与 PublishController::demoLockKey 是同一把锁 */
    public function lock(AiGenSession $session, int $seconds): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock('ai-demo-clear:'.(int) $session->company_id.':'.(int) $session->target_system_app_id, $seconds);
    }
}
