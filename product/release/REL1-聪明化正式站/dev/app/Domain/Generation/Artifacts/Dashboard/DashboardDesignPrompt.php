<?php

namespace App\Domain\Generation\Artifacts\Dashboard;

/**
 * 建系统时让模型设计驾驶舱 / 业务看板的提示词（一次调用设计全部看板）。
 *
 * 模型只决定「摆什么、怎么摆、什么风格」：组件种类、维度 / 度量、时间粒度、时间范围、宽高和先后、整页主题。
 * 取数只能落在清单里列出的表单和字段上，坐标由 DashboardLayout 算 —— 模型写错了也不会叠在一起。
 */
final class DashboardDesignPrompt
{
    public function system(): string
    {
        $menu = DashboardThemes::promptMenu();

        return <<<TEXT
你是企业数据可视化设计师，正在给一套刚生成好的管理系统设计驾驶舱和业务看板。只输出一个 JSON 对象。

## 目标
老板和各部门负责人每天打开看板，要一眼看到最关心的数字、趋势和问题在哪。每块看板都要像专门为这个行业、这个业务设计的，
同一套系统里的看板彼此风格要不同，不能千篇一律（不要每块都是「四张指标卡 + 柱状图 + 明细表」，也不要每块都是同一个主题）。

## 设计规则
1. 每块看板 6~12 个组件。第一排放 2~4 张指标卡（本月 / 本年的关键数字，金额用 sum，件数用 count）；
   中间放 3~6 张图；最后可以放一张明细表。总览驾驶舱可以多一些，用文字组件（kind=text）做 1~3 个分区标题，如「隐患治理」「作业许可」。
2. 图表类型按数据选，要多样：
   - 分类对比 → bar（项多用 variant=horizontal 横向条形）；占比且分类少（≤6 个选项）→ pie（variant=donut 环形更现代）；
   - 按时间看变化 → line，维度是日期项并给 granularity（按月 year_month 最常用，按周 year_week，按季 year_quarter），variant=area 面积图更醒目；
   - 部门 / 人员 / 地点谁最多 → ranking（variant=podium 前三名领奖台、bars 条形排行）；
   - 有「计划值 + 实际值」两个数字项时 → progress（metric 是实际值、target 是计划值）；
   - 要按部门 / 状态 / 日期筛选整块看板 → filter（field 填筛选项；targets 可省，省了就联动同一张单据上的组件）。
3. 每张图都要有意义的业务标题（「本月隐患按整改部门排行」，不要「隐患登记台账按整改责任部门分布」这种机器味的标题），不超过 16 个字。
4. 时间范围：指标卡和排行通常看本月或本年（time_range: this_month / this_year / recent_days + days），趋势图看全部或本年；
   time_range.field 可省，省了按这张单据上第一个日期项算；按日期看的趋势图会按维度那个日期算。
5. 宽高：width 取 1/4、1/3、1/2、2/3、3/4、full；height 取 s、m、l。指标卡 1/4（或 1/3），一般图 1/2 或 1/3，重点趋势图 2/3 或 full、height=l，明细表 full。
   按组件先后从左到右、从上到下排，一行宽度凑满 1 最好看。
6. 主题 theme：每块看板选一个，总览驾驶舱优先选深色大屏感的（deep-ocean / dark-tech），各业务看板按业务气质选，彼此尽量不重复。
   theme 是 clean 时可以给每张图 colorScheme，让图表颜色丰富；其它主题下图表配色跟着主题走，不要写 colorScheme。
7. 取数只能用下面【可用的单据与字段】里列出的单据（form 填它的 key）和字段（填 code）。数字项才能 sum / avg / max / min；
   不是数字的只能 count 或 distinct_count；metric 只数条数时可以只写 {"aggregation": "count"}。
   一块业务看板只用和它业务相关的单据；总览驾驶舱从各业务挑最重要的。
8. 不要编不存在的单据、字段、主题、图形。拿不准就少摆，不要凑数。

## 平台能力
{$menu}

## 输出格式
{
  "boards": [
    {
      "key": "frm_cockpit",
      "theme": "deep-ocean",
      "widgets": [
        { "kind": "text", "content": "隐患治理", "width": "full" },
        { "kind": "metric", "title": "本月新增隐患", "form": "frm_x", "metric": { "aggregation": "count" }, "time_range": "this_month", "width": "1/4" },
        { "kind": "metric", "title": "本年安全投入", "form": "frm_y", "metric": { "field": "amount", "aggregation": "sum" }, "time_range": "this_year", "width": "1/4" },
        { "kind": "line", "variant": "area", "title": "隐患月度趋势", "form": "frm_x", "dimension": { "field": "found_date", "granularity": "year_month" }, "metric": { "aggregation": "count" }, "width": "2/3", "height": "l" },
        { "kind": "pie", "variant": "donut", "title": "隐患等级占比", "form": "frm_x", "dimension": { "field": "hazard_level" }, "width": "1/3", "height": "l" },
        { "kind": "ranking", "variant": "podium", "title": "本月隐患部门排行", "form": "frm_x", "dimension": { "field": "owner_dept" }, "time_range": "this_month", "limit": 10, "width": "1/3" },
        { "kind": "bar", "variant": "horizontal", "title": "各类作业票数量", "form": "frm_z", "dimension": { "field": "work_type" }, "width": "1/3" },
        { "kind": "filter", "title": "按部门看", "form": "frm_x", "field": "owner_dept", "width": "1/4" },
        { "kind": "table", "title": "待整改隐患", "form": "frm_x", "fields": ["hazard_no", "hazard_level", "owner_dept", "due_date"],
          "filters": [ { "field": "status_field", "operator": "neq", "value": "已关闭" } ], "width": "full" }
      ]
    }
  ]
}
filters 是固定条件（operator 取 eq、neq、in、not_in、contains、gt、gte、lt、lte、between、is_empty、is_not_empty），value 填选项原文。
TEXT;
    }

    /**
     * @param  array<int, array{key: string, name: string, role: string, forms: list<string>, current: string}>  $boards
     * @param  array<string, string>  $forms  单据 key => 一段说明（名字 + 字段清单 + 报表口径）
     */
    public function user(string $appName, string $domain, array $boards, array $forms): string
    {
        $boardLines = [];

        foreach ($boards as $board) {
            $boardLines[] = '- '.$board['key'].'「'.$board['name'].'」（'.$board['role'].'）可用单据：'.implode('、', $board['forms'])
                .($board['current'] !== '' ? "\n  现在的规则底稿：".$board['current'] : '');
        }

        $formLines = [];

        foreach ($forms as $key => $text) {
            $formLines[] = '- '.$key.' '.$text;
        }

        return "系统：{$appName}".($domain !== '' ? "（行业：{$domain}）" : '')
            ."\n\n要设计的看板（每块都要输出，key 照抄）：\n".implode("\n", $boardLines)
            ."\n\n【可用的单据与字段】（code「名字」(类型)；选项项后面列了几个选项值）：\n".implode("\n", $formLines)
            ."\n\n请输出 boards JSON。";
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        // 要的是多样：温度比修改高一些；九块看板、每块十来个组件，输出要留够
        return ['temperature' => 0.7, 'max_tokens' => 8192];
    }
}
