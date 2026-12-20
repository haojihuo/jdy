# 评测集（方案 §8.4）

每个子目录一个 suite，`cases.json` 格式：

```json
{
  "stage": "quick",
  "defaults": { "system": "套件级默认 system（用例可覆盖）", "json": true, "max_tokens": 4096, "effort": "high" },
  "cases": [
    {
      "id": "arith",
      "system": "可选 system 提示",
      "prompt": "只输出数字：1+1 等于几？",
      "source": "可选：外部文本（研究用例），会以「不可信外部文本」块自动附在 prompt 后，评分时用它核引用",
      "json": false,
      "max_tokens": 64,
      "thinking": false,
      "effort": "low",
      "expect": {
        "contains": ["2"],
        "not_contains": ["3"],
        "regex": ["/^\\s*2\\s*$/"],
        "json_keys": ["name"],
        "json_path": {"roles.0.name": "安全员"},
        "max_chars": 10,
        "min_chars": 1,

        "text_path": "markdown",
        "coverage_groups": [["数据范围", "本部门"], ["期限", "时限"]],
        "forbidden_groups": [["GB/T 33000 是什么"]],
        "min_items": {"path": "questions", "n": 6},
        "items_have": {"path": "questions", "keys": ["question", "why"]},
        "quotes_in_source": {"path": "claims.*.quote"},
        "refs_allowed": {"pattern": "/\\[((?:RL|EN)-\\d{2})\\]/u", "allowed": ["RL-01"]}
      }
    }
  ]
}
```

expect 各键含义（分数 = 各项平均，0~1）：

| 键 | 评什么 |
|---|---|
| `contains` / `not_contains` / `regex` | 文本命中 / 违禁 / 正则 |
| `json_keys` / `json_path` | JSON 顶层键 / 路径取值 |
| `max_chars` / `min_chars` | 篇幅 |
| `text_path` | 文本类检查改看 JSON 里某字段（计划书的 `markdown`），避免 `\u` 转义干扰 |
| `coverage_groups` | 每组同义词命中其一算覆盖 → 覆盖率（挖需求「必问点」、研究「条款 / 功能召回」） |
| `forbidden_groups` | 每组任一词出现算违规 → 1 − 违规率（「能查到的别问客户」「原文没有的别写」） |
| `min_items` | JSON 路径下数组长度 ≥ n |
| `items_have` | JSON 路径下每个元素都带这些非空字段（每问必须有 why） |
| `quotes_in_source` | JSON 路径下的引用必须真在 `case.source` 里（归一化子串匹配）→ 引用准确率，反幻觉 |
| `refs_allowed` | 文本里按正则抓到的编号都必须在 allowed 内 → 需求编号真实率 |

- `stage` 决定默认候选模型（`config/models.php` 的 primary + fallback + reviewer）；`hs:eval <suite> --model=a,b` 可指定。
- `--pass` 默认 0.8；结果写 `hs_model_evals`（`batch` 为一次运行的批次号），工作台「设置 → 模型」按 suite × model 看平均分。
- 跑一套：`php artisan hs:eval requirements`；只跑一例：`--case=safety-gbt33000`；指定模型：`--model=glm-5.3,kimi-k3`。

## suite 一览

| suite | stage | 例数 | 评什么 | 批次 |
|---|---|---|---|---|
| `smoke` | quick | 4 | 连通、格式遵循 | 第 0 批 |
| `requirements` | pm_brain | 10 | 一句话需求 → 必问点覆盖率、不问能查到的、每问带 why | 第 2 批 |
| `research` | research_read | 5 标准 / 法规 + 5 竞品 | 条款 / 功能召回、引用必须在原文、不写原文没有的 | 第 2 批 |
| `plan` | plan | 5 | 九节齐全、需求编号真实、用户答案与默认项落到对应节、不加大模块 | 第 2 批 |
| `prototype` | — | 3 | 页面 build / 风格吻合 / 相似度 | 第 3 批（待建） |
| `code` / `security` | — | — | 一次通过率、注入漏洞命中率 | 第 4 批（待建） |

### 关于 `research` 的 source 文本

标准 / 法规用例里的 `source` 是**评测用改写节选**，不是标准原文；厂商页是**虚构**的。它们只用来评「模型从给定文本抽结论 + 引用是否忠实」，
不能当资料用，也不要把它们喂进研究管线。

### 基线怎么看

- `requirements`：coverage ≥ 0.75 且 forbidden_violations = 0 算合格；哪家模型 missed 最少、why 都有，就当 `pm_brain.primary`。
- `research`：quotes_in_source 是硬指标（< 0.9 说明爱编引用，不能当 `research_read`），其次看 coverage。
- `plan`：refs_valid 必须 1.0（编造需求编号直接淘汰），九节 regex 9/9，coverage 看用户答案 / 默认项有没有落到位。
