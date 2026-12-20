# -*- coding: utf-8 -*-
"""「隐患治理看板」仪表盘的 schema。

数据全部来自数据工厂的两条数据流（flows.py）：卡片、图、清单用「隐患治理明细」，区域统计表用「区域治理统计」。
不直接读表单，是因为表单来源里没有治理阶段、是否逾期这两列（要靠数据流算出来），同一块看板上两种来源的数会对不上。

栅格 60 列、行高 10。build(detail, area) 的两个参数是 {"flow_id", "name", "fields": {列名: fieldId}}，
fieldId 要在数据流发布以后从 /system-apps/{sid}/dashboard/data-factory/flows/{flowId}/fields 取。
"""

WHITE = {"fillMode": "color", "fillColor": "#ffffff"}
PLOT = {"plotBackground": "#ffffff"}
# 数量轴不指定下限的话，渲染器会从最小值附近起（实测从 0.8 起），柱子长短的比例就不对了
AXIS = dict(PLOT, yAxisMin="0", showDataLabel=True)


class Board:
    def __init__(self, detail, area):
        self.detail, self.area = detail, area
        self.widgets = []

    def _src(self, ds):
        sid = "data_factory:%s" % ds["flow_id"]
        return sid, {"sourceType": "data_factory", "sourceId": sid, "sourceName": ds["name"]}

    def dim(self, ds, name, **extra):
        d = {"fieldId": ds["fields"][name], "fieldName": name, "sort": "default"}
        d.update(extra)
        return d

    def metric(self, ds, name, alias, agg="count"):
        return {"fieldId": ds["fields"][name], "fieldName": name, "alias": alias, "aggregation": agg,
                "calculation": "none", "sort": "default"}

    def flt(self, ds, name, value, op="eq"):
        return {"fieldId": ds["fields"][name], "operator": op, "value": value}

    def add(self, kind, renderer, title, pos, ds, dims=(), metrics=(), filters=(), style=None):
        dataset_id, source = self._src(ds)
        x, y, w, h = pos
        self.widgets.append({
            "widgetId": "w_%d" % (len(self.widgets) + 1), "widgetType": kind, "rendererKey": renderer,
            "title": title, "position": {"x": x, "y": y, "w": w, "h": h},
            "datasetId": dataset_id, "dataSource": source,
            "dataBinding": {"dimensions": list(dims), "metrics": list(metrics), "filters": list(filters),
                            "filterMatchMode": "all"},
            "style": dict(style or {}),          # style 必须有，缺了组件不取数
        })

    def card(self, title, x, filters=()):
        d = self.detail
        self.add("metric", "MetricCardRenderer", title, (x, 0, 12, 14), d,
                 metrics=[self.metric(d, "隐患编号", title)], filters=filters, style=WHITE)


def build(column_id, detail, area, name="隐患治理看板"):
    b = Board(detail, area)
    d, a = detail, area

    # 第一排：五张数字卡
    b.card("隐患总数", 0)
    b.card("未关闭", 12, [b.flt(d, "是否关闭", "未关闭")])
    b.card("逾期未整改", 24, [b.flt(d, "是否逾期", "是")])
    b.card("重大隐患未关闭", 36, [b.flt(d, "风险等级", "重大"), b.flt(d, "是否关闭", "未关闭")])
    b.card("已关闭", 48, [b.flt(d, "是否关闭", "已关闭")])

    count = [b.metric(d, "隐患编号", "隐患数")]
    pie = dict(PLOT, pieLabelLayout="outer", pieLabelContent="value", pieLegendContent="name",
               pieCenterContent="none", showDataLabel=True, mergeOthers=False)

    # 第二排：阶段、风险等级、按月趋势
    b.add("pie", "PieChartRenderer", "治理阶段分布", (0, 14, 20, 30), d,
          dims=[b.dim(d, "治理阶段")], metrics=count, style=pie)
    b.add("pie", "PieChartRenderer", "风险等级分布", (20, 14, 20, 30), d,
          dims=[b.dim(d, "风险等级")], metrics=count, style=pie)
    b.add("line", "LineChartRenderer", "每月上报数量", (40, 14, 20, 30), d,
          dims=[b.dim(d, "上报月份")], metrics=count, style=dict(AXIS, sort="name_asc"))

    # 第三排：类别、区域
    b.add("bar", "BarChartRenderer", "隐患类别分布", (0, 44, 30, 30), d,
          dims=[b.dim(d, "隐患类别")], metrics=count, style=AXIS)
    b.add("bar", "BarChartRenderer", "各区域已关闭 / 未关闭", (30, 44, 30, 30), d,
          dims=[b.dim(d, "所属区域")],
          metrics=[b.metric(d, "关闭标记", "已关闭", "sum"), b.metric(d, "未关闭标记", "未关闭", "sum")],
          style=AXIS)

    table = dict(PLOT, align="left", showSummary=False, freezeFirst=True, autoScroll=False,
                 autoScrollSpeed="normal", columnWidth="fit", tableRowLimit=50)

    # 第四排：逾期清单、区域统计表
    b.add("table", "DetailTableRenderer", "逾期未整改清单", (0, 74, 36, 30), d,
          dims=[b.dim(d, n) for n in ("隐患编号", "隐患位置", "风险等级", "整改人", "整改期限", "治理阶段")],
          filters=[b.flt(d, "是否逾期", "是")], style=table)
    b.add("table", "DetailTableRenderer", "区域治理统计", (36, 74, 24, 30), a,
          dims=[b.dim(a, n) for n in ("所属区域", "隐患数", "已关闭", "未关闭", "逾期未整改")], style=table)

    # 第五排：未关闭的全部清单
    b.add("table", "DetailTableRenderer", "未关闭隐患清单", (0, 104, 60, 34), d,
          dims=[b.dim(d, n) for n in ("隐患编号", "上报时间", "所属区域", "隐患位置", "隐患类别", "风险等级",
                                       "治理阶段", "整改人", "整改期限", "是否逾期")],
          filters=[b.flt(d, "是否关闭", "未关闭")], style=table)

    return {
        "pageId": "dashboard_%s" % column_id, "pageType": "dashboard", "pageName": name, "versionNo": 1,
        "layout": {"type": "grid", "columns": 60, "rowHeight": 10, "gap": 1},
        "widgets": b.widgets,
        "globalSettings": {
            "theme": "light", "themePreset": "custom", "autoRefresh": True, "refreshInterval": 300,
            "themeColor": "#2f6fed", "canvasBackground": "#f3f5f9", "widgetFontColor": "#303847",
            "widgetBorderColor": "#e3e8f0", "widgetRadius": 8, "widgetShadow": "none",
        },
    }
