<?php

namespace App\Insight\Report;

use App\Acl\CompanyProbe;
use App\Insight\Agent\InsightAgent;
use App\Insight\InsightService;
use App\Insight\Tools\ToolContext;
use App\Models\AiReport;

/**
 * 把一条「报告提示词」交给问数 Agent 跑成一份结构化报告。
 *
 * 与对话的区别：没有人在旁边看，所以推理强度拉到最高、工具次数上限一样；
 * 最终输出要求模型给 JSON（标题 / 摘要 / 章节 / 结论 / 建议），解析失败时退化为
 * 一个「正文」章节装 Markdown，保证 Word 一定能出。
 */
class ReportComposer
{
    public function __construct(
        private readonly InsightService $insight,
        private readonly InsightAgent $agent,
        private readonly DocxRenderer $docx,
        private readonly CompanyProbe $companies,
    ) {}

    public function compose(AiReport $report): AiReport
    {
        $report->update(['status' => AiReport::STATUS_RUNNING, 'started_at' => now(), 'error' => null]);

        try {
            $companyId = (int) $report->company_id;
            $systemAppId = (int) $report->system_app_id;
            $managed = $this->insight->managedSession($companyId, $systemAppId);
            $systemName = $managed !== null ? $this->insight->systemName($managed) : '业务系统';
            $cards = $this->insight->cardsFor($companyId, $systemAppId);

            if ($cards->isEmpty()) {
                throw new \RuntimeException('这套系统还没有可查询的表单，无法生成报告。');
            }

            $ctx = ToolContext::make($companyId, (int) $report->user_id, $systemAppId, $systemName, $cards);

            $result = $this->agent->run(
                $this->question($report),
                $ctx,
                [],
                static fn () => null,
                // 不用 max：实测 max 会把 8192 个输出 token 全花在思考上，一个字的正文都不剩；报告正文长，给双倍输出额度
                ['reasoning_effort' => 'high', 'max_tokens' => 16384, 'thinking' => true, 'hint' => false, 'raw_answer' => true],
            );

            $structure = $this->parseStructure($result['answer'], $report);
            $structure['title'] = $this->plainTitle($structure['title'], $this->userTitle($report), $systemName);
            $structure['meta'] = [
                'system' => $systemName,
                'generated_at' => now()->format('Y-m-d H:i'),
                'scope' => $this->scopeLine($ctx),
                'prompt' => $report->prompt,
            ];

            $path = $this->docx->render($structure, $result['steps'], $companyId, (int) $report->id, [
                'company' => $this->companies->companyName($companyId, (int) $report->user_id),
            ]);

            $report->update([
                'status' => AiReport::STATUS_DONE,
                'title' => $structure['title'] ?: $report->title,
                'structure' => $structure,
                'markdown' => $this->toMarkdown($structure),
                'steps' => $result['steps'],
                'evidence' => array_values(array_filter($result['steps'], static fn (array $s): bool => ($s['status'] ?? '') === 'done' && ! in_array($s['tool'] ?? '', ['list_forms', 'describe_form', 'resolve_time'], true))),
                'docx_path' => $path,
                'token_usage' => $result['usage']->toArray(),
                'duration_ms' => $result['duration_ms'],
                'finished_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $report->update([
                'status' => AiReport::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'finished_at' => now(),
            ]);
        }

        return $report->refresh();
    }

    private function question(AiReport $report): string
    {
        $title = $this->userTitle($report);

        return <<<Q
请生成一份数据报告。{$this->titleHint($title)}报告要求：
{$report->prompt}

工作流程：先把需要的数据全部查完（该查的表、该做的对比、该做的分组一个都不要省），再写报告。
最终回答只输出一个 JSON 对象（不要 Markdown 代码块、不要其它文字），结构如下：
{
  "title": "报告标题：简洁的名词短语，如「安全生产数据报告」「销售分析报告」，不要带时间范围、日期、括号、公司名；时间范围写进 summary 和 caveats",
  "summary": "100～200 字的摘要：最关键的数字与判断",
  "sections": [
    {
      "heading": "章节标题",
      "body": "该章节的分析文字（可用 Markdown 的加粗与无序列表）",
      "table": { "columns": ["列1", "列2"], "rows": [["值", "值"]] }
    }
  ],
  "conclusions": ["结论 1", "结论 2"],
  "suggestions": ["建议 1", "建议 2"],
  "caveats": ["口径说明：数据表、时间字段与范围、是否含草稿、数据范围（权限）"]
}
sections 建议 3～6 个，有数据的章节都要带 table；没有分组数据的章节 table 可省略。所有数字必须来自你查到的数据。
Q;
    }

