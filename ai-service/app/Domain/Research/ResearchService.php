<?php

namespace App\Domain\Research;

use App\Billing\QuotaException;
use App\Billing\QuotaGuard;
use App\Domain\Context\AiContextSetting;
use App\Domain\Context\ExternalAiGate;
use App\Domain\Context\ContextCharge;
use App\Domain\Context\UntrustedData;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelHealth;
use App\Infrastructure\Llm\WebSearch;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 联网调研（契约 17 · A4）：Kimi 搜索 → 模型整理成带来源链接的「调研笔记」存会话。
 *
 * 不搜的情况（都记一行 skipped，回合里可以照着说明）：企业关了联网 / 平台关了 / Kimi 不可用 / 超出本会话次数或点数上限 / 额度不足。
 */
class ResearchService
{
    public function __construct(
        private readonly WebSearch $search,
        private readonly ModelGateway $gateway,
        private readonly ContextCharge $charge,
    ) {}

    /** @return array<string, mixed> */
    public static function cfg(): array
    {
        return (array) config('ai_models.research', []);
    }

    /**
     * 现在能不能搜；不能时给出原因（给前端和回合用）。
     *
     * @return array{available: bool, reason: ?string, message: ?string, used: int, max: int}
     */
    public function availability(int $companyId, int $sessionId): array
    {
        $c = self::cfg();
        $used = $this->usedCount($companyId, $sessionId);
        $max = (int) ($c['max_per_session'] ?? 6);
        $base = ['used' => $used, 'max' => $max];
        if (! (bool) ($c['enabled'] ?? true)) {
            return $base + ['available' => false, 'reason' => 'platform_disabled', 'message' => '平台未开启联网搜索，本次按已有知识生成。'];
        }
        if (! AiContextSetting::forCompany($companyId)['web_search_enabled']) {
            return $base + ['available' => false, 'reason' => 'company_disabled', 'message' => '企业已关闭联网搜索，本次按已有知识生成。'];
        }
        // 企业「外部 AI 授权」（AIK）：检索词要发给 Kimi，未授权就不搜
        $blocked = ExternalAiGate::researchBlock($companyId);
        if ($blocked !== null) {
            return $base + ['available' => false, 'reason' => 'consent_required', 'message' => $blocked];
        }
        if (! $this->search->available()) {
            return $base + ['available' => false, 'reason' => 'unavailable', 'message' => '联网搜索暂不可用（未配置 Kimi），本次按已有知识生成。'];
        }
        if ($max > 0 && $used >= $max) {
            return $base + ['available' => false, 'reason' => 'session_limit', 'message' => "本会话联网搜索已达上限（{$max} 次），本次按已有资料生成。"];
        }
        $maxPoints = (float) ($c['max_points_per_session'] ?? 0);
        if ($maxPoints > 0 && $this->usedPoints($companyId, $sessionId) >= $maxPoints) {
            return $base + ['available' => false, 'reason' => 'session_points_limit', 'message' => '本会话联网搜索费用已达上限，本次按已有资料生成。'];
        }

        return $base + ['available' => true, 'reason' => null, 'message' => null];
    }

    /**
     * 建一条待办笔记（HTTP 接口先回 202，再在响应后执行）。
     *
     * 「数次数 + 建 pending」是原子的（XA · RA P2-1）：锁住会话行再数，pending（还没跑完的）也占名额，
     * 并发发 20 次也只有前 max_per_session 条是 pending，其余直接记成 skipped（不搜、不扣点）。
     * 卡死超过 15 分钟的 pending 不再占名额（afterResponse 任务进程没了的兜底）。
     */
    public function open(AiGenSession $session, ?int $userId, string $query, string $origin = 'manual'): AiResearchNote
    {
        $max = (int) (self::cfg()['max_per_session'] ?? 6);

        return DB::transaction(function () use ($session, $userId, $query, $origin, $max): AiResearchNote {
            AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();
            $row = [
                'company_id' => (int) $session->company_id,
                'session_id' => (int) $session->id,
                'user_id' => $userId,
                'origin' => $origin,
                'query' => mb_substr(self::cleanQuery($query), 0, 300),
                'status' => AiResearchNote::STATUS_PENDING,
            ];
            if ($max > 0 && $this->slotsTaken((int) $session->company_id, (int) $session->id) >= $max) {
                $row['status'] = AiResearchNote::STATUS_SKIPPED;
                $row['error'] = "本会话联网搜索已达上限（{$max} 次），本次按已有资料生成。";
            }

            return AiResearchNote::query()->create($row);
        });
    }

    /** 已占的名额：做完的、失败的、还在跑的（15 分钟内建的 pending） */
    public function slotsTaken(int $companyId, int $sessionId): int
    {
        return AiResearchNote::query()->where('company_id', $companyId)->where('session_id', $sessionId)
            ->where(fn ($q) => $q->whereIn('status', [AiResearchNote::STATUS_DONE, AiResearchNote::STATUS_FAILED])
                ->orWhere(fn ($p) => $p->where('status', AiResearchNote::STATUS_PENDING)->where('created_at', '>=', now()->subMinutes(15))))
            ->count();
    }

