# -*- coding: utf-8 -*-
"""「随手拍记录」普通表单的定义（单据生成第一期拿它验收）。

一条记录 = 一次随手拍：一组照片 + 子表「识别出的隐患」，子表一行是一条隐患。
由单据生成规则把每一行生成一张「隐患上报与治理」单据。AI 识别接口接上之前，子表的行手工填。
字段的 id 和 code 取同一个值。
"""
from form_def import AREAS, CATEGORIES, RISK_LEVELS, Builder, TYPE_LABELS

TYPE_LABELS.setdefault("subform", "子表单")

SUBFORM_ID = "hazards"


class SnapBuilder(Builder):
    def subform(self, fid, label, **kw):
        return self.add(fid, label, "subform", span="full", addable=True, deletable=True,
                        addButtonText="新增一行", emptyText="拖拽左侧控件到这里，新增子表字段", **kw)

    def child(self, parent, field, width="standard"):
        """把刚加的字段挂到子表下面。"""
        field["parentId"] = parent
        field["subformWidth"] = width
        return field


def build():
    b = SnapBuilder()

    b.divider("div_snap", "一、随手拍")
    b.add("snap_no", "随手拍编号", "serial_number", readonly=True, desc="提交后自动生成", rules=[
        {"id": "r_prefix", "type": "literal", "value": "SP"},
        {"id": "r_date", "type": "date", "formatMode": "preset", "preset": "yyyyMMdd"},
        {"id": "r_seq", "type": "counter", "digits": 4, "fixedDigits": True, "resetCycle": "day", "initialValue": 1},
    ])
    b.member("reporter", "上报人", current=True, required=True, readonly=True)
    b.dept("report_dept", "上报部门", current=True, readonly=True)
    b.date("report_time", "上报时间", fmt="YYYY-MM-DD HH:mm:ss", now=True, required=True, readonly=True)
    b.select("area", "所属区域", AREAS, required=True)
    b.text("location", "拍摄位置", max_len=100, placeholder="如：2 号车间东侧", span="full", required=True)
    b.images("photos", "现场照片", required=True, desc="至少 1 张，最多 9 张")
    b.area("remark", "补充说明", rows=3, placeholder="选填")

    b.divider("div_hazards", "二、识别出的隐患")
    b.subform(SUBFORM_ID, "隐患清单", desc="一行是一条隐患；确认无误后在列表里点「生成」，每行生成一张隐患单")
    b.child(SUBFORM_ID, b.text("h_description", "隐患描述", max_len=500, required=True), "double")
    b.child(SUBFORM_ID, b.select("h_category", "隐患类别", CATEGORIES, required=True))
    b.child(SUBFORM_ID, b.select("h_risk_level", "风险等级", [x[0] for x in RISK_LEVELS], default="一般",
                                 required=True), "half")
    b.child(SUBFORM_ID, b.text("h_suggestion", "整改建议", max_len=500), "double")
    b.child(SUBFORM_ID, b.text("h_legal_basis", "法规依据", max_len=500), "double")

    fields = b.fields
    return {
        "formSchema": {
            "title": "随手拍记录", "layoutMode": "double", "hiddenFieldPolicy": "recompute_on_hidden",
            "frontendCache": False, "buttonConfig": {"submit": True, "draft": True},
            "externalStyle": "default", "frontendEvents": "default", "fieldCodeSeq": len(fields),
        },
        "fieldSchema": fields,
        "runtimeState": {"selectedFieldId": None, "visibleFieldCount": len(fields)},
    }
