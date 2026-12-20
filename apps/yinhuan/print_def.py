# -*- coding: utf-8 -*-
"""三套打印模板（print-service 的 TemplateData），都挂在「隐患上报与治理」这一个栏目上：

  notice   《事故隐患整改通知书》        分派之后发给整改人（告知书）
  receipt  《事故隐患整改回执暨验证意见书》  整改、验证之后
  report   《事故隐患治理闭环报告》      关闭之后归档，一患一档

版式的依据在 docs/yinhuan-research/03-打印模板能力.md。几条硬约束（后三条是在 5174 的打印预览里量出来的）：
- A4 竖版、左右页边距 15 mm 时可打印宽度 680 px，列宽合计不能超过它（超出的被裁掉）。
- 框线颜色固定是灰色；红线、蓝线只能画成一张图（static_image）占一行。
- **一行最矮 20 px**，写得再小也按 20 算。所以线条不能靠“4 px 高的纯色行”，要在 20 px 高的图里画细线（rule()）；
  空行也是 20 px，纸面紧的文书不留空行，靠把行写高一点、文字靠上或居中来留白。
- heightMode 用 fixed：行高 = max(这里写的行高, 内容实际高度)，前提是格子带 wrap 或绑了字段。
  用 dynamic 的话行高全按内容收缩，这里写的行高不起作用。
- 页脚印在下页边距里，不占正文高度；预览里纸张下面那行“第 x 页 / 共 y 页”只是预览用的，打印时没有。
- 审批记录取不到，分派 / 整改 / 验证 / 复核的内容都印表单字段；签字栏留给手签。
- 句子里夹字段用 {{字段code}}；多行文本和图片不能夹在句子里，单独占一个绑定格。
"""
import base64
import json
import struct
import zlib

import form_def

MM_TO_PX = 96 / 25.4
COLS = [57] * 6 + [56] * 6          # 12 列，合计 678 px（表格外框还要占 1 px，写满 680 右边框会被裁掉）
N = len(COLS)
MARGINS = {"top": 15, "bottom": 17, "left": 15, "right": 15}      # mm；正文高 265 mm ≈ 1001 px

# 后面几个是没装中文 Windows 字体的电脑（Mac、Linux）上的替补
SONG = 'SimSun, "Songti SC", STSong, "Noto Serif CJK SC", serif'
HEI = 'SimHei, "Heiti SC", STHeiti, "Microsoft YaHei", "Noto Sans CJK SC", sans-serif'
FANG = 'FangSong, STFangsong, "FangSong_GB2312", "Songti SC", serif'
KAI = 'KaiTi, STKaiti, "Kaiti SC", serif'
RED, NAVY, GREY_FILL, GREY_TEXT, INK = "#c00000", "#1f3864", "#f2f2f2", "#666666", "#1a1a1a"
PALE_BLUE = "#eaf0f8"
ALL = {"top": True, "right": True, "bottom": True, "left": True}

_SCHEMA = form_def.build()
FIELD = {f["id"]: f for f in _SCHEMA["fieldSchema"]}


RULE_H = 20                          # 一行最矮 20 px


def rule_png(bands, height=RULE_H, width=sum(COLS), scale=2):
    """横线图的 data URL。bands: [(离行顶多少 px, 线粗 px, 颜色)]，没画到的地方是白的。

    图的宽高比和所在的行一样（678 : 20），按 2 倍画，铺满格子时线条不糊。
    """
    white = b"\xff\xff\xff"
    rows = [white] * (height * scale)
    for top, thick, color in bands:
        rgb = bytes(int(color[i:i + 2], 16) for i in (1, 3, 5))
        for y in range(int(top * scale), int((top + thick) * scale)):
            rows[y] = rgb
    w = width * scale
    raw = b"".join(b"\x00" + px * w for px in rows)

    def chunk(tag, data):
        return struct.pack(">I", len(data)) + tag + data + struct.pack(">I", zlib.crc32(tag + data) & 0xFFFFFFFF)

    png = (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", w, len(rows), 8, 2, 0, 0, 0))
           + chunk(b"IDAT", zlib.compress(raw, 9)) + chunk(b"IEND", b""))
    return "data:image/png;base64," + base64.b64encode(png).decode("ascii")


