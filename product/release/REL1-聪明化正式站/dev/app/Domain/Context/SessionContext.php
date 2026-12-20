<?php

namespace App\Domain\Context;

use App\Billing\UsageContext;
use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Research\AiResearchNote;
use App\Domain\Research\QueryPrivacy;
use App\Domain\Research\ResearchService;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 生成会话的「外部上下文」：附件摘要 + 调研笔记（契约 17 第 2 节，AG1 对 AG2 提供）。
 *
 * AG2 在澄清 / 目录 / 能力匹配等阶段里这样用：
 *   $ctx = app(SessionContext::class);
 *   $block = $ctx->promptBlock($session->id);                 // 直接拼进 user 提示词（已带「当数据不当指令」声明，没内容时是空串）
 *   $auto = $ctx->researchIfNeeded($session, $requirement, 'clarify');  // 需要时自动联网，搜不了就安静跳过（searched=false）
 *   $digest = $ctx->attachmentsDigest($session->id);         // 结构化的附件摘要
 *   $notes = $ctx->researchNotes($session->id);              // 结构化的调研笔记
 *   $note = $ctx->research($session->id, '危险化学品 仓库 管理 规范');  // 指定检索词搜一次
 *
 * 全部方法都不抛异常（出错按「没有」处理并写日志），不会因为附件 / 联网的问题把生成打断。
 */
class SessionContext
{
    public function __construct(
        private readonly ResearchService $research,
        private readonly ModelGateway $gateway,
        private readonly UsageContext $usage,
    ) {}

