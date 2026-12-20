#!/usr/bin/env python3
"""R3 复测修复：教程问答降本（目录只给相关模块的全目录，其它模块一行带过）。用法 patch_r3b_guide.py <ai-service 根>"""
import sys
root = sys.argv[1].rstrip('/')
def once(s, a, b, t):
    c = s.count(a)
    if c != 1: sys.exit(f'{t}: expected 1, got {c}: {a[:70]!r}')
    return s.replace(a, b)
def edit(rel, fn):
    p = f'{root}/{rel}'; s = open(p, encoding='utf-8').read(); open(p, 'w', encoding='utf-8').write(fn(s)); print('patched', rel)

def retr(s):
    return once(s, """    /** 全部在用条目的目录（key｜标题｜支持程度），放进系统提示词 */
    public function catalog(): string
    {
        $mark = ['yes' => '支持', 'partial' => '部分', 'no' => '不支持'];
        $by = [];
        foreach ($this->index() as $key => $d) {
            $by[$d['entry']->module_label][] = $key.'｜'.$d['entry']->title.'｜'.$mark[$d['entry']->support];
        }
        $out = '';
        foreach ($by as $label => $lines) {
            $out .= "【{$label}】\\n".implode("\\n", $lines)."\\n";
        }

        return $out;
    }
""", """    /**
     * 在用条目的目录（key｜标题｜支持程度），放进系统提示词。
     *
     * R3 降本：$modules 给了时只列这些模块的全目录，其余模块一行带过（「共 N 条，用 search_guide 查」）。
     * 全目录 600 多条约 1.3 万 token，是教程问答一问 30 点的大头；正文依据本来就来自检索结果和工具，不靠目录。
     *
     * @param  list<string>|null  $modules  null = 全部（老行为）
     */
    public function catalog(?array $modules = null): string
    {
        $mark = ['yes' => '支持', 'partial' => '部分', 'no' => '不支持'];
        $by = [];
        foreach ($this->index() as $key => $d) {
            $by[$d['entry']->module_label][] = $key.'｜'.$d['entry']->title.'｜'.$mark[$d['entry']->support];
        }
        $out = '';
        $folded = [];
        foreach ($by as $label => $lines) {
            if ($modules !== null && ! in_array($label, $modules, true)) {
                $folded[] = $label.'（'.count($lines).' 条）';

                continue;
            }
            $out .= "【{$label}】\\n".implode("\\n", $lines)."\\n";
        }
        if ($folded !== []) {
            $out .= "【其余模块，目录略，要用时用 search_guide 查】\\n".implode('、', $folded)."\\n";
        }

        return $out;
    }
""", 'retriever')
edit('app/Domain/Guide/GuideRetriever.php', retr)

def agent(s):
    return once(s, """        $catalog = $this->retriever->catalog();
""", """        // R3 降本：目录只列检索结果和上一轮用到的资料所在的模块（config guide.catalog=full 恢复全目录）
        $catalog = $this->retriever->catalog(config('guide.catalog', 'focused') === 'full' ? null
            : array_values(array_unique(array_map(static fn (array $h): string => (string) $h['entry']->module_label, $hits))));
""", 'agent')
edit('app/Domain/Guide/GuideAgent.php', agent)

def cfg(s):
    return once(s, """    // 先给模型看的条数；之后它可以自己再查
""", """    // 资料目录：focused = 只列检索命中的模块（R3 降本，默认）；full = 全部 600 多条（约多 1.3 万 token）
    'catalog' => (string) env('AI_GUIDE_CATALOG', 'focused'),
    // 先给模型看的条数；之后它可以自己再查
""", 'config')
edit('config/guide.php', cfg)
