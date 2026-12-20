# -*- coding: utf-8 -*-
"""「隐患上报与治理」流程表单的定义。

一条记录 = 一条隐患，从上报走到关闭。字段的 id 和 code 取同一个值。
上报区由上报人填；分派 / 整改 / 验证 / 复核四个区在表单上是只读的，
由审批流对应节点给处理人开「可编辑」（节点授权压过表单上的只读）。
"""

CATEGORIES = [
    "安全生产综合管理", "电气安全", "消防安全", "危险化学品安全", "气瓶安全", "特种设备安全", "锅炉安全",
    "压力容器安全", "压力管道安全", "起重机械安全", "电梯安全", "场内专用机动车辆安全", "劳动防护安全",
    "高处作业安全", "有限空间安全", "焊接与切割安全", "机械安全", "防爆安全", "职业卫生安全", "建筑施工安全",
    "交通运输安全", "烟花爆竹安全", "涉氨制冷安全", "液氨使用安全", "粉尘防爆安全", "冶金工贸安全",
    "石油天然气安全", "燃气安全", "涉危化品工艺安全", "安全警示标志", "应急救援安全", "其他安全",
]
AREAS = ["生产车间", "仓库", "办公室", "食堂", "宿舍", "配电房", "消防通道", "其他区域"]
SOURCES = ["员工随手拍", "日常巡查", "专项检查", "管理员代报", "其他"]
RISK_LEVELS = [("一般", "#22c55e"), ("较大", "#f59e0b"), ("重大", "#ef4444")]

TYPE_LABELS = {
    "input_text": "单行文本", "textarea": "多行文本", "number": "数字", "date_time": "日期时间",
    "radio": "单选按钮组", "select": "下拉框", "member_picker": "成员单选", "department_picker": "部门单选",
    "image_upload": "图片", "attachment": "附件", "divider": "分割线", "serial_number": "流水号",
}
DEFAULT_NONE = {"defaultMode": "none", "defaultValue": "", "defaultLinkage": None, "defaultFormulaText": ""}


def _opts(labels, colors=None):
    out = []
    for i, label in enumerate(labels):
        item = {"label": label, "value": label}
        if colors:
            item["color"] = colors[i]
        out.append(item)
    return out


class Builder:
    def __init__(self):
        self.fields = []

    def add(self, fid, label, ftype, span="1/2", required=False, readonly=False, desc="", **settings):
        full = ftype in ("divider", "textarea") or span == "full"
        span = "full" if full else span
        field = {
            "id": fid, "parentId": None, "order": len(self.fields) + 1, "code": fid,
            "label": label, "type": ftype, "typeLabel": TYPE_LABELS[ftype],
            "layoutSpan": span, "effectiveSpan": span, "layoutSpanCustomized": ftype != "divider",
            "required": required, "readonly": readonly, "visible": True, "description": desc,
            "subformWidth": "standard", "tabId": None, "specialSettings": settings,
        }
        if "placeholder" in settings:
            field["placeholder"] = settings["placeholder"]
        if ftype == "input_text":
            field["maxLength"] = settings.get("maxLength", 50)
        self.fields.append(field)
        return field

    def divider(self, fid, label):
        return self.add(fid, label, "divider", styleType="jd-line-01", align="left", lineColor="#2080f0",
                        titleColor="#1d4ed8", marginTop=12, marginBottom=8)

    def text(self, fid, label, max_len=50, placeholder="", **kw):
        return self.add(fid, label, "input_text", placeholder=placeholder, maxLength=max_len, **DEFAULT_NONE, **kw)

    def area(self, fid, label, rows=4, placeholder="", **kw):
        return self.add(fid, label, "textarea", placeholder=placeholder, rows=rows, **DEFAULT_NONE, **kw)

    def select(self, fid, label, options, default=None, placeholder="请选择", **kw):
        d = dict(DEFAULT_NONE)
        if default:
            d.update(defaultMode="custom", defaultValue=default)
        return self.add(fid, label, "select", placeholder=placeholder, sourceMode="custom",
                        enableOptionColor=False, options=_opts(options), **d, **kw)

    def radio(self, fid, label, options, colors=None, default=None, **kw):
        d = dict(DEFAULT_NONE)
        if default:
            d.update(defaultMode="custom", defaultValue=default)
        return self.add(fid, label, "radio", direction="horizontal", enableOptionColor=bool(colors),
                        options=_opts(options, colors), **d, **kw)

    def member(self, fid, label, current=False, **kw):
        return self.add(fid, label, "member_picker", buttonText="选择成员", scope="all_members", allowSelf=True,
                        relatedDepartmentFieldId="", customScopeMembers=[], defaultCurrentAccount=current, **kw)

    def dept(self, fid, label, current=False, **kw):
        return self.add(fid, label, "department_picker", buttonText="选择部门", scope="all",
                        allowSelectParent=True, defaultCurrentDepartment=current, **kw)

    def date(self, fid, label, fmt="YYYY-MM-DD", now=False, formula="", **kw):
        d = dict(DEFAULT_NONE)
        if formula:
            d.update(defaultMode="formula", defaultFormulaText=formula)
        return self.add(fid, label, "date_time", format=fmt, placeholder="", defaultCurrentTime=now, **d, **kw)

    def number(self, fid, label, precision=0, **kw):
        return self.add(fid, label, "number", placeholder="", numberFormat="number",
                        keepDecimalDigits=precision > 0, precision=precision,
                        showThousandsSeparator=precision > 0, **DEFAULT_NONE, **kw)

    def images(self, fid, label, max_count=9, **kw):
        return self.add(fid, label, "image_upload", span="full", buttonText="上传图片", placeholder="上传图片",
                        maxCount=max_count, maxSizeMB=10, allowedTypes=".jpg,.jpeg,.png,.gif,.webp",
                        displayMode="card", enableImageRecognition=False, **kw)


