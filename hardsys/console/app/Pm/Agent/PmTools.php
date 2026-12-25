<?php

namespace App\Pm\Agent;

use App\Models\HsPmSession;
use App\Models\HsResearchCard;
use App\Models\HsSearchLog;
use App\Models\HsUpload;
use App\Platform\PlatformProbe;
use App\Pm\Emitter;
use App\Pm\Requirements\RequirementsStore;
use App\Pm\Research\ContentCleaner;
use App\Pm\Research\QueryScrubber;
use App\Pm\Research\ResearchEngine;
use App\Pm\Research\SourceGrader;
use App\Pm\Research\SourceStore;
use App\Pm\Research\TermExtractor;
use App\Research\Search\SearchHub;
use Throwable;

/**
 * PM agent 的工具箱（方案 §3.1b「工具化给模型」）。
 * schemas() 给模型；call() 执行并返回给模型看的字符串。ask_user / finish 由 PmAgent 自己处理（会终止本步）。
 */
final class PmTools
{
    public const TERMINAL = ['ask_user', 'finish'];

    public function __construct(
        private readonly SearchHub $hub,
        private readonly SourceStore $sources,
        private readonly ResearchEngine $research,
        private readonly RequirementsStore $requirements,
        private readonly PlatformProbe $platform,
        private readonly TermExtractor $terms,
        private readonly Emitter $emit,
    ) {}