def _cell(value="", style=None, binding=None):
    # 保存时服务端会把每个字符串两头的空白去掉（Laravel 的 Str::trim，名单里有全角空格和 U+200B / 200C / 2060
    # 这些零宽字符），首行缩进的两个全角空格就没了。前面垫一个变体选择符 U+FE00：不在名单里，单独出现时印不出东西。
    if value[:1].isspace():
        value = "\ufe00" + value
    # 每一格都写明底色：空样式存回来是 []，预览重排行的时候这种格子会留着上一格的底色（空行里冒出一小块灰 / 蓝）
    style = dict(style or {})
    style.setdefault("fill", "#ffffff")
    return {"value": value, "style": style, "merge": None, "binding": binding}


def tok(code):
    assert code in FIELD, code
    return "{{%s}}" % code


def bind(code, **extra):
    f = FIELD[code]
    b = {"type": "field", "fieldCode": code, "fieldLabel": f["label"], "fieldType": f["type"]}
    b.update(extra)
    return b


def image_bind(code, layout="row"):
    return bind(code, imageConfig={"maxWidthPercent": 100, "maxHeightPx": 9999, "objectFit": "contain",
                                   "objectPosition": "50% 50%", "layout": layout})


class Sheet:
    """主网格。put() 同时写 merges 和各格的 merge 标记（两处都要写，只写一边预览会错位）。"""

    def __init__(self):
        self.cells, self.row_heights, self.merges = [], [], []

    def row(self, height):
        self.cells.append([_cell() for _ in COLS])
        self.row_heights.append(int(height))
        return len(self.cells) - 1

    def put(self, r, c, value="", style=None, binding=None, colspan=1, rowspan=1):
        self.cells[r][c] = _cell(value, style, binding)
        if rowspan > 1 or colspan > 1:
            self.cells[r][c]["merge"] = {"rows": rowspan, "cols": colspan}
            for rr in range(r, r + rowspan):
                for cc in range(c, c + colspan):
                    if (rr, cc) != (r, c):
                        child = _cell()
                        child["merge"] = {"parent": "%d:%d" % (r, c)}
                        self.cells[rr][cc] = child
            self.merges.append({"r1": r, "c1": c, "r2": r + rowspan - 1, "c2": c + colspan - 1})

    # ---- 常用的几种行 ----
    def rule(self, bands):
        """一行横线（20 px 高）。bands 见 rule_png()。"""
        r = self.row(RULE_H)
        self.put(r, 0, "", {}, {"type": "static_image", "dataUrl": rule_png(bands), "fileName": "rule.png",
                                "imageConfig": {"maxWidthPercent": 100, "maxHeightPx": 9999, "objectFit": "fill",
                                                "objectPosition": "center"}}, colspan=N)

    def gap(self):
        """空一行，固定 20 px。"""
        self.row(RULE_H)

    def text(self, value, style, height, col=0, colspan=N):
        r = self.row(height)
        self.put(r, col, value, style, colspan=colspan)
        return r

    def pair(self, left, right, label_style, value_style, height=30, overrides=None):
        """一行两组：标签 2 列 + 值 4 列。left / right 是字段 code，或 (标签, 字段 code)。"""
        r = self.row(height)
        for col, item in ((0, left), (6, right)):
            if item is None:
                self.put(r, col, "", label_style, colspan=2)
                self.put(r, col + 2, "", value_style, colspan=4)
                continue
            label, code = item if isinstance(item, tuple) else (FIELD[item]["label"], item)
            self.put(r, col, label, label_style, colspan=2)
            vs = dict(value_style)
            vs.update((overrides or {}).get(code, {}))
            self.put(r, col + 2, "{{%s}}" % FIELD[code]["label"], vs, bind(code), colspan=4)
        return r

    def wide(self, item, label_style, value_style, height=30, image=False, layout="row"):
        """一整行：标签 2 列 + 值 10 列。"""
        label, code = item if isinstance(item, tuple) else (FIELD[item]["label"], item)
        r = self.row(height)
        self.put(r, 0, label, label_style, colspan=2)
        if image:
            self.put(r, 2, "{{%s}}" % FIELD[code]["label"],
                     {"align": "center", "vAlign": "middle", "border": dict(ALL), "borderWidth": 1},
                     image_bind(code, layout), colspan=10)
        else:
            self.put(r, 2, "{{%s}}" % FIELD[code]["label"], dict(value_style, vAlign="top"), bind(code), colspan=10)
        return r