    /** 执行一条笔记的搜索与整理；不往外抛 */
    public function run(AiResearchNote $note): AiResearchNote
    {
        if ($note->status !== AiResearchNote::STATUS_PENDING) {
            // open() 时已超上限（记成 skipped）或已经跑过：不再搜
            return $note;
        }
        $avail = $this->availability($note->company_id, $note->session_id);
        if (! $avail['available']) {
            return $this->finish($note, AiResearchNote::STATUS_SKIPPED, null, [], [], $avail['message']);
        }
        if ($note->query === '') {
            return $this->finish($note, AiResearchNote::STATUS_SKIPPED, null, [], [], '检索词为空。');
        }

        try {
            app(QuotaGuard::class)->beforeModelCall();
        } catch (QuotaException $e) {
            return $this->finish($note, AiResearchNote::STATUS_SKIPPED, null, [], [], 'AI 额度不足，本次不联网搜索。');
        }

        try {
            $out = $this->search->search($note->query, max(1, (int) (self::cfg()['results_per_query'] ?? 6)));
        } catch (DeepSeekException $e) {
            Log::warning('ai.research.search_failed', ['note_id' => $note->id, 'error' => ModelHealth::scrub($e->getMessage())]);

            return $this->finish($note, AiResearchNote::STATUS_FAILED, null, [], [], '联网搜索失败，本次按已有知识生成。');
        }
        $note->endpoint = $out['endpoint'];
        $note->points = $this->charge->record($note->company_id, $note->user_id, $note->session_id, 'kimi-web-search', (float) (self::cfg()['points_per_search'] ?? 0));

        $sources = $out['results'];
        if ($sources === [] && ($out['answer'] ?? null) === null) {
            return $this->finish($note, AiResearchNote::STATUS_DONE, '没有搜到相关结果。', [], [], null);
        }

        [$summary, $findings] = $this->summarize($note->query, $sources, $out['answer'] ?? null);

        return $this->finish($note, AiResearchNote::STATUS_DONE, $summary, $findings, $sources, null);
    }

    /**
     * 让模型把搜索结果整理成要点（每条带来源序号）。整理失败就退回摘录。
     *
     * @return array{0: string, 1: list<array{point: string, sources: list<int>}>}
     */
    private function summarize(string $query, array $sources, ?string $answer): array
    {
        $lines = [];
        foreach ($sources as $i => $s) {
            $lines[] = '['.($i + 1).'] '.$s['title'].' | '.$s['url']."\n".mb_substr((string) $s['snippet'], 0, 800);
        }
        $material = implode("\n\n", $lines).($answer !== null ? "\n\n搜索助手的回答：\n".$answer : '');

        try {
            $r = $this->gateway->purpose('fast')->chatJson([
                ['role' => 'system', 'content' => "你是行业调研助手，把搜索结果整理成「做企业业务系统」用得上的要点：法规与标准要求、行业通行流程、必备单据与字段、常见审批规则、术语。\n"
                    .UntrustedData::NOTICE."\n"
                    .'只输出 JSON：{"summary":"两三句话的结论","findings":[{"point":"要点","sources":[来源序号]}]}，最多 8 条，不要编造来源里没有的内容。'],
                ['role' => 'user', 'content' => "检索词：{$query}\n\n".UntrustedData::wrap('web_search', $material)],
            ], ['temperature' => 0.2, 'max_tokens' => 2048]);
            $j = json_decode($r->content, true);
            if (! is_array($j) && preg_match('/\{.*\}/s', $r->content, $m)) {
                $j = json_decode($m[0], true);
            }
            if (is_array($j)) {
                $findings = [];
                foreach ((array) ($j['findings'] ?? []) as $f) {
                    if (is_array($f) && is_string($f['point'] ?? null) && trim($f['point']) !== '') {
                        $findings[] = [
                            'point' => mb_substr(trim($f['point']), 0, 400),
                            'sources' => array_values(array_filter(array_map('intval', (array) ($f['sources'] ?? [])), static fn (int $n): bool => $n >= 1 && $n <= count($sources))),
                        ];
                    }
                }

                return [mb_substr((string) ($j['summary'] ?? ''), 0, 1000), array_slice($findings, 0, 8)];
            }
        } catch (Throwable $e) {
            Log::info('ai.research.summarize_failed', ['error' => ModelHealth::scrub($e->getMessage())]);
        }

        $findings = [];
        foreach (array_slice($sources, 0, 5) as $i => $s) {
            if ((string) $s['snippet'] !== '') {
                $findings[] = ['point' => mb_substr((string) $s['snippet'], 0, 300), 'sources' => [$i + 1]];
            }
        }

        return [$answer !== null ? mb_substr($answer, 0, 1000) : '以下为搜索结果摘录。', $findings];
    }

    private function finish(AiResearchNote $note, string $status, ?string $summary, array $findings, array $sources, ?string $error): AiResearchNote
    {
        $note->forceFill([
            'status' => $status,
            'summary' => $summary,
            'findings_json' => $findings,
            'sources_json' => array_values($sources),
            'error' => $error !== null ? mb_substr($error, 0, 500) : null,
        ])->save();

        return $note;
    }

    public function usedCount(int $companyId, int $sessionId): int
    {
        return AiResearchNote::query()->where('company_id', $companyId)->where('session_id', $sessionId)
            ->whereIn('status', [AiResearchNote::STATUS_DONE, AiResearchNote::STATUS_FAILED])->count();
    }

    public function usedPoints(int $companyId, int $sessionId): float
    {
        return (float) AiResearchNote::query()->where('company_id', $companyId)->where('session_id', $sessionId)->sum('points');
    }

    /** 检索词只留一行、去掉控制字符 */
    public static function cleanQuery(string $q): string
    {
        $q = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $q) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $q) ?? '');
    }
}
