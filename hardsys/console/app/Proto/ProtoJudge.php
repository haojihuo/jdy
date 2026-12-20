<?php

namespace App\Proto;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsPmSession;
use App\Pm\Llm;

/**
 * 看图打分（prototype_judge 多模态）：每张截图给「像不像津点云真页面」与「可用性」两个 0~1 分 + 具体问题 + 改法。
 * 有基线截图（hardsys/proto/baseline/{list,form,board}.png）就先给模型看基线；没有就只按文字标准评。
 * 每次最多 4 张待评图，避免一次塞太多图分数糊掉。
 */
final class ProtoJudge
{
    public function __construct(private readonly Llm $llm) {}

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array<string, mixed>>  $shots  Screenshotter 的输出（只评 ok 的）
     * @param  array<string, mixed>|null  $previous  上一轮的评审结果：模型这轮漏回的页沿用上一轮分数（而不是从平均分里消失）
     * @return array{avg: float, pages: array<string, array{file: string, role: string, similarity: float, usability: float, score: float, issues: list<string>, fix: string}>, failed: list<string>, carried: list<string>}
     */
    public function judge(HsPmSession $s, array $spec, string $shotsDir, array $shots, ?array $previous = null): array
    {
        $baselines = $this->baselines();
        $pagesByKey = [];
        foreach ($spec['pages'] as $p) {
            $pagesByKey[$p['key']] = $p;
        }
        $ok = array_values(array_filter($shots, fn (array $x): bool => ! empty($x['ok']) && is_file($shotsDir.'/'.$x['file'])));
        $result = ['avg' => 0.0, 'pages' => [], 'failed' => [], 'carried' => []];
        foreach (array_chunk($ok, 4) as $batch) {
            $images = [];
            $desc = [];
            foreach ($baselines as $i => $b) {
                $images[] = self::dataUrl($b['path']);
                $desc[] = '参考图 '.($i + 1)."：津点云真实「{$b['label']}」页面（风格基线，不是被评对象）";
            }
            foreach ($batch as $i => $x) {
                $images[] = self::dataUrl($shotsDir.'/'.$x['file']);
                $p = $pagesByKey[$x['page']] ?? ['title' => $x['page'], 'kind' => 'list', 'description' => ''];
                $desc[] = '待评图 '.($i + 1)."（file={$x['file']}）：页面「{$p['title']}」(kind={$p['kind']})，查看角色 {$x['role']}；设计意图：".mb_substr((string) $p['description'], 0, 300)
                    .(($x['errors'] ?? []) !== [] ? '；浏览器报错：'.implode(' | ', array_slice($x['errors'], 0, 3)) : '');
            }
            $text = "系统：{$spec['system']['name']}。\n".implode("\n", $desc)."\n\n"
                .'对每张待评图输出：{"pages":[{"file":"","similarity":0~1,"usability":0~1,"issues":["具体问题"],"fix":"给前端工程师的具体改法（改哪个区域、怎么改）"}]}。只输出 JSON。';
            $req = ChatRequest::of([ChatMessage::system($this->system($baselines !== [])), ChatMessage::userWithImages($text, $images)])->with(['maxTokens' => 4096]);
            $j = $this->llm->json($s, 'prototype_judge', $req, 'primary', 'proto_judge');
            $got = [];
            $list = array_values(array_filter((array) ($j['pages'] ?? []), 'is_array'));
            foreach ($list as $r) {
                if (isset($r['file'])) {
                    $got[(string) $r['file']] = $r;
                }
            }
            $batchFiles = array_column($batch, 'file');
            foreach ($batch as $i => $x) {
                $r = $got[$x['file']] ?? null;
                // 模型偶尔把 file 写错（少后缀 / 写成「待评图 N」）：条数对得上就按顺序兜底，别让这页从平均分里消失
                if ($r === null && count($list) === count($batch) && isset($list[$i]) && ! in_array((string) ($list[$i]['file'] ?? ''), $batchFiles, true)) {
                    $r = $list[$i];
                }
                if ($r === null) {
                    $prev = $previous['pages'][$x['file']] ?? null;
                    if (is_array($prev) && isset($prev['score'])) {
                        $result['pages'][$x['file']] = array_merge($prev, ['file' => $x['file'], 'page' => $x['page'], 'role' => $x['role'], 'carried' => true]);
                        $result['carried'][] = $x['file'];
                    } else {
                        $result['failed'][] = $x['file'];
                    }

                    continue;
                }
                $sim = self::score($r['similarity'] ?? null);
                $use = self::score($r['usability'] ?? null);
                $result['pages'][$x['file']] = [
                    'file' => $x['file'], 'page' => $x['page'], 'role' => $x['role'],
                    'similarity' => $sim, 'usability' => $use, 'score' => round(($sim + $use) / 2, 3),
                    'issues' => array_values(array_slice(array_map(fn ($i): string => self::text($i, 300), (array) ($r['issues'] ?? [])), 0, 8)),
                    // 模型偶尔把 fix 回成数组 / 对象（原型 #4 就是这样挂的：Array to string conversion）
                    'fix' => self::text($r['fix'] ?? '', 1200),
                ];
            }
        }
        // 截图失败的页算 0 分（白屏 / 报错就是不可用）
        foreach ($shots as $x) {
            if (empty($x['ok'])) {
                $result['pages'][$x['file']] = ['file' => $x['file'], 'page' => $x['page'] ?? '', 'role' => $x['role'] ?? '', 'similarity' => 0.0, 'usability' => 0.0, 'score' => 0.0,
                    'issues' => array_merge(['页面没有正常渲染（截图失败）'], array_slice((array) ($x['errors'] ?? []), 0, 5)), 'fix' => '先修运行时报错，保证页面能打开'];
            }
        }
        $scores = array_column($result['pages'], 'score');
        $result['avg'] = $scores === [] ? 0.0 : round(array_sum($scores) / count($scores), 3);

        return $result;
    }