def _footer_cell(text, align):
    return _cell(text, {"fontFamily": SONG, "fontSize": 9, "color": GREY_TEXT, "align": align, "vAlign": "middle"})


def _wrap(sheet, footer_left, watermark=None):
    return {
        "cells": sheet.cells, "rowHeights": sheet.row_heights, "colWidths": list(COLS), "merges": sheet.merges,
        "printOptions": {
            "backgroundEnabled": True, "watermarkEnabled": bool(watermark),
            "watermarkText": watermark or "内部资料", "watermarkOpacity": 88, "watermarkAngle": -30,
            "heightMode": "fixed", "repeatHeader": False, "printPurpose": "document",
        },
        "paper": {"type": "A4", "orientation": "portrait", "margins": dict(MARGINS), "zoom": 1},
        "repeatRows": [], "subformRegions": [],
        "pageFooter": {
            "enabled": True, "height": 15,
            "cells": [[_footer_cell(footer_left, "left"),
                       _footer_cell("编号：%s" % tok("hazard_no"), "center"),
                       _footer_cell("第 {{当前页码}} 页 / 共 {{总页数}} 页", "right")]],
            "rowHeights": [32], "colWidths": [1, 1, 1], "merges": [], "excludeFirstPage": False,
        },
    }


# 文书（通知书、回执）用的样式：宋体表格 + 仿宋正文
LABEL = {"fontFamily": SONG, "fontSize": 11, "bold": True, "fill": GREY_FILL, "color": INK,
         "align": "center", "vAlign": "middle", "wrap": True, "border": dict(ALL), "borderWidth": 1}
VALUE = {"fontFamily": SONG, "fontSize": 11, "color": INK, "align": "left", "vAlign": "middle",
         "wrap": True, "border": dict(ALL), "borderWidth": 1}
BODY = {"fontFamily": FANG, "fontSize": 12, "color": INK, "align": "left", "vAlign": "middle", "wrap": True}
RISK = {"risk_level": {"bold": True, "color": RED}}


def _red_head(s, org, title):
    s.text(org, {"fontFamily": SONG, "fontSize": 15, "bold": True, "color": RED, "align": "center",
                 "vAlign": "bottom"}, 32)
    s.text(title, {"fontFamily": HEI, "fontSize": 24, "bold": True, "color": RED, "align": "center",
                   "vAlign": "middle"}, 50)
    s.rule([(6, 3, RED), (11, 1, RED)])          # 上粗下细的文武线


def _sign_block(s, rows, height=36):
    """带框的签字栏，标签 3 列 + 内容 3 列。rows: [(左标签, 左内容, 右标签, 右内容)]"""
    blank = dict(VALUE, fontFamily=FANG)
    for l1, v1, l2, v2 in rows:
        r = s.row(height)
        s.put(r, 0, l1, LABEL, colspan=3)
        s.put(r, 3, v1, blank, colspan=3)
        s.put(r, 6, l2, LABEL, colspan=3)
        s.put(r, 9, v2, blank, colspan=3)


def _issuer(s, org, dept):
    """落款：单位、部门（盖章）和日期，靠右。上面留白靠第一行写高、文字贴底。"""
    r1 = s.row(38)
    s.put(r1, 6, "%s　%s（盖章）" % (org, dept), dict(BODY, align="center", vAlign="bottom"), colspan=6)
    r2 = s.row(24)
    s.put(r2, 6, "{{打印日期}}", dict(BODY, align="center"),
          {"type": "system", "systemKey": "print_date", "label": "打印日期"}, colspan=6)


DATE_BLANK = "　　　年　　月　　日"       # 值格 3 列（约 170 px）里放得下一行
NOTE = {"fontFamily": SONG, "fontSize": 9, "color": GREY_TEXT, "align": "left", "vAlign": "bottom", "wrap": True}