    private function titleHint(string $title): string
    {
        return $title === '' ? '' : '报告名称：「'.$title.'」。';
    }

    /**
     * 用户亲手填的标题。store() 没填标题时会拿提示词前 40 字顶上做列表显示，
     * 那种不算用户标题，不能喂给模型、也不能当最终标题。
     */
    private function userTitle(AiReport $report): string
    {
        $title = trim((string) $report->title);
        $prompt = trim((string) $report->prompt);
        if ($title === '' || ($prompt !== '' && str_starts_with($prompt, $title))) {
            return '';
        }

        return $title;
    }

    /**
     * 报告名称只要一个干净的名词短语：「安全生产数据报告」，
     * 不要「近两天（2026-10-16 ~ 10-17）安全生产数据报告」。用户自己填的标题原样保留。
     */
    public function plainTitle(string $aiTitle, string $userTitle, string $systemName): string
    {
        if ($userTitle !== '') {
            return mb_substr($userTitle, 0, 60);
        }

        $t = trim($aiTitle);
        // 括号里带数字 / 波浪线 / 日期的一律摘掉：（2026-10-16 ~ 10-17）、(10月)
        $time = '(?:(?:近|最近|过去|本|上|这|今|去|前|当)\s*[\d一二两三四五六七八九十百]*|[\d一二两三四五六七八九十百]+)\s*(?:个)?(?:天|日|周|月|季|季度|年|年度|星期)(?:[初末底份]|第?\s*[\d一二两三四五六七八九十]+\s*(?:周|天|日))?';
        $date = '\d{4}[-./年]\s*\d{1,2}(?:[-./月]\s*\d{1,2}日?)?|\d{1,2}[-./月]\d{1,2}日?';
        $t = preg_replace('#[（(【\[][^）)】\]]*[\d~～\-—至][^）)】\]]*[）)】\]]#u', '', $t) ?? $t;
        $t = preg_replace('#[（(【\[]\s*(?:'.$time.')\s*[）)】\]]#u', '', $t) ?? $t;
        // 开头的时间描述：近两天、最近 7 天、本周、上月、今年、2026 年 10 月、10 月第 2 周、2026-10-01 至 2026-10-16
        $t = preg_replace('#^(?:(?:'.$time.'|'.$date.')\s*(?:[~～\-—至到]\s*(?:'.$date.'))?\s*[的,，、:：]?\s*)+#u', '', $t) ?? $t;
        // 尾部挂着的时间也摘掉：「安全生产数据报告 2026-10」「…报告（本周）」
        $t = preg_replace('#[\s\-—–:：]*(?:'.$date.'|'.$time.')\s*$#u', '', $t) ?? $t;
        $t = preg_replace('#\s+#u', ' ', $t) ?? $t;
        $t = preg_replace('#^[\s\-—–:：，,、·|]+|[\s\-—––:：，,、·|]+$#u', '', $t) ?? $t;

        if (mb_strlen($t) < 2 || ! preg_match('/\p{Han}/u', $t)) {
            $t = ($systemName !== '' && $systemName !== '业务系统' ? $systemName : '').'数据报告';
        }
        if (! str_contains($t, '报') && ! str_contains($t, '分析') && ! str_contains($t, '总结')) {
            $t .= '报告';
        }

        return mb_substr($t, 0, 40);
    }