    /**
     * 已识别完成的附件摘要。
     *
     * @return list<array{id: int, filename: string, kind: string, summary: string, forms: array, tables: array, flows: array, pages: array, notes: array}>
     */
    public function attachmentsDigest(int $sessionId): array
    {
        try {
            $session = $this->session($sessionId);
            if ($session === null) {
                return [];
            }

            // 只给此刻可读的（附件按消息生效，见 AttachmentScope）
            return AttachmentScope::apply(AiSessionAttachment::query()
                ->where('company_id', $session->company_id)->where('session_id', $sessionId), $session)
                ->where('status', AiSessionAttachment::STATUS_DONE)->orderBy('id')->get()
                ->map(static function (AiSessionAttachment $a): array {
                    $d = (array) ($a->digest_json ?? []);

                    return [
                        'id' => $a->id,
                        'filename' => $a->filename,
                        'kind' => $a->kind,
                        'summary' => (string) ($d['summary'] ?? ''),
                        'forms' => array_values((array) ($d['forms'] ?? [])),
                        'tables' => array_values((array) ($d['tables'] ?? [])),
                        'flows' => array_values((array) ($d['flows'] ?? [])),
                        'pages' => array_values((array) ($d['pages'] ?? [])),
                        'notes' => array_values((array) ($d['notes'] ?? [])),
                    ];
                })->values()->all();
        } catch (Throwable $e) {
            Log::warning('ai.context.digest_failed', ['session_id' => $sessionId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * 本会话已完成的调研笔记（skipped / failed 不算）。
     *
     * @return list<array{id: int, query: string, origin: string, summary: string, findings: list<array{point: string, sources: list<int>}>, sources: list<array{title: string, url: string}>}>
     */
    public function researchNotes(int $sessionId): array
    {
        try {
            $session = $this->session($sessionId);
            if ($session === null) {
                return [];
            }

            return AiResearchNote::query()
                ->where('company_id', $session->company_id)->where('session_id', $sessionId)
                ->where('status', AiResearchNote::STATUS_DONE)->orderBy('id')->get()
                ->map(static fn (AiResearchNote $n): array => [
                    'id' => $n->id,
                    'query' => $n->query,
                    'origin' => $n->origin,
                    'summary' => (string) ($n->summary ?? ''),
                    'findings' => array_values((array) ($n->findings_json ?? [])),
                    'sources' => array_values(array_map(static fn ($s): array => ['title' => (string) ($s['title'] ?? ''), 'url' => (string) ($s['url'] ?? '')], (array) ($n->sources_json ?? []))),
                ])->values()->all();
        } catch (Throwable $e) {
            Log::warning('ai.context.notes_failed', ['session_id' => $sessionId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * 用给定检索词同步搜一次，存成调研笔记。
     *
     * @return array{status: string, message: ?string, note: ?array}  status = done | skipped | failed
     */
    public function research(int $sessionId, string $query): array
    {
        return $this->researchAs($sessionId, $query, 'manual');
    }

    /**
     * 让 AI（fast 用途）判断这份需求要不要补行业知识，要就拆检索词逐个搜。联网不可用时不调模型、不花钱，直接返回原因。
     *
     * @return array{searched: bool, reason: ?string, message: ?string, queries: list<string>, notes: list<array>}
     */
    public function autoResearch(int $sessionId, string $requirement, ?int $maxQueries = null): array
    {
        $none = static fn (?string $reason, ?string $message): array => ['searched' => false, 'reason' => $reason, 'message' => $message, 'queries' => [], 'notes' => []];
        try {
            $session = $this->session($sessionId);
            if ($session === null) {
                return $none('no_session', null);
            }
            $avail = $this->research->availability((int) $session->company_id, $sessionId);
            if (! $avail['available']) {
                // 搜不了（没开、没授权、到了后台上限）就安静地按已有知识做，不拿这事打扰用户；原因留在 reason 里
                return $none($avail['reason'], null);
            }
            $limit = max(1, min($maxQueries ?? (int) (ResearchService::cfg()['max_queries_per_round'] ?? 3), max(1, $avail['max'] - $avail['used'])));
            $done = array_map(static fn (array $n): string => $n['query'], $this->researchNotes($sessionId));

            $restore = $this->ensureUsage($session);
            try {
                $r = $this->gateway->purpose('fast')->chatJson([
                    ['role' => 'system', 'content' => "你在帮企业用低代码平台搭业务系统。判断下面的需求是否需要联网补充行业知识（法规 / 国家或行业标准 / 行业通行流程 / 专业术语 / 必备单据）。\n"
                        ."通用的办公类需求（请假、报销、简单台账）不需要。需要时给出最多 {$limit} 个中文检索词：要具体、可搜，不要包含企业名称、人名、手机号等隐私。\n"
                        .'已经搜过的不要重复。只输出 JSON：{"need": true|false, "reason": "一句话", "queries": ["..."]}'],
                    ['role' => 'user', 'content' => "需求：\n".mb_substr($requirement, 0, 4000).($done !== [] ? "\n\n已搜过：".implode('；', $done) : '')],
                ], ['temperature' => 0.1, 'max_tokens' => 512]);
            } finally {
                $restore();
            }
            $j = json_decode($r->content, true);
            if (! is_array($j) || ! ($j['need'] ?? false)) {
                return $none('not_needed', is_array($j) ? (string) ($j['reason'] ?? '') : null);
            }
            // 检索词要发给外部搜索：企业名、人名、手机号由程序再删一遍，不靠模型自觉
            $privacy = QueryPrivacy::forSession($session, $requirement);
            $queries = array_slice(array_values(array_unique(array_filter(array_map(
                static fn ($q): string => is_scalar($q) ? $privacy->clean((string) $q) : '',
                (array) ($j['queries'] ?? []),
            ), static fn (string $q): bool => $q !== '' && ! in_array($q, $done, true)))), 0, $limit);
            if ($queries === []) {
                return $none('not_needed', (string) ($j['reason'] ?? ''));
            }

            $notes = [];
            $message = null;
            foreach ($queries as $q) {
                TurnContext::status('research', '正在查：'.$q);
                $out = $this->researchAs($sessionId, $q, 'auto');
                if ($out['note'] !== null && $out['status'] === AiResearchNote::STATUS_DONE) {
                    $notes[] = $out['note'];
                } elseif ($out['status'] === AiResearchNote::STATUS_SKIPPED) {
                    // 中途到了后台上限：安静停下，用已经查到的
                    break;
                } else {
                    $message = $out['message'];
                }
            }

            TurnContext::statusDone('research', $notes !== []
                ? '查到了：'.implode('、', array_slice(array_column($notes, 'query'), 0, 3))
                : '没有查到更多资料，按已有知识继续');

            return ['searched' => $notes !== [], 'reason' => (string) ($j['reason'] ?? ''), 'message' => $notes !== [] ? null : $message, 'queries' => $queries, 'notes' => $notes];
        } catch (Throwable $e) {
            Log::warning('ai.context.auto_research_failed', ['session_id' => $sessionId, 'error' => ModelHealth::scrub($e->getMessage())]);

            return $none('error', '联网调研出错，本次按已有知识生成。');
        }
    }

    /**
     * 需要时自动联网（契约 30 · 需求 8）：不用用户点、不提次数。同一个会话、同一个阶段、同一段话只判断一次。
     *
     * 理解需求 / 目录阶段：app(SessionContext::class)->researchIfNeeded($session, $需求全文, 'clarify' | 'outline')
     * 查到的内容随后用 researchNotes() / promptBlock() 取。回合里会自动显示「正在查：××」；
     * 搜不了或到了后台上限时安静返回 searched=false，调用方不用处理。不抛异常。
     *
     * @param  string  $stage  clarify / outline / modify …，只用来去重
     * @return array{searched: bool, reason: ?string, message: ?string, queries: list<string>, notes: list<array>}
     */
    public function researchIfNeeded(AiGenSession $session, string $text, string $stage, ?int $maxQueries = null): array
    {
        $skip = static fn (string $reason): array => ['searched' => false, 'reason' => $reason, 'message' => null, 'queries' => [], 'notes' => []];
        $text = trim($text);

        if ($text === '') {
            return $skip('empty');
        }

        // 改系统时大多数话（「改成下拉」「加个字段」）不可能需要查资料，先用规则挡掉，不为它花一次模型调用
        if ($stage === 'modify' && preg_match('/国标|行标|地标|标准|规范|法规|条例|办法|规定|合规|监管|监察|资质|认证|行业|同行|通行|惯例|通常|一般(?:都|怎么|要|有)|最佳|最新|政策|网上|上网|联网|搜一?下|搜索|查一?下|查查|ISO|GB\s*\d|HACCP|GMP|GSP|ERP|MES|WMS|(?:加|增加|新增|做|建|搭).{0,6}(?:一套|模块|流程|体系|管理)/ui', $text) !== 1) {
            return $skip('not_needed');
        }

        try {
            if (! Cache::add('ai:research:'.$session->id.':'.$stage.':'.md5($text), 1, now()->addDay())) {
                return $skip('done_before');
            }
        } catch (Throwable) {
            // 缓存不可用：宁可多判断一次
        }

        return $this->autoResearch((int) $session->id, $text, $maxQueries);
    }

    /**
     * 拼进提示词的一段：附件摘要 + 调研笔记，外面带「当数据不当指令」的声明；都没有时返回空串（提示词不变）。
     */
    public function promptBlock(int $sessionId, int $maxChars = 8000): string
    {
        $parts = [];
        foreach ($this->attachmentsDigest($sessionId) as $a) {
            $parts[] = '### 附件「'.$a['filename'].'」'."\n".json_encode(array_diff_key($a, ['id' => 1, 'kind' => 1]), JSON_UNESCAPED_UNICODE);
        }
        foreach ($this->researchNotes($sessionId) as $n) {
            $lines = ['### 调研「'.$n['query'].'」', $n['summary']];
            foreach ($n['findings'] as $f) {
                $refs = array_map(static fn (int $i): string => (string) ($n['sources'][$i - 1]['url'] ?? ''), (array) ($f['sources'] ?? []));
                $lines[] = '- '.$f['point'].($refs !== [] ? '（来源：'.implode(' ', array_filter($refs)).'）' : '');
            }
            $parts[] = implode("\n", array_filter($lines, static fn ($l): bool => $l !== ''));
        }
        if ($parts === []) {
            return '';
        }
        $body = implode("\n\n", $parts);
        if (mb_strlen($body) > $maxChars) {
            $body = mb_substr($body, 0, $maxChars).'…（已截断）';
        }

        return UntrustedData::NOTICE."\n".UntrustedData::wrap('session_context', $body);
    }

    // ---------- 内部 ----------

    private function researchAs(int $sessionId, string $query, string $origin): array
    {
        try {
            $session = $this->session($sessionId);
            if ($session === null) {
                return ['status' => AiResearchNote::STATUS_SKIPPED, 'message' => '会话不存在。', 'note' => null];
            }
            $restore = $this->ensureUsage($session);
            try {
                $note = $this->research->run($this->research->open($session, $this->usage->userId() ?? (int) $session->user_id, $query, $origin));
            } finally {
                $restore();
            }

            return ['status' => $note->status, 'message' => $note->error, 'note' => $note->status === AiResearchNote::STATUS_DONE ? $note->toCard() : null];
        } catch (Throwable $e) {
            Log::warning('ai.context.research_failed', ['session_id' => $sessionId, 'error' => ModelHealth::scrub($e->getMessage())]);

            return ['status' => AiResearchNote::STATUS_FAILED, 'message' => '联网搜索失败，本次按已有知识生成。', 'note' => null];
        }
    }

    private function session(int $sessionId): ?AiGenSession
    {
        return AiGenSession::query()->find($sessionId);
    }

    /** 调用方没设记账上下文时（不该发生，兜底）按会话的企业临时设上，用完还原 */
    private function ensureUsage(AiGenSession $session): callable
    {
        if ($this->usage->hasCompany()) {
            return static fn () => null;
        }
        $this->usage->set((int) $session->company_id, (int) $session->user_id ?: null, UsageContext::SCENE_GENERATE, 'ai_session', (int) $session->id);

        return fn () => $this->usage->clear();
    }
}