def build():
    b = Builder()

    # ---- 一、隐患上报（上报人填）----
    b.divider("div_report", "一、隐患上报")
    b.add("hazard_no", "隐患编号", "serial_number", readonly=True, desc="提交后自动生成", rules=[
        {"id": "r_prefix", "type": "literal", "value": "HD"},
        {"id": "r_date", "type": "date", "formatMode": "preset", "preset": "yyyyMMdd"},
        {"id": "r_seq", "type": "counter", "digits": 4, "fixedDigits": True, "resetCycle": "day", "initialValue": 1},
    ])
    b.select("source", "隐患来源", SOURCES, default="员工随手拍")
    b.member("reporter", "上报人", current=True, required=True, readonly=True)
    b.dept("report_dept", "上报部门", current=True, readonly=True)
    b.date("report_time", "上报时间", fmt="YYYY-MM-DD HH:mm:ss", now=True, required=True, readonly=True)
    b.select("area", "所属区域", AREAS, required=True)
    b.text("location", "隐患位置", max_len=100, placeholder="如：2 号车间东侧配电箱", span="full", required=True)
    b.select("category", "隐患类别", CATEGORIES, required=True)
    b.radio("risk_level", "风险等级", [x[0] for x in RISK_LEVELS], colors=[x[1] for x in RISK_LEVELS],
            default="一般", required=True)
    b.area("description", "隐患描述", placeholder="看到了什么、可能造成什么后果（500 字以内）", required=True)
    b.images("photos", "现场照片", required=True, desc="至少 1 张，最多 9 张")
    b.area("suggestion", "整改建议", rows=3, placeholder="建议怎么改（选填）")
    b.area("legal_basis", "法规依据", rows=3, desc="违反的法规、标准条款；后续接入 AI 识别后自动带出",
           placeholder="选填")

    # ---- 二、分派（安全管理员在「待分派」节点填）----
    b.divider("div_assign", "二、分派")
    b.member("rectifier", "整改人", readonly=True, desc="由安全管理员分派时指定")
    b.member("verifier", "验证人", readonly=True, desc="由安全管理员分派时指定，不能和整改人是同一人")
    # 两个期限不设缺省值（2026-12-04 去掉的，原先是「上报当天 + 3 天」「整改期限 + 3 天」）：到期提醒是在
    # 「日期字段的值变了」那一刻排的，收件人也在那一刻定死。上报时就带着期限的话，提醒排在还没有整改人的时候，
    # 分派时不改日期就不会重排，到点谁也收不到。不设缺省值，期限一定是分派时和整改人一起填的。
    b.date("rectify_deadline", "整改期限", readonly=True, desc="由安全管理员分派时填写")
    b.date("verify_deadline", "验证期限", readonly=True, desc="由安全管理员分派时填写，不得早于整改期限")
    b.area("assign_remark", "分派要求", rows=3, readonly=True, placeholder="对整改的具体要求（选填）")

    # ---- 三、整改（整改人在「待整改」节点填）----
    b.divider("div_rectify", "三、整改")
    b.area("rectify_measures", "整改措施", readonly=True, desc="整改人填写：做了什么、怎么防止再发生")
    b.number("rectify_amount", "整改金额（元）", precision=2, readonly=True, desc="选填")
    b.date("rectify_finished_at", "整改完成时间", fmt="YYYY-MM-DD HH:mm", readonly=True,
           desc="整改人提交整改时填写")
    b.images("rectify_photos", "整改后照片", readonly=True, desc="至少 1 张，和现场照片同一角度更便于对比")
    b.area("rectify_remark", "整改备注", rows=3, readonly=True)

    # ---- 四、验证（验证人在「待验证」节点填）----
    b.divider("div_verify", "四、验证")
    b.radio("verify_result", "验证结论", ["合格", "不合格"], colors=["#22c55e", "#ef4444"], readonly=True,
            desc="合格点「同意」；不合格点「退回」并写明原因")
    b.date("verify_time", "验证时间", fmt="YYYY-MM-DD HH:mm", readonly=True)
    b.area("verify_opinion", "验证意见", readonly=True,
           desc="不合格时请说明哪里不合格、要怎么改（不少于 5 个字）")
    b.images("verify_photos", "验证照片", max_count=5, readonly=True, desc="选填")

    # ---- 五、复核（复核人在「待复核」节点填）----
    b.divider("div_review", "五、复核")
    b.radio("review_result", "复核结论", ["通过", "退回"], colors=["#22c55e", "#ef4444"], readonly=True,
            desc="通过点「同意」，隐患关闭；退回点「退回」并写明原因")
    b.member("reviewer", "复核人", readonly=True)
    b.date("review_time", "复核时间", fmt="YYYY-MM-DD HH:mm", readonly=True)
    b.area("review_opinion", "复核意见", rows=3, readonly=True, desc="退回时请说明验证哪里不到位（不少于 5 个字）")

    fields = b.fields
    return {
        "formSchema": {
            "title": "隐患上报与治理", "layoutMode": "double", "hiddenFieldPolicy": "recompute_on_hidden",
            "frontendCache": False, "buttonConfig": {"submit": True, "draft": True},
            "externalStyle": "default", "frontendEvents": "default", "fieldCodeSeq": len(fields),
        },
        "fieldSchema": fields,
        "runtimeState": {"selectedFieldId": None, "visibleFieldCount": len(fields)},
    }


def label_of(schema, fid):
    for f in schema["fieldSchema"]:
        if f["id"] == fid:
            return f["label"]
    raise KeyError(fid)