    /** 分数最低、且低于阈值的页面（按 page key 去重，一个 page 只修一次） @return list<array{page: string, file: string, score: float, problem: string}> */
    public static function worst(array $judge, float $minScore, int $limit = 4): array
    {
        $pages = array_values($judge['pages'] ?? []);
        usort($pages, fn (array $a, array $b): int => $a['score'] <=> $b['score']);
        $out = [];
        $seen = [];
        foreach ($pages as $p) {
            if ($p['score'] >= $minScore || isset($seen[$p['page']]) || $p['page'] === '') {
                continue;
            }
            $seen[$p['page']] = true;
            $out[] = ['page' => $p['page'], 'file' => $p['file'], 'score' => $p['score'],
                'problem' => "评审打分 {$p['score']}（相似度 {$p['similarity']} / 可用性 {$p['usability']}）。\n问题：\n- ".implode("\n- ", $p['issues'] ?: ['（未具体说明）'])."\n改法：{$p['fix']}"];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private function system(bool $hasBaseline): string
    {
        return '你是津点云平台的 UI 评审。评的是「写死系统」AI 生成的企业后台原型截图（Element Plus 风格）。'
            ."\n重要：待评图是以 iframe 嵌进津点云平台的**主内容区**，左侧全局菜单、顶部企业 / 用户栏、多页签都由平台外壳提供，**截图里没有它们是正常的，绝不能因此扣分或要求补上**；"
            .($hasBaseline ? '参考图是津点云真实页面的整屏截图，对比时只看其内容区（右侧主体）：留白、标题层级、筛选条、表格密度、按钮位置、标签颜色就是标准，参考图里的侧栏 / 顶栏忽略。' : '标准：Element Plus 默认密度的企业后台——页面标题 + 说明在左上，主要按钮在右上，筛选条一行，表格带边框斑马纹、状态用 el-tag，分页在右下；看板是指标卡 + 分布 + 最近记录。')
            ."\n原型只用 Element Plus 组件，不许引入图表库：分布 / 趋势用 el-progress、简单条形或 el-statistic 表达是允许的，不要因为「不是 ECharts 环形图 / 折线图」扣分，只评它是否清楚、像不像企业后台。"
            ."\n评分：similarity = 与津点云真页面内容区的视觉一致性（布局、密度、配色、组件用法）；usability = 作为该业务页面是否完整可用（该有的筛选 / 列 / 按钮 / 状态都有，数据像真的，没有空白 / 错位 / 溢出 / 英文占位 / 报错）。"
            ."\n严格打分：白屏、报错、大片空白、明显错位 ≤ 0.3；基本能用但粗糙 0.5~0.7；和真页面放一起分不出来 ≥ 0.85。issues 要具体到区域（如「表格操作列被挤成两行」「指标卡没有数值」），fix 要能直接照做、且只能用 Element Plus 组件与 CSS 变量实现。不要客套话。";
    }

    /** @return list<array{path: string, label: string}> */
    private function baselines(): array
    {
        $dir = rtrim((string) config('hardsys.proto.baseline_path'), '/');
        $out = [];
        foreach (['list' => '列表', 'form' => '表单', 'board' => '看板'] as $k => $label) {
            if (is_file("{$dir}/{$k}.png")) {
                $out[] = ['path' => "{$dir}/{$k}.png", 'label' => $label];
            }
        }

        return $out;
    }

    public static function dataUrl(string $path): string
    {
        return 'data:image/png;base64,'.base64_encode((string) file_get_contents($path));
    }

    /** 模型回的任意值压成一段文本：标量原样，数组 / 对象按行拼（字符串元素）或 JSON */
    public static function text(mixed $v, int $max): string
    {
        if (is_array($v)) {
            $allScalar = $v !== [] && array_reduce($v, fn (bool $c, $i): bool => $c && is_scalar($i), true);
            $v = $allScalar ? implode('；', array_map(fn ($i, $k): string => (is_string($k) ? "{$k}：" : '').(string) $i, $v, array_keys($v)))
                : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (! is_scalar($v)) {
            $v = '';
        }

        return mb_substr(trim((string) $v), 0, $max);
    }

    private static function score(mixed $v): float
    {
        if (! is_numeric($v)) {
            return 0.0;
        }
        $f = (float) $v;
        if ($f > 1) {
            $f /= ($f > 10 ? 100 : 10);
        }

        return round(max(0.0, min(1.0, $f)), 3);
    }
}