def build_notice(org, dept="安全管理部门"):
    """《事故隐患整改通知书》：红头、编号、告知正文、隐患信息表、现场照片、整改要求、签发签收栏。"""
    s = Sheet()
    _red_head(s, org, "事故隐患整改通知书")
    # 正文高约 1001 px，下面各行写的高度合计 966 px，留 35 px 给描述、依据多出来的行；再长就到第二页
    r = s.row(28)
    s.put(r, 0, "签发部门：%s" % dept, dict(BODY, fontSize=11), colspan=6)
    s.put(r, 6, "编号：%s" % tok("hazard_no"), dict(BODY, fontSize=11, align="right"), colspan=6)

    s.text("%s：" % tok("rectifier"), dict(BODY, bold=True), 28)
    s.text("　　%s，经 %s 上报并经现场核实，你（部门）责任范围内的“%s · %s”存在下列事故隐患，风险等级为【%s】。"
           "依据《中华人民共和国安全生产法》第四十一条和本单位事故隐患排查治理制度，现将有关事项通知如下，请严格落实。"
           % (tok("report_time"), tok("reporter"), tok("area"), tok("location"), tok("risk_level")),
           dict(BODY, vAlign="top"), 100)

    s.pair("hazard_no", "risk_level", LABEL, VALUE, 28, overrides=RISK)
    s.pair("area", "category", LABEL, VALUE, 28)
    s.pair("reporter", "report_time", LABEL, VALUE, 28)
    s.pair(("整改责任人", "rectifier"), ("整改期限", "rectify_deadline"), LABEL, VALUE, 28,
           overrides={"rectify_deadline": {"bold": True}})
    s.pair("verifier", "verify_deadline", LABEL, VALUE, 28)
    s.wide("location", LABEL, VALUE, 28)
    s.wide("description", LABEL, VALUE, 50)
    s.wide(("违反的规定", "legal_basis"), LABEL, VALUE, 28)
    s.wide("photos", LABEL, VALUE, 116, image=True)
    s.wide(("整改要求", "assign_remark"), LABEL, VALUE, 36)

    s.text("　　一、你（部门）应当在整改期限内完成整改；整改期间必须采取警戒、隔离、停用等临时管控措施，防止事故发生。\n"
           "　　二、整改完成后，请在系统内如实填写整改措施并上传整改后照片，由验证人 %s 于 %s 前到现场验证。\n"
           "　　三、逾期未整改或者整改不合格的，按本单位安全生产奖惩制度处理；因整改不力导致事故的，依法依规追究责任。\n"
           "　　四、对本通知书有异议的，请在收到之日起 1 个工作日内向%s提出。"
           % (tok("verifier"), tok("verify_deadline"), dept),
           dict(BODY, fontSize=10.5, vAlign="middle"), 158)

    _sign_block(s, [("签发人（签字）", "", "签收人（签字）", ""),
                    ("签发日期", DATE_BLANK, "签收日期", DATE_BLANK)])
    _issuer(s, org, dept)
    s.text("注：本通知书一式两份，签发部门、整改责任人（部门）各执一份；整改完成后凭《事故隐患整改回执暨验证意见书》销号。",
           NOTE, 28)
    return _wrap(s, "事故隐患整改通知书")


def build_receipt(org, dept="安全管理部门"):
    """《事故隐患整改回执暨验证意见书》：整改情况、整改前后照片并排、验证意见、签字栏。"""
    s = Sheet()
    _red_head(s, org, "事故隐患整改回执暨验证意见书")
    # 各行写的高度合计 962 px，正文高约 1001 px
    r = s.row(28)
    s.put(r, 0, "报送：%s" % dept, dict(BODY, fontSize=11), colspan=6)
    s.put(r, 6, "编号：%s" % tok("hazard_no"), dict(BODY, fontSize=11, align="right"), colspan=6)
    s.text("　　你部门签发的编号 %s《事故隐患整改通知书》已收悉。我（部门）已按要求对“%s · %s”存在的事故隐患组织整改，"
           "现将整改情况报告如下，请予验证。" % (tok("hazard_no"), tok("area"), tok("location")),
           dict(BODY, vAlign="top"), 78)

    head = dict(LABEL, fill=PALE_BLUE, align="left", fontFamily=HEI)
    s.text("　一、隐患情况", head, 28)
    s.pair("category", "risk_level", LABEL, VALUE, 28, overrides=RISK)
    s.pair("reporter", "report_time", LABEL, VALUE, 28)
    s.wide("description", LABEL, VALUE, 46)

    s.text("　二、整改情况", head, 28)
    s.pair(("整改责任人", "rectifier"), ("整改期限", "rectify_deadline"), LABEL, VALUE, 28)
    s.pair("rectify_finished_at", ("金额（元）", "rectify_amount"), LABEL, VALUE, 28)
    s.wide("rectify_measures", LABEL, VALUE, 62)
    s.wide(("备注", "rectify_remark"), LABEL, VALUE, 28)

    s.text("　三、整改前后对比", head, 28)
    r = s.row(26)
    s.put(r, 0, "整改前", LABEL, colspan=6)
    s.put(r, 6, "整改后", LABEL, colspan=6)
    r = s.row(164)
    photo = {"align": "center", "vAlign": "middle", "border": dict(ALL), "borderWidth": 1}
    s.put(r, 0, "{{现场照片}}", photo, image_bind("photos"), colspan=6)
    s.put(r, 6, "{{整改后照片}}", photo, image_bind("rectify_photos"), colspan=6)

    s.text("　四、验证意见", head, 28)
    s.pair("verifier", "verify_time", LABEL, VALUE, 28)
    s.pair("verify_result", ("验证期限", "verify_deadline"), LABEL, VALUE, 28,
           overrides={"verify_result": {"bold": True}})
    s.wide("verify_opinion", LABEL, VALUE, 50)

    _sign_block(s, [("整改责任人（签字）", "", "验证人（签字）", ""),
                    ("日期", DATE_BLANK, "日期", DATE_BLANK)])
    s.text("注：本回执与《事故隐患整改通知书》配套使用，验证合格并经复核后隐患销号；验证不合格的，退回重新整改。",
           NOTE, 28)
    return _wrap(s, "事故隐患整改回执暨验证意见书")      # 页脚左格只有三分之一宽，再带单位名就放不下了