    /** @return list<array<string, mixed>> */
    public static function schemas(): array
    {
        // properties 为空时必须编码成 {} 而不是 []：智谱对 JSON Schema 校验严格，[] 直接 1210（qwen / kimi 不挑）
        $f = fn (string $name, string $desc, array $props, array $required = []): array => [
            'type' => 'function',
            'function' => ['name' => $name, 'description' => $desc, 'parameters' => ['type' => 'object', 'properties' => $props === [] ? new \stdClass : $props, 'required' => $required]],
        ];

        return [
            $f('search', '联网搜索（多路并发取并集）。只放公开术语，不要放公司名 / 人名 / 业务数据。', ['query' => ['type' => 'string']], ['query']),
            $f('fetch', '抓取一个网页正文（已清洗、截断）。', ['url' => ['type' => 'string']], ['url']),
            $f('read_pdf', '读用户上传的材料（docx / pdf / 图片已转文字）。', ['upload_id' => ['type' => 'integer']], ['upload_id']),
            $f('lookup_standard', '对一个标准号 / 法规做一张完整研究卡（权威来源优先，抽强制条款并映射功能点）。耗时较长，只对用户提到或研究中发现的关键标准用。', ['no' => ['type' => 'string', 'description' => '如 GB/T 33000-2016 或《安全生产法》']], ['no']),
            $f('compare_products', '对若干竞品各建一张研究卡，产出功能对照素材。', ['names' => ['type' => 'array', 'items' => ['type' => 'string']]], ['names']),
            $f('read_platform_org', '读企业真实组织：部门树与人数、管理员等级分布。只在对话上下文里用，不要拿去搜索。', []),
            $f('read_platform_forms', '读企业里已有的 CUBE 低代码系统与栏目结构（不含数据），判断哪些主数据可以直接复用。', ['system_app_id' => ['type' => 'integer', 'description' => '不填列出所有系统；填了返回该系统的栏目树']]),
            $f('update_requirements', '更新结构化需求清单与检查表置信度。items 里每条带 text / confidence(0~1) / source(user|research|ai|default)；checklist 更新 key 的 confidence 与 answer。返回新的完整度。', [
                'patch' => ['type' => 'object', 'properties' => [
                    'items' => ['type' => 'object', 'properties' => [
                        'roles' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'entities' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'flows' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'pages' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'integrations' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'nfr' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'open_questions' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ]],
                    'remove_item_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'checklist' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'confidence' => ['type' => 'number'], 'answer' => ['type' => 'string'], 'source' => ['type' => 'string']], 'required' => ['key']]],
                    'add_checklist' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'label' => ['type' => 'string'], 'category' => ['type' => 'string'], 'weight' => ['type' => 'integer'], 'ask' => ['type' => 'string'], 'ref' => ['type' => 'string']], 'required' => ['key', 'label']]],
                ]],
            ], ['patch']),
            $f('ask_user', '向用户提问（本步到此结束，等用户回答）。每个问题必须挂一个检查项 key 并说明为什么问（依据：标准条款 / 竞品做法 / 检查表项）；选择题优先并给推荐项与理由；一次 1~5 个问题，先问权重高、置信低的。', [
                'questions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'checklist_key' => ['type' => 'string'],
                    'question' => ['type' => 'string'],
                    'why' => ['type' => 'string', 'description' => '为什么问，引用依据（如「GB/T 33000-2016 5.5.x 要求隐患分级」「用友 / 金蝶都按部门统计」）'],
                    'options' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string'], 'label' => ['type' => 'string'], 'note' => ['type' => 'string']], 'required' => ['value', 'label']]],
                    'recommended' => ['type' => 'string', 'description' => '推荐选项的 value；开放题填推荐答案'],
                    'recommend_reason' => ['type' => 'string'],
                ], 'required' => ['checklist_key', 'question', 'why']]],
            ], ['questions']),
            $f('finish', '需求挖掘完成（完整度 ≥ 95% 才会被接受），进入计划书。', ['summary' => ['type' => 'string']], ['summary']),
        ];
    }

    /** 执行非终止工具，返回给模型的文本。 */
    public function call(HsPmSession $s, string $name, array $args, QueryScrubber $scrubber): string
    {
        try {
            return match ($name) {
                'search' => $this->search($s, (string) ($args['query'] ?? ''), $scrubber),
                'fetch' => $this->fetch($s, (string) ($args['url'] ?? '')),
                'read_pdf' => $this->readUpload($s, (int) ($args['upload_id'] ?? 0)),
                'lookup_standard' => $this->lookupStandard($s, (string) ($args['no'] ?? ''), $scrubber),
                'compare_products' => $this->compareProducts($s, (array) ($args['names'] ?? []), $scrubber),
                'read_platform_org' => $this->platformOrg($s),
                'read_platform_forms' => $this->platformForms($s, isset($args['system_app_id']) ? (int) $args['system_app_id'] : null),
                'update_requirements' => $this->updateRequirements($s, (array) ($args['patch'] ?? [])),
                default => json_encode(['error' => "未知工具 {$name}"], JSON_UNESCAPED_UNICODE),
            };
        } catch (Throwable $e) {
            return json_encode(['error' => mb_substr($e->getMessage(), 0, 300)], JSON_UNESCAPED_UNICODE);
        }
    }

    private function search(HsPmSession $s, string $query, QueryScrubber $scrubber): string
    {
        $sc = $scrubber->scrub($query);
        if ($sc['query'] === '') {
            return json_encode(['error' => '搜索词被整体剔除（含客户数据）'], JSON_UNESCAPED_UNICODE);
        }
        $r = $this->hub->search($sc['query'], 8);
        HsSearchLog::query()->create(['session_id' => $s->id, 'query' => mb_substr($sc['query'], 0, 300), 'per_provider' => $r['per_provider'], 'results' => count($r['results']), 'scrubbed' => $sc['scrubbed']]);
        $s->bumpStats(['searches' => 1]);
        $this->emit->log($s, "PM 检索：{$sc['query']}".($sc['scrubbed'] ? '（已剔除客户数据）' : ''));
        $this->emit->stats($s);
        $out = [];
        foreach (array_slice($r['results'], 0, 8) as $it) {
            $this->sources->register((string) $it['url'], (string) ($it['title'] ?? ''));
            $out[] = ['title' => mb_substr((string) $it['title'], 0, 100), 'url' => $it['url'], 'grade' => SourceGrader::grade((string) $it['url']), 'snippet' => mb_substr((string) $it['snippet'], 0, 200), 'sources' => $it['sources']];
        }

        return json_encode(['query' => $sc['query'], 'results' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function fetch(HsPmSession $s, string $url): string
    {
        if (! $this->sources->allowed($url)) {
            return json_encode(['error' => '该 URL 被抓取策略拒绝'], JSON_UNESCAPED_UNICODE);
        }
        $src = $this->sources->fetch($url);
        if ($src->content === null || $src->content === '') {
            return json_encode(['error' => '抓取失败：'.($src->fetch_error ?? '无正文')], JSON_UNESCAPED_UNICODE);
        }
        $s->bumpStats(['reads' => 1]);
        $this->emit->log($s, "PM 阅读：{$src->host} ".mb_substr((string) $src->title, 0, 40));

        return json_encode(['url' => $src->url, 'title' => $src->title, 'grade' => $src->grade, 'content' => ContentCleaner::wrap(mb_substr((string) $src->content, 0, 12000), $src->url, (string) $src->title)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function readUpload(HsPmSession $s, int $id): string
    {
        $u = HsUpload::query()->where('system_id', $s->system_id)->whereKey($id)->first();
        if ($u === null) {
            return json_encode(['error' => '没有这个上传材料'], JSON_UNESCAPED_UNICODE);
        }

        return json_encode(['filename' => $u->filename, 'kind' => $u->kind, 'text' => mb_substr((string) $u->text, 0, 30000)], JSON_UNESCAPED_UNICODE);
    }

    private function lookupStandard(HsPmSession $s, string $no, QueryScrubber $scrubber): string
    {
        $no = trim($no);
        if ($no === '') {
            return json_encode(['error' => '标准号为空'], JSON_UNESCAPED_UNICODE);
        }
        $std = $this->terms->standardNumbers($no);
        $term = $std[0] ?? (preg_replace('/^[《》]+|[《》]+\z/u', '', $no) ?? $no);
        $kind = $std !== [] ? 'standard' : 'regulation';
        $card = HsResearchCard::query()->where('session_id', $s->id)->where('term', $term)->first();
        if ($card === null) {
            $this->research->createCards($s, [['term' => $term, 'kind' => $kind, 'why' => 'PM 主动查询']]);
            $card = HsResearchCard::query()->where('session_id', $s->id)->where('term', $term)->firstOrFail();
        }
        if (in_array($card->status, ['pending', 'researching'], true)) {
            $this->research->runCard($s, $card, $scrubber);
            $card->refresh();
        }

        return $this->cardResult($card);
    }

    private function compareProducts(HsPmSession $s, array $names, QueryScrubber $scrubber): string
    {
        $names = array_values(array_filter(array_map(fn ($n) => is_string($n) ? trim($n) : '', $names), fn (string $n): bool => $n !== ''));
        if ($names === []) {
            return json_encode(['error' => '没有竞品名'], JSON_UNESCAPED_UNICODE);
        }
        $this->research->createCards($s, array_map(fn (string $n): array => ['term' => $n, 'kind' => 'competitor', 'why' => 'PM 要求对比'], array_slice($names, 0, 6)));
        $out = [];
        foreach (array_slice($names, 0, 6) as $n) {
            $card = HsResearchCard::query()->where('session_id', $s->id)->where('term', $n)->first();
            if ($card === null) {
                continue;
            }
            if (in_array($card->status, ['pending', 'researching'], true)) {
                $this->research->runCard($s, $card, $scrubber);
                $card->refresh();
            }
            $out[] = json_decode($this->cardResult($card), true);
        }

        return json_encode(['products' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function cardResult(HsResearchCard $card): string
    {
        $claims = array_map(fn (array $f): array => ['id' => $f['id'], 'claim' => $f['claim'], 'verified' => (bool) ($f['verified'] ?? false), 'grade' => $f['grade'] ?? null], array_slice((array) $card->findings, 0, 40));

        return json_encode(['term' => $card->term, 'kind' => $card->kind, 'status' => $card->status, 'summary' => $card->summary, 'claims' => $claims, 'unanswered' => array_values(array_map(fn (array $q): string => $q['q'], array_filter((array) $card->questions, fn (array $q): bool => ! ($q['answered'] ?? false))))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function platformOrg(HsPmSession $s): string
    {
        $actor = (int) (($s->context ?? [])['actor_user_id'] ?? 0);
        $tree = $this->platform->deptTree($s->company_id, $actor);
        $members = $this->platform->searchMembers($s->company_id, $actor, null, null, 100);
        $levels = ['super_admin' => 0, 'admin' => 0, 'employee' => 0];
        foreach ($members as $m) {
            $levels[$m['level']] = ($levels[$m['level']] ?? 0) + 1;
        }
        $flat = [];
        $walk = function (array $nodes, int $depth) use (&$walk, &$flat): void {
            foreach ($nodes as $n) {
                $flat[] = str_repeat('  ', $depth).(string) ($n['name'] ?? '');
                if (! empty($n['children'])) {
                    $walk((array) $n['children'], $depth + 1);
                }
            }
        };
        $walk($tree, 0);

        return json_encode(['dept_tree' => array_slice($flat, 0, 80), 'dept_count' => count($flat), 'member_count_sampled' => count($members), 'levels' => $levels, 'note' => '以上是客户真实组织，只用于对话与设计，不要放进搜索词'], JSON_UNESCAPED_UNICODE);
    }

    private function platformForms(HsPmSession $s, ?int $appId): string
    {
        $actor = (int) (($s->context ?? [])['actor_user_id'] ?? 0);
        if ($appId === null) {
            return json_encode(['system_apps' => $this->platform->systemApps($s->company_id, $actor)], JSON_UNESCAPED_UNICODE);
        }

        return json_encode(['system_app_id' => $appId, 'columns' => $this->platform->columnsTree($s->company_id, $actor, $appId)], JSON_UNESCAPED_UNICODE);
    }

    private function updateRequirements(HsPmSession $s, array $patch): string
    {
        $before = $this->requirements->current($s)->completeness;
        $r = $this->requirements->apply($s, $patch, 'ai');
        $c = $this->requirements->completeness($r);
        if (abs((float) $r->completeness - (float) $before) >= 1) {
            $this->emit->card($s, 'stage', sprintf('需求完整度 %.0f%% → %.0f%%', $before, $r->completeness), ['from' => (float) $before, 'to' => (float) $r->completeness, 'by_category' => $c['by_category']]);
        }
        $this->emit->emit($s, 'requirements', ['version' => $r->version, 'completeness' => (float) $r->completeness, 'by_category' => $c['by_category'], 'open' => $c['open']]);
        $this->emit->stats($s);

        return json_encode(['completeness' => (float) $r->completeness, 'target' => RequirementsStore::TARGET, 'open_questions' => $c['open'], 'gaps' => array_map(fn (array $g): array => ['key' => $g['key'], 'label' => $g['label'], 'weight' => $g['weight'], 'confidence' => $g['confidence']], array_slice($this->requirements->gaps($r), 0, 10))], JSON_UNESCAPED_UNICODE);
    }
}