    /** @return array<string, mixed> */
    private function parseStructure(string $answer, AiReport $report): array
    {
        $json = $this->extractJson($answer);
        $fallbackTitle = trim((string) $report->title) ?: '数据报告';

        if (! is_array($json)) {
            return [
                'title' => $fallbackTitle,
                'summary' => '',
                'sections' => [['heading' => '正文', 'body' => $answer]],
                'conclusions' => [],
                'suggestions' => [],
                'caveats' => [],
            ];
        }

        $sections = [];
        foreach (is_array($json['sections'] ?? null) ? $json['sections'] : [] as $s) {
            if (! is_array($s)) {
                continue;
            }
            $section = [
                'heading' => trim((string) ($s['heading'] ?? $s['title'] ?? '')) ?: '分析',
                'body' => trim((string) ($s['body'] ?? $s['body_md'] ?? $s['content'] ?? '')),
            ];
            $table = $s['table'] ?? null;
            if (is_array($table) && is_array($table['columns'] ?? null) && is_array($table['rows'] ?? null) && $table['columns'] !== []) {
                $columns = array_map('strval', array_values($table['columns']));
                $rows = [];
                foreach ($table['rows'] as $row) {
                    if (is_array($row)) {
                        $rows[] = array_map(static fn ($v): string => is_scalar($v) || $v === null ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE), array_values($row));
                    }
                }
                $section['table'] = ['columns' => $columns, 'rows' => array_slice($rows, 0, 60)];
            }
            $sections[] = $section;
        }

        $list = static fn (mixed $v): array => is_array($v) ? array_values(array_filter(array_map(static fn ($x): string => trim(is_scalar($x) ? (string) $x : ''), $v), static fn (string $x): bool => $x !== '')) : [];

        return [
            'title' => trim((string) ($json['title'] ?? '')) ?: $fallbackTitle,
            'summary' => trim((string) ($json['summary'] ?? '')),
            'sections' => $sections !== [] ? $sections : [['heading' => '正文', 'body' => $answer]],
            'conclusions' => $list($json['conclusions'] ?? null),
            'suggestions' => $list($json['suggestions'] ?? null),
            'caveats' => $list($json['caveats'] ?? null),
        ];
    }

    private function extractJson(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/su', $text, $m)) {
            $text = $m[1];
        }
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /** 报告的 Markdown 版本（前端预览用） */
    public function toMarkdown(array $s): string
    {
        $lines = ['# '.($s['title'] ?? '数据报告'), ''];
        if (! empty($s['meta'])) {
            $lines[] = '> '.implode(' · ', array_filter([$s['meta']['system'] ?? null, '生成于 '.($s['meta']['generated_at'] ?? ''), $s['meta']['scope'] ?? null]));
            $lines[] = '';
        }
        if (! empty($s['summary'])) {
            $lines[] = '## 摘要';
            $lines[] = $s['summary'];
            $lines[] = '';
        }
        foreach ($s['sections'] ?? [] as $section) {
            $lines[] = '## '.$section['heading'];
            if (! empty($section['body'])) {
                $lines[] = $section['body'];
            }
            if (! empty($section['table'])) {
                $lines[] = '';
                $lines[] = '| '.implode(' | ', $section['table']['columns']).' |';
                $lines[] = '|'.str_repeat('---|', count($section['table']['columns']));
                foreach ($section['table']['rows'] as $row) {
                    $lines[] = '| '.implode(' | ', $row).' |';
                }
            }
            $lines[] = '';
        }
        foreach (['conclusions' => '结论', 'suggestions' => '建议', 'caveats' => '口径说明'] as $key => $heading) {
            if (! empty($s[$key])) {
                $lines[] = '## '.$heading;
                foreach ($s[$key] as $item) {
                    $lines[] = '- '.$item;
                }
                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    private function scopeLine(ToolContext $ctx): string
    {
        $labels = [];
        foreach ($ctx->steps() as $step) {
            $key = $step['args']['form_key'] ?? null;
            $card = is_string($key) ? $ctx->card($key) : null;
            if ($card !== null) {
                $labels[$card->name] = $ctx->accessFor($card)->label();
            }
        }
        if ($labels === []) {
            return '';
        }
        $unique = array_unique(array_values($labels));

        return count($unique) === 1 ? '数据范围：'.$unique[0] : '数据范围：'.implode('；', array_map(static fn ($n, $l) => $n.' '.$l, array_keys($labels), $labels));
    }
}