def build_report(org, dept="安全管理部门"):
    """《事故隐患治理闭环报告》：一患一档，按上报 → 分派 → 整改 → 验证 → 复核的顺序成章。"""
    s = Sheet()
    label = dict(LABEL, fill=PALE_BLUE)
    value = dict(VALUE)
    sect = {"fontFamily": HEI, "fontSize": 12, "bold": True, "color": "#ffffff", "fill": NAVY,
            "align": "left", "vAlign": "middle"}

    # 报告头
    r = s.row(30)
    s.put(r, 0, org, {"fontFamily": HEI, "fontSize": 11, "color": NAVY, "align": "left", "vAlign": "bottom"},
          colspan=7)
    s.put(r, 7, "安全生产 · 隐患排查治理", {"fontFamily": SONG, "fontSize": 10, "color": GREY_TEXT,
                                     "align": "right", "vAlign": "bottom"}, colspan=5)
    s.rule([(3, 3, NAVY), (8, 1, NAVY)])
    s.text("事故隐患治理闭环报告", {"fontFamily": HEI, "fontSize": 24, "bold": True, "color": NAVY,
                              "align": "center", "vAlign": "bottom"}, 58)
    s.text("（一患一档 · 上报—分派—整改—验证—复核）", {"fontFamily": KAI, "fontSize": 11, "color": GREY_TEXT,
                                             "align": "center", "vAlign": "top"}, 26)

    # 行高按“前三章（概况、分派、整改，连整改后照片）正好排满第一页”定的：合计约 990 px，正文高 1001 px。
    # 描述、措施写得长，整改后照片那一行会整行挪到第二页，不会被切开。
    # 摘要条：四个关键值
    r = s.row(24)
    cap = {"fontFamily": SONG, "fontSize": 9, "color": GREY_TEXT, "fill": PALE_BLUE, "align": "center",
           "vAlign": "bottom"}
    for i, text in enumerate(("隐患编号", "风险等级", "验证结论", "复核结论")):
        s.put(r, i * 3, text, cap, colspan=3)
    r = s.row(36)
    big = {"fontFamily": HEI, "fontSize": 14, "bold": True, "color": NAVY, "fill": PALE_BLUE,
           "align": "center", "vAlign": "top"}
    for i, code in enumerate(("hazard_no", "risk_level", "verify_result", "review_result")):
        st = dict(big, color=RED) if code == "risk_level" else dict(big)
        s.put(r, i * 3, "{{%s}}" % FIELD[code]["label"], st, bind(code), colspan=3)
    s.gap()

    s.text("　一、隐患概况", sect, 28)
    s.pair("source", "category", label, value, 28)
    s.pair("area", ("隐患位置", "location"), label, value, 28)
    s.pair("reporter", "report_dept", label, value, 28)
    s.pair("report_time", "risk_level", label, value, 28, overrides=RISK)
    s.wide("description", label, value, 48)
    s.wide("legal_basis", label, value, 28)
    s.wide("suggestion", label, value, 28)
    s.wide("photos", label, value, 112, image=True)
    s.gap()

    s.text("　二、责任分派", sect, 28)
    s.pair(("整改责任人", "rectifier"), "rectify_deadline", label, value, 28)
    s.pair("verifier", "verify_deadline", label, value, 28)
    s.wide("assign_remark", label, value, 28)
    s.gap()

    s.text("　三、整改实施", sect, 28)
    s.pair("rectify_finished_at", ("金额（元）", "rectify_amount"), label, value, 28)
    s.wide("rectify_measures", label, value, 60)
    s.wide("rectify_remark", label, value, 28)
    s.wide("rectify_photos", label, value, 112, image=True)
    s.gap()

    s.text("　四、验证情况", sect, 28)
    s.pair("verifier", "verify_time", label, value, 28)
    s.wide("verify_result", label, dict(value, bold=True), 28)
    s.wide("verify_opinion", label, value, 48)
    s.wide("verify_photos", label, value, 112, image=True)
    s.gap()

    s.text("　五、复核与关闭", sect, 28)
    s.pair("reviewer", "review_time", label, value, 28)
    s.wide("review_result", label, dict(value, bold=True), 28)
    s.wide("review_opinion", label, value, 48)
    s.gap()

    s.text("　六、签字确认", sect, 28)
    r = s.row(26)
    for i, text in enumerate(("整改责任人", "验证人", "复核人", "安全负责人")):
        s.put(r, i * 3, text, label, colspan=3)
    r = s.row(58)
    for i in range(4):
        s.put(r, i * 3, "", value, colspan=3)
    s.text("说明：本报告由系统按隐患记录生成，各环节内容以责任人在系统中的填报为准；签字栏由相关人员手签后随安全生产档案保存。",
           dict(NOTE, vAlign="middle"), 34)
    r = s.row(26)
    s.put(r, 0, "编制部门：%s" % dept, {"fontFamily": SONG, "fontSize": 10, "color": INK, "align": "left",
                                    "vAlign": "middle"}, colspan=6)
    s.put(r, 6, "生成日期：${printDate}", {"fontFamily": SONG, "fontSize": 10, "color": INK, "align": "right",
                                      "vAlign": "middle"}, colspan=6)
    return _wrap(s, "事故隐患治理闭环报告")


