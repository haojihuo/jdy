<?php

namespace App\Pm\Research;

use App\Llm\ChatRequest;
use App\Models\HsPmSession;
use App\Models\HsResearchCard;
use App\Models\HsResearchReport;
use App\Models\HsSource;
use App\Pm\Emitter;
use App\Pm\Llm;
use Throwable;

/**
 * 《研究报告》（方案 §3.1b 第 7 条）：glm-5.3 写，kimi-k3 核引用；每条功能可追溯到来源 [S#]。
 * 低级来源（media / forum / unknown）的结论只进「未证实事项」，不进采纳清单。
 */
final class ReportWriter
{
    public function __construct(private readonly Llm $llm, private readonly Emitter $emit) {}

    /** 共用硬规则（三段都带） */
    private const RULES = <<<'TXT'
硬规则：
- 每一句结论必须带 [S#] 引用，S# 只能来自给定的来源表；不许编造条款号、功能、厂商。
- grade 为 media / forum / unknown 的来源只能作为「待确认」，不能当作第 1、2、4 节的依据。
- 没有资料支撑的不要写，宁可少；篇幅克制，每条一行，不要展开成段落。
- 只输出一个 JSON 对象，不要 Markdown 围栏。
TXT;

    /**
     * 分三段写（标准 / 竞品 / 行业要点 + 采纳 + 未证实）再拼成固定五节：
     * 一次写完整份在 90+ 来源时会撑爆输出（finish_reason=length → JSON 截断），分段每段只喂自己那组卡的材料与来源。
     */
    public function write(HsPmSession $s): HsResearchReport
    {
        $cards = HsResearchCard::query()->where('session_id', $s->id)->whereIn('status', ['done', 'unverified'])->orderBy('id')->get();
        [$material, $sourceIndex] = $this->material($cards);
        $this->emit->log($s, '开始撰写研究报告（分 3 段：标准解读 / 竞品矩阵 / 行业要点与采纳清单）');

        // ---- 第 1 节：标准解读（standard + regulation）
        $std = $this->pick($material, ['standard', 'regulation']);
        $p1 = $std === [] ? ['markdown' => "## 1. 标准解读\n\n（本次需求未涉及标准 / 法规）", 'standards' => []]
            : $this->part($s, 'report_write_standards', $std, $sourceIndex,
                '你是资深产品经理兼行业研究员。根据研究结论写一份《研究报告》的第 1 节「标准解读」。只输出 JSON：'
                .'{"markdown":"## 1. 标准解读\n...","standards":[{"term":"标准/法规名","clauses":[{"clause":"条款号/要点","requirement":"原文要求（≤40字）","feature":"映射的系统功能点（≤30字）","cites":["S3"]}]}]}'
                ."\nMarkdown 以「## 1. 标准解读」开头，每个标准 / 法规一个「### 」小标题，每条条款一行：「- 条款号 → 要求 → 系统功能点 [S#]」。"
                .'优先强制性 / 与系统功能直接相关的条款，每个标准最多 15 条；总字数 ≤ 3000。'."\n".self::RULES);
        $this->emit->log($s, '研究报告：第 1 节「标准解读」完成（'.array_sum(array_map(fn ($x): int => count((array) ($x['clauses'] ?? [])), (array) ($p1['standards'] ?? []))).' 条条款）');

        // ---- 第 2 节：竞品功能矩阵（competitor + industry）
        $comp = $this->pick($material, ['competitor', 'industry']);
        $p2 = $comp === [] ? ['markdown' => "## 2. 竞品功能矩阵\n\n（未检索到可引用的竞品资料）", 'competitors' => [], 'matrix' => ['features' => [], 'rows' => []]]
            : $this->part($s, 'report_write_competitors', $comp, $sourceIndex,
                '你是资深产品经理兼行业研究员。根据研究结论写一份《研究报告》的第 2 节「竞品功能矩阵」。只输出 JSON：'
                .'{"markdown":"## 2. 竞品功能矩阵\n...","competitors":[{"name":"厂商/产品","url":"该厂商资料页 URL（取自来源表）","features":[{"feature":"功能（≤20字）","how":"做法（≤40字）","cites":["S7"]}]}],"matrix":{"features":["功能A","功能B"],"rows":[{"name":"竞品1","cells":["有 [S7]","无"]}]}}'
                ."\nMarkdown 以「## 2. 竞品功能矩阵」开头：先一张表（行 = 功能，列 = 竞品，每格「有 [S#]」/「无」/「做法 [S#]」），表后每家一个「### 厂商」小节列功能做法。"
                .'资料里有几家写几家（目标 ≥3 家，但不许编造厂商）；功能行 ≤ 20 条；总字数 ≤ 2500。'."\n".self::RULES);
        $this->emit->log($s, '研究报告：第 2 节「竞品功能矩阵」完成（'.count((array) ($p2['competitors'] ?? [])).' 家）');

        // ---- 第 3~5 节：行业要点 / 建议采纳 / 未证实（concept + industry，并带上前两节要点供引用）
        $prac = $this->pick($material, ['concept', 'industry']);
        $digest = $this->digest($p1, $p2);
        $p3 = $this->part($s, 'report_write_practices', $prac, $sourceIndex,
            '你是资深产品经理兼行业研究员。根据研究结论写一份《研究报告》的第 3~5 节。只输出 JSON：'
            .'{"markdown":"## 3. 行业要点\n...\n\n## 4. 建议采纳清单\n...\n\n## 5. 未证实事项\n...","practices":[{"point":"要点（≤30字）","why":"为什么同行都做（≤40字）","cites":["S5"]}],"adopt":[{"id":"A-01","item":"建议采纳的功能/规则（≤40字）","reason":"依据（≤40字）","cites":["S3"]}],"unverified":[{"item":"事项","note":"为什么未证实"}]}'
            ."\n第 3 节「行业要点」：客户没说但同行都做的，每条一行带 [S#]，≤ 12 条。第 4 节「建议采纳清单」：编号 A-01…，综合标准条款、竞品功能、行业要点，每条带 [S#]，≤ 25 条。第 5 节「未证实事项」：只有低级来源或互证不足的结论。总字数 ≤ 3000。"
            ."\n".self::RULES, $digest);
        $this->emit->log($s, '研究报告：第 3~5 节完成（采纳 '.count((array) ($p3['adopt'] ?? [])).' 条）');

        $markdown = trim((string) ($p1['markdown'] ?? ''))."\n\n".trim((string) ($p2['markdown'] ?? ''))."\n\n".trim((string) ($p3['markdown'] ?? ''));
        $data = [
            'standards' => array_values((array) ($p1['standards'] ?? [])),
            'competitors' => array_values((array) ($p2['competitors'] ?? [])),
            'matrix' => (array) ($p2['matrix'] ?? ['features' => [], 'rows' => []]),
            'practices' => array_values((array) ($p3['practices'] ?? [])),
            'adopt' => array_values((array) ($p3['adopt'] ?? [])),
            'unverified' => array_values((array) ($p3['unverified'] ?? [])),
        ];
        if (trim($markdown) === '') {
            $markdown = "## 研究报告\n\n（模型未产出正文；研究卡结论见工作台「研究」页）";
        }

        // 程序核：引用必须存在；低级来源不能出现在 1/2/4 节
        $review = $this->staticCheck($markdown, $sourceIndex);
        $data['sources'] = array_values(array_map(fn (array $src): array => ['ref' => $src['ref'], 'url' => $src['url'], 'title' => $src['title'], 'grade' => $src['grade']], $sourceIndex));
        $data = $this->fillFromCards($data, $cards, $sourceIndex, $markdown);
        $data['competitors'] = $this->withUrls((array) $data['competitors'], $sourceIndex);
        $data['card_ids'] = $cards->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();   // 报告覆盖了哪些研究卡（判断是否过期）

        // 先落库再做模型核：三段正文已经花了十几分钟，不能因为核对那一步超时 / 失败把整份报告丢掉
        $version = (int) HsResearchReport::query()->where('session_id', $s->id)->max('version') + 1;
        $report = HsResearchReport::query()->create(['session_id' => $s->id, 'version' => $version, 'markdown' => $markdown, 'data' => $data, 'review' => $review]);
        $this->emit->emit($s, 'report', ['id' => $report->id, 'version' => $version, 'adopt' => count((array) ($data['adopt'] ?? [])), 'competitors' => count((array) ($data['competitors'] ?? [])), 'standards' => count((array) ($data['standards'] ?? []))]);
        $this->emit->card($s, 'research', "研究报告 v{$version}", ['report_id' => $report->id, 'standards' => count((array) ($data['standards'] ?? [])), 'competitors' => count((array) ($data['competitors'] ?? [])), 'adopt' => count((array) ($data['adopt'] ?? []))]);

        // 模型核（另一家）：抽样核对句子是否被引用来源支撑；结果回写到同一版
        $this->emit->log($s, '研究报告已保存，开始另一家模型核对引用');
        try {
            $review['model'] = $this->modelReview($s, $markdown, $material, $sourceIndex);
        } catch (Throwable $e) {
            $review['model'] = ['error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $flagged = array_merge((array) ($review['missing_citations'] ?? []), (array) (($review['model']['unsupported'] ?? [])));
        if ($flagged !== []) {
            $markdown .= "\n\n> 引用核对：以下 ".count($flagged)." 处结论的引用未能核实，已标为未证实，请谨慎采纳。\n".implode("\n", array_map(fn ($x): string => '> - '.(is_array($x) ? ($x['sentence'] ?? json_encode($x, JSON_UNESCAPED_UNICODE)) : (string) $x), array_slice($flagged, 0, 20)));
            $report->markdown = $markdown;
        }
        $report->review = $review;
        $report->save();
        $this->emit->log($s, '引用核对完成：'.count($flagged).' 处未能核实'.(isset($review['model']['error']) ? '（模型核失败，只有程序核）' : ''));

        return $report;
    }

    /**
     * 报告是否过期：有已出结论的研究卡没被最新一版报告覆盖（例如补研了竞品、或旧版报告没记录 card_ids）。
     * 过期就该重写一版，而不是只回填结构化字段。
     */
    public function isStale(HsPmSession $s): bool
    {
        $r = HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        if ($r === null) {
            return true;
        }
        $covered = array_map('intval', (array) (((array) ($r->data ?? []))['card_ids'] ?? []));
        $ids = HsResearchCard::query()->where('session_id', $s->id)->whereIn('status', ['done', 'unverified'])->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return false;
        }

        return array_diff($ids, $covered) !== [];
    }

    /**
     * 每家竞品带一个可点的 URL：模型没给就取它第一条功能引用的来源 URL（验收：竞品矩阵每条带 URL）。
     *
     * @param  list<array<string, mixed>>  $competitors
     * @param  array<int, array{ref:string,url:string,title:?string,grade:string,content:?string}>  $index
     * @return list<array<string, mixed>>
     */
    public function withUrls(array $competitors, array $index): array
    {
        $byRef = [];
        foreach ($index as $src) {
            $byRef[$src['ref']] = $src['url'];
        }
        foreach ($competitors as &$comp) {
            if (! empty($comp['url'])) {
                continue;
            }
            foreach ((array) ($comp['features'] ?? []) as $f) {
                foreach ((array) ($f['cites'] ?? []) as $ref) {
                    if (isset($byRef[$ref])) {
                        $comp['url'] = $byRef[$ref];
                        continue 3;
                    }
                }
            }
            $comp['url'] = $comp['url'] ?? null;
        }
        unset($comp);

        return array_values($competitors);
    }

    /**
     * 已有报告但 standards / competitors 都空：用研究卡结论回填（不重跑模型）。
     * 模型分段写 JSON 失败时会出现这种「有 Markdown、结构化字段空」的薄报告。
     */
    public function enrichThin(HsPmSession $s): bool
    {
        $r = HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        if ($r === null) {
            return false;
        }
        $data = (array) ($r->data ?? []);
        if (count((array) ($data['standards'] ?? [])) > 0 || count((array) ($data['competitors'] ?? [])) > 0) {
            return false;
        }
        $cards = HsResearchCard::query()->where('session_id', $s->id)->whereIn('status', ['done', 'unverified'])->orderBy('id')->get();
        if ($cards->isEmpty()) {
            return false;
        }
        [, $sourceIndex] = $this->material($cards);
        $filled = $this->fillFromCards($data, $cards, $sourceIndex, (string) $r->markdown);
        if ($filled === $data) {
            return false;
        }
        $r->data = $filled;
        if (mb_strlen(trim((string) $r->markdown)) < 80) {
            $r->markdown = $this->markdownFromData($filled);
        }
        $r->save();
        $this->emit->emit($s, 'report', ['id' => $r->id, 'version' => $r->version, 'adopt' => count((array) ($filled['adopt'] ?? [])), 'competitors' => count((array) ($filled['competitors'] ?? [])), 'standards' => count((array) ($filled['standards'] ?? [])), 'enriched' => true]);

        return true;
    }

    /**
     * 模型没给出结构化字段时，从研究卡 findings 回填（条款 → 功能点、竞品功能、来源 URL）。
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array{ref:string,url:string,title:?string,grade:string,content:?string}>  $index
     * @return array<string, mixed>
     */
    public function fillFromCards(array $data, $cards, array $index, string $markdown = ''): array
    {
        $cites = function (array $f) use ($index): array {
            $out = [];
            foreach ((array) ($f['source_ids'] ?? []) as $sid) {
                if (isset($index[(int) $sid]['ref'])) {
                    $out[] = $index[(int) $sid]['ref'];
                }
            }

            return array_values(array_unique($out));
        };
        if (count((array) ($data['standards'] ?? [])) === 0) {
            $standards = [];
            foreach ($cards as $c) {
                if (! in_array($c->kind, ['standard', 'regulation'], true)) {
                    continue;
                }
                $clauses = [];
                foreach ((array) $c->findings as $f) {
                    $claim = trim((string) ($f['claim'] ?? ''));
                    if ($claim === '') {
                        continue;
                    }
                    $parts = preg_split('/\s*(→|->|=>)\s*/u', $claim, 2) ?: [$claim];
                    $clauses[] = [
                        'clause' => mb_substr(trim((string) $parts[0]), 0, 80),
                        'requirement' => mb_substr(trim((string) $parts[0]), 0, 40),
                        'feature' => mb_substr(trim((string) ($parts[1] ?? $claim)), 0, 40),
                        'cites' => $cites($f),
                    ];
                }
                if ($clauses !== []) {
                    $standards[] = ['term' => $c->term, 'clauses' => $clauses];
                }
            }
            $data['standards'] = $standards;
        }
        if (count((array) ($data['competitors'] ?? [])) === 0) {
            $competitors = [];
            foreach ($cards as $c) {
                if ($c->kind !== 'competitor') {
                    continue;
                }
                $features = [];
                foreach ((array) $c->findings as $f) {
                    $claim = trim((string) ($f['claim'] ?? ''));
                    if ($claim === '') {
                        continue;
                    }
                    $features[] = ['feature' => mb_substr($claim, 0, 24), 'how' => mb_substr($claim, 0, 40), 'cites' => $cites($f)];
                }
                if ($features !== []) {
                    $competitors[] = ['name' => $c->term, 'features' => $features];
                }
            }
            $data['competitors'] = $competitors;
        }
        if (empty($data['matrix']['features']) && $data['competitors'] !== []) {
            $feat = [];
            $rows = [];
            foreach ($data['competitors'] as $comp) {
                foreach ((array) ($comp['features'] ?? []) as $f) {
                    $name = (string) ($f['feature'] ?? '');
                    if ($name !== '' && ! in_array($name, $feat, true)) {
                        $feat[] = $name;
                    }
                }
            }
            $feat = array_slice($feat, 0, 20);
            foreach ($data['competitors'] as $comp) {
                $have = array_map(fn (array $f): string => (string) ($f['feature'] ?? ''), (array) ($comp['features'] ?? []));
                $rows[] = ['name' => $comp['name'], 'cells' => array_map(fn (string $n): string => in_array($n, $have, true) ? '有' : '—', $feat)];
            }
            $data['matrix'] = ['features' => $feat, 'rows' => $rows];
        }
        if (empty($data['sources'])) {
            $data['sources'] = array_values(array_map(fn (array $src): array => ['ref' => $src['ref'], 'url' => $src['url'], 'title' => $src['title'], 'grade' => $src['grade']], $index));
        }
        if (count((array) ($data['adopt'] ?? [])) === 0 && $data['standards'] !== []) {
            $adopt = [];
            $n = 0;
            foreach ($data['standards'] as $std) {
                foreach (array_slice((array) ($std['clauses'] ?? []), 0, 8) as $cl) {
                    $n++;
                    $adopt[] = ['id' => sprintf('A-%02d', $n), 'item' => (string) ($cl['feature'] ?? $cl['clause']), 'reason' => ($std['term'] ?? '').' '.$cl['clause'], 'cites' => $cl['cites'] ?? []];
                }
            }
            $data['adopt'] = array_slice($adopt, 0, 25);
        }
        unset($markdown);

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private function markdownFromData(array $data): string
    {
        $md = ["## 1. 标准解读", ''];
        foreach ((array) ($data['standards'] ?? []) as $std) {
            $md[] = '### '.($std['term'] ?? '');
            foreach ((array) ($std['clauses'] ?? []) as $c) {
                $md[] = '- '.($c['clause'] ?? '').' → '.($c['feature'] ?? '').' '.implode(' ', array_map(fn ($r): string => "[{$r}]", (array) ($c['cites'] ?? [])));
            }
            $md[] = '';
        }
        $md[] = '## 2. 竞品功能矩阵';
        $md[] = '';
        foreach ((array) ($data['competitors'] ?? []) as $comp) {
            $md[] = '### '.($comp['name'] ?? '');
            foreach ((array) ($comp['features'] ?? []) as $f) {
                $md[] = '- '.($f['feature'] ?? '').'：'.($f['how'] ?? '').' '.implode(' ', array_map(fn ($r): string => "[{$r}]", (array) ($f['cites'] ?? [])));
            }
            $md[] = '';
        }

        return trim(implode("\n", $md));
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<int, array{ref:string,url:string,title:?string,grade:string,content:?string}>} */
    private function material($cards): array
    {
        $sourceIds = [];
        foreach ($cards as $c) {
            foreach ((array) $c->findings as $f) {
                foreach ((array) $f['source_ids'] as $sid) {
                    $sourceIds[(int) $sid] = true;
                }
            }
        }
        $index = [];
        $n = 0;
        if ($sourceIds !== []) {
            foreach (HsSource::query()->whereIn('id', array_keys($sourceIds))->orderBy('id')->get() as $src) {
                $n++;
                $index[$src->id] = ['ref' => 'S'.$n, 'url' => $src->url, 'title' => $src->title, 'grade' => $src->grade, 'content' => $src->content];
            }
        }
        $material = [];
        foreach ($cards as $c) {
            $claims = [];
            foreach ((array) $c->findings as $f) {
                $claims[] = [
                    'id' => $f['id'], 'claim' => $f['claim'], 'verified' => (bool) ($f['verified'] ?? false), 'grade' => $f['grade'] ?? 'unknown',
                    'cites' => array_values(array_filter(array_map(fn (int $sid): ?string => $index[$sid]['ref'] ?? null, $f['source_ids']))),
                    'quotes' => array_map(fn (array $q): string => mb_substr((string) $q['quote'], 0, 160), array_slice((array) ($f['quotes'] ?? []), 0, 2)),
                ];
            }
            $material[] = ['term' => $c->term, 'kind' => $c->kind, 'status' => $c->status, 'summary' => $c->summary, 'claims' => $claims];
        }

        return [$material, $index];
    }

    /** 按卡类型挑材料 @param list<array<string, mixed>> $material @return list<array<string, mixed>> */
    private function pick(array $material, array $kinds): array
    {
        return array_values(array_filter($material, fn (array $m): bool => in_array($m['kind'], $kinds, true)));
    }

    /**
     * 写一段：材料压缩（每卡 ≤ 40 条结论、每条 1 句 ≤ 120 字引用）、来源表只列这段用到的 S#。
     *
     * @param  list<array<string, mixed>>  $material
     * @param  array<int, array{ref:string,url:string,title:?string,grade:string,content:?string}>  $index
     * @return array<string, mixed>
     */
    private function part(HsPmSession $s, string $step, array $material, array $index, string $system, string $extra = ''): array
    {
        $used = [];
        $compact = [];
        foreach ($material as $card) {
            $claims = [];
            foreach (array_slice($card['claims'], 0, 40) as $cl) {
                foreach ($cl['cites'] as $ref) {
                    $used[$ref] = true;
                }
                $claims[] = ['claim' => $cl['claim'], 'verified' => $cl['verified'], 'grade' => $cl['grade'], 'cites' => $cl['cites'], 'quote' => mb_substr((string) ($cl['quotes'][0] ?? ''), 0, 120)];
            }
            $compact[] = ['term' => $card['term'], 'kind' => $card['kind'], 'status' => $card['status'], 'summary' => mb_substr((string) ($card['summary'] ?? ''), 0, 300), 'claims' => $claims];
        }
        if ($extra !== '') {
            preg_match_all('/\[(S\d+)\]/', $extra, $mm);
            foreach ($mm[1] as $ref) {
                $used[$ref] = true;
            }
        }
        $subset = array_filter($index, fn (array $src): bool => isset($used[$src['ref']]));
        $user = "系统需求：{$s->brief}\n\n来源表（S# → 等级 / 标题 / URL）：\n".$this->sourceTable($subset)
            .($extra !== '' ? "\n\n已写好的前两节要点（可直接引用其 S#）：\n{$extra}" : '')
            ."\n\n研究结论（含原文引用）：\n".json_encode($compact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // 正文预算 20000（glm-5.3 effort=max 再加 16384 思考余量）：实测 12000 时三段首发全部 finish=length，各多花一次「精简重写」
        return $this->llm->json($s, 'research_conclude', ChatRequest::prompt($user, $system)->with(['maxTokens' => 20000]), 'primary', $step);
    }

    /** 前两节的要点摘要（给第 3~5 节引用，不带原文） */
    private function digest(array $p1, array $p2): string
    {
        $lines = [];
        foreach ((array) ($p1['standards'] ?? []) as $std) {
            foreach (array_slice((array) ($std['clauses'] ?? []), 0, 12) as $c) {
                $lines[] = '- ['.($std['term'] ?? '').'] '.($c['clause'] ?? '').' → '.($c['feature'] ?? '').' '.implode(' ', array_map(fn ($r): string => "[{$r}]", (array) ($c['cites'] ?? [])));
            }
        }
        foreach ((array) ($p2['competitors'] ?? []) as $comp) {
            foreach (array_slice((array) ($comp['features'] ?? []), 0, 10) as $f) {
                $lines[] = '- ['.($comp['name'] ?? '').'] '.($f['feature'] ?? '').'：'.($f['how'] ?? '').' '.implode(' ', array_map(fn ($r): string => "[{$r}]", (array) ($f['cites'] ?? [])));
            }
        }

        return implode("\n", array_slice($lines, 0, 80));
    }

    private function sourceTable(array $index): string
    {
        $lines = [];
        foreach ($index as $src) {
            $lines[] = "{$src['ref']} [{$src['grade']}] ".mb_substr((string) ($src['title'] ?? ''), 0, 60).' '.$src['url'];
        }

        return $lines === [] ? '（无）' : implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private function staticCheck(string $markdown, array $index): array
    {
        $refs = [];
        foreach ($index as $src) {
            $refs[$src['ref']] = $src['grade'];
        }
        $unknownRefs = [];
        $lowInHighSections = [];
        $missing = [];
        $section = 0;
        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            if (preg_match('/^##\s*(\d)\./u', $line, $m)) {
                $section = (int) $m[1];

                continue;
            }
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '#') || str_starts_with($t, '|--') || str_starts_with($t, '| ---') || str_starts_with($t, '>')) {
                continue;
            }
            preg_match_all('/\[(S\d+)\]/', $t, $mm);
            $cites = $mm[1];
            foreach ($cites as $ref) {
                if (! isset($refs[$ref])) {
                    $unknownRefs[] = $ref;
                } elseif (in_array($section, [1, 2, 4], true) && ! SourceGrader::citable($refs[$ref])) {
                    $lowInHighSections[] = ['sentence' => mb_substr($t, 0, 120), 'ref' => $ref];
                }
            }
            // 第 1 / 2 / 4 节里的结论行必须有引用（表头与说明行除外）
            if (in_array($section, [1, 2, 4], true) && $cites === [] && (str_starts_with($t, '-') || str_starts_with($t, '|') || preg_match('/^\d+\./', $t)) && mb_strlen($t) > 12 && ! preg_match('/^\|\s*功能/u', $t)) {
                $missing[] = mb_substr($t, 0, 120);
            }
        }

        return ['unknown_refs' => array_values(array_unique($unknownRefs)), 'low_grade_in_core' => $lowInHighSections, 'missing_citations' => array_slice($missing, 0, 30), 'sources' => count($index)];
    }

    /** 另一家模型抽样核对：引用来源的原文是否真的支持该句。 @return array<string, mixed> */
    private function modelReview(HsPmSession $s, string $markdown, array $material, array $index): array
    {
        // 把每个 S# 对应的「原文引用」汇总给 reviewer（不传全文，省 token 也防注入）
        $quotesByRef = [];
        foreach ($material as $card) {
            foreach ($card['claims'] as $cl) {
                foreach ($cl['cites'] as $ref) {
                    foreach ($cl['quotes'] as $q) {
                        $quotesByRef[$ref][] = $q;
                    }
                }
            }
        }
        $lines = [];
        foreach ($quotesByRef as $ref => $qs) {
            $lines[] = "{$ref}: ".implode(' ／ ', array_slice(array_unique($qs), 0, 6));
        }
        $system = '你是事实核查员。给你一份带 [S#] 引用的报告和每个 S# 来源的原文片段。逐条检查第 1、2、4 节里带引用的句子：原文片段是否支持该句？只输出 JSON：{"checked":N,"unsupported":[{"sentence":"原句（≤100字）","refs":["S3"],"reason":"为什么不支持"}]}。只报确实不被支持或与原文矛盾的，不确定的不报。';
        $user = "来源原文片段：\n".implode("\n", $lines)."\n\n报告：\n".mb_substr($markdown, 0, 30000);
        // effort=high：核对是列举题不是推理题，kimi-k3 在 max 档会把 4000+16384 的额度全花在思考上（实测 finish=length，8 分钟）
        $j = $this->llm->json($s, 'research_conclude', ChatRequest::prompt($user, $system)->with(['maxTokens' => 6000, 'effort' => 'high']), 'reviewer', 'report_review');

        return ['checked' => (int) ($j['checked'] ?? 0), 'unsupported' => array_slice((array) ($j['unsupported'] ?? []), 0, 30)];
    }
}
