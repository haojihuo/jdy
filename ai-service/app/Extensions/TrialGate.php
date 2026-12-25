<?php

namespace App\Extensions;

use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Tools\Definition\ToolDefinitionException;
use Illuminate\Support\Facades\DB;

/** 试过、人点了都对，才能发布（契约 product/76 第 3 节）。搭建页和对话都走这里，没有例外 */
class TrialGate
{
    /**
     * 试跑时带进运行记录的指纹。只试了一部分输出项的不算整份试跑，不给指纹。
     *
     * @return array{fingerprint?: string, settled?: string}
     */
    public static function context(AiTool $tool, bool $partial): array
    {
        if ($partial || ! ExtName::enabled()) {
            return [];
        }
        $fp = self::fingerprint($tool);

        return $fp === null ? [] : ['fingerprint' => $fp, 'settled' => Fingerprint::settled((array) $tool->draft)];
    }

    /** @return array{required: bool, ok: bool, reason: string|null} */
    public function state(AiTool $tool): array
    {
        return $this->states([$tool])[(int) $tool->id];
    }

    /**
     * 一批扩展一起查，列表不逐个查库。
     *
     * @param  iterable<AiTool>  $tools
     * @return array<int, array{required: bool, ok: bool, reason: string|null}>
     */
    public function states(iterable $tools): array
    {
        $tools = collect($tools);
        $seen = ToolTrial::query()->whereNull('revoked_at')->whereIn('tool_id', $tools->pluck('id')->all())->get(['company_id', 'tool_id', 'run_id', 'fingerprint'])->groupBy('tool_id');
        $runs = self::contexts($seen->flatten(1)->pluck('run_id')->all());
        $out = [];
        foreach ($tools as $tool) {
            $mine = $seen->get($tool->id, collect())->where('company_id', (int) $tool->company_id);
            $ok = $mine->contains(static fn (ToolTrial $t): bool => self::fits(['fingerprint' => $t->fingerprint] + ($runs[(int) $t->run_id] ?? []), $tool));
            $out[(int) $tool->id] = ['required' => true, 'ok' => $ok, 'reason' => $ok ? null : ($mine->isEmpty() ? 'never' : 'changed')];
        }

        return $out;
    }

    /** 发布前最后一道：调用方要先锁住这一行 */
    public function assertPublishable(AiTool $tool): void
    {
        $state = $this->state($tool);
        if (! $state['ok']) {
            throw $state['reason'] === 'changed' ? ExtException::trialStale() : ExtException::trialRequired();
        }
    }

    /**
     * 人看过试跑结果，点了「都对」。重复点只记一次。
     */
    public function confirm(int $companyId, int $toolId, int $runId, int $userId): ToolTrial
    {
        return DB::transaction(function () use ($companyId, $toolId, $runId, $userId): ToolTrial {
            $tool = AiTool::query()->where('company_id', $companyId)->whereKey($toolId)->lockForUpdate()->first();
            $run = AiToolRun::query()->where('company_id', $companyId)->where('tool_id', $toolId)->whereKey($runId)->first();
            if ($tool === null || $run === null) {
                throw ExtException::trialInvalid();
            }
            $done = ToolTrial::query()->where('run_id', $runId)->first();
            if ($done !== null && $done->revoked_at === null) {
                return $done;
            }
            $fp = self::fingerprint($tool);
            if ($fp === null || ! $this->usable($run) || ! self::fits((array) $run->context, $tool)) {
                throw ExtException::trialInvalid();
            }

            // 说过「有不对的」又改口：还是原来那一条，重新生效
            return ToolTrial::query()->updateOrCreate(['run_id' => $runId], [
                'company_id' => $companyId, 'tool_id' => $toolId, 'fingerprint' => $fp, 'confirmed_by' => $userId, 'revoked_at' => null,
            ]);
        });
    }

    /** 人说「有不对的」：这个扩展里同样内容以前点过的「都对」一起作废。已经发布出去的那一版不受影响 */
    public function reject(int $companyId, int $toolId, int $runId): void
    {
        DB::transaction(function () use ($companyId, $toolId, $runId): void {
            // 和发布抢同一把锁，不会一边作废一边发出去
            AiTool::query()->where('company_id', $companyId)->whereKey($toolId)->lockForUpdate()->first();
            $run = AiToolRun::query()->where('company_id', $companyId)->where('tool_id', $toolId)->whereKey($runId)->first();
            $bad = (array) $run?->context;
            if (($bad['fingerprint'] ?? '') === '') {
                return;
            }
            $trials = ToolTrial::query()->where('company_id', $companyId)->where('tool_id', $toolId)->whereNull('revoked_at')->get(['id', 'run_id', 'fingerprint']);
            $runs = self::contexts($trials->pluck('run_id')->all());
            // 有一边是以前的记录，说不清是不是同一份内容的，也作废：宁可让人再试一次
            $same = $trials->filter(static function (ToolTrial $t) use ($bad, $runs): bool {
                $was = (string) ($runs[(int) $t->run_id]['settled'] ?? '');

                return $was === '' || ($bad['settled'] ?? '') === '' || $was === $bad['settled'] || $t->fingerprint === $bad['fingerprint'];
            });
            ToolTrial::query()->whereKey($same->modelKeys())->update(['revoked_at' => now()]);
        });
    }

    /**
     * 那次试的和现在的草稿是不是一回事。记了 settled 的只看它；以前的记录按随机度的两种写法比。
     *
     * @param  array<string, mixed>  $context  试跑记录里的上下文
     */
    public static function fits(array $context, AiTool $tool): bool
    {
        try {
            $settled = (string) ($context['settled'] ?? '');

            return $settled !== '' ? hash_equals(Fingerprint::settled((array) $tool->draft), $settled)
                : in_array((string) ($context['fingerprint'] ?? ''), Fingerprint::spellings((array) $tool->draft), true);
        } catch (ToolDefinitionException) {
            return false;
        }
    }

    /**
     * @param  list<int>  $runIds
     * @return array<int, array<string, mixed>>
     */
    private static function contexts(array $runIds): array
    {
        return $runIds === [] ? [] : AiToolRun::query()->whereIn('id', $runIds)->get(['id', 'context'])
            ->mapWithKeys(static fn (AiToolRun $r): array => [(int) $r->id => (array) $r->context])->all();
    }

    /** 整份试跑、成功、至少一项有内容 */
    private function usable(AiToolRun $run): bool
    {
        $stored = is_array($run->outputs) ? $run->outputs : [];
        if ($run->kind !== AiToolRun::KIND_TEST || $run->status !== AiToolRun::STATUS_SUCCEEDED
            || isset($stored['node_test']) || ($run->context['trigger'] ?? '') !== 'test') {
            return false;
        }
        foreach (is_array($stored['outputs'] ?? null) ? $stored['outputs'] : [] as $v) {
            if ($v !== null && $v !== '' && $v !== []) {
                return true;
            }
        }

        return false;
    }

    public static function fingerprint(AiTool $tool): ?string
    {
        try {
            return Fingerprint::of((array) $tool->draft);
        } catch (ToolDefinitionException) {
            return null;
        }
    }
}