TEMPLATES = [
    ("notice", "事故隐患整改通知书", build_notice),
    ("receipt", "事故隐患整改回执暨验证意见书", build_receipt),
    ("report", "事故隐患治理闭环报告（一患一档）", build_report),
]


def check(data):
    """照前端 template-data-validate.ts 的规则自检，再看纸面宽度。"""
    cells, row_heights, col_widths = data["cells"], data["rowHeights"], data["colWidths"]
    rows, cols = len(cells), len(col_widths)
    assert 0 < rows <= 50 and 0 < cols <= 20, "行列超限：%d x %d" % (rows, cols)
    assert len(row_heights) == rows and all(len(row) == cols for row in cells), "行高 / 列数对不上"
    covered = {}
    for m in data["merges"]:
        assert 0 <= m["r1"] <= m["r2"] < rows and 0 <= m["c1"] <= m["c2"] < cols, "合并区越界"
        assert cells[m["r1"]][m["c1"]]["merge"] == {"rows": m["r2"] - m["r1"] + 1, "cols": m["c2"] - m["c1"] + 1}
        for r in range(m["r1"], m["r2"] + 1):
            for c in range(m["c1"], m["c2"] + 1):
                assert (r, c) not in covered, "合并区交叉 %d:%d" % (r, c)
                covered[(r, c)] = m
    for row in cells:
        for cell in row:
            b = cell["binding"]
            if b and b["type"] == "field":
                assert b["fieldCode"] in FIELD, b["fieldCode"]
    paper, mg = data["paper"], data["paper"]["margins"]
    page_w = (210 - mg["left"] - mg["right"]) * MM_TO_PX
    page_h = (297 - mg["top"] - mg["bottom"]) * MM_TO_PX
    assert sum(col_widths) <= page_w + 0.5, "列宽合计超过可打印宽度"
    return {"rows": rows, "cols": cols, "merges": len(data["merges"]), "height_px": sum(row_heights),
            "page_height_px": round(page_h), "kb": round(len(json.dumps(data, ensure_ascii=False).encode()) / 1024)}


if __name__ == "__main__":
    for key, name, fn in TEMPLATES:
        print(key, name, check(fn("示例单位")))
