#!/usr/bin/env python3
"""教程流程示意图：DIAGRAMS 里一张图一段文字，生成 img/d-*.png。只在 macOS 上用（sips 渲染 SVG）。改文字后重跑即可。
内容必须与 kb/*.json 对应条目一致；条目改了要同步改这里。"""
import html, subprocess, tempfile
from pathlib import Path

OUT = Path(__file__).resolve().parent / "img"
BLUE, GREEN, ORANGE, RED, GRAY = ("#eef1ff", "#4d6bfe"), ("#e5f6ee", "#12875a"), ("#fff3df", "#b36b00"), ("#fdecec", "#c03536"), ("#f3f5f9", "#7c8494")

# 名称: (标题, [(颜色, 标题, 说明)], 底部提示)
DIAGRAMS = {
    "d-stock": ("库存不能自动扣减，用「出入库单 + 定时汇总」代替", [
        (BLUE, "领用申请", "流程表单，主管审批"), (BLUE, "自动生成出库单", "栏目配置「生成规则」，流程通过时"), (GREEN, "数据工厂", "入库合计 − 出库合计"), (GREEN, "看板显示当前库存", "按定时刷新，不是实时")],
        "缺货时系统不会拦住提交，要在审批节点让仓库核对后再同意。"),
    "d-qr-report": ("扫码报修：一张码对应一张填报表单", [
        (BLUE, "发布报修表单", "设备、故障描述、拍照"), (BLUE, "建入口码", "基础设置 → 二维码设置，扫码行为选「表单编辑」"), (GREEN, "打印贴到现场", "预览后下载"), (GREEN, "员工扫码填报", "需要先登录")],
        "码不会自动带出是哪台设备，要放一个「选择设备」字段。没有账号的人扫码填不了。"),
    "d-extend": ("给客户延期：两个人才能完成", [
        (BLUE, "客户中心 → 企业详情", "打开「运维」页签"), (BLUE, "发起「延期订阅」", "填天数 1–366 和原因"), (ORANGE, "输入 6 位动态码", "身份验证器 App"), (ORANGE, "另一位员工复核", "「待复核运维单」里通过"), (GREEN, "立即生效", "在当前到期日上顺延，版本不变")],
        "发起人不能自己复核。"),
    "d-approval": ("一条审批流由这些环节组成", [
        (BLUE, "发起", "员工提交流程表单"), (BLUE, "审批节点", "部门负责人、指定成员、角色等"), (ORANGE, "条件分支", "比如金额不同走不同的人"), (BLUE, "抄送", "只看，不用处理"), (GREEN, "结束", "可以自动生成下一张单据")],
        "「退回」默认没开，要在节点的「按钮属性」里启用；「拒绝」会直接结束流程。"),
    "d-ai-build": ("用一句话生成系统", [
        (BLUE, "首页写需求", "写清业务、谁用、要审批什么"), (BLUE, "回答 AI 的问题", "不确定就选带「建议」的"), (BLUE, "确认目录", "几张表单、看板"), (ORANGE, "等待生成", "表单、审批、打印、看板"), (GREEN, "发布到系统", "可以勾选生成演示数据")],
        "生成要用算力点，规模越大用得越多。"),
    "d-import": ("用 Excel 导入数据（只支持普通表单）", [
        (BLUE, "点「导入」", "在表单列表上方"), (BLUE, "下载导入模板", "照「填写说明」整理"), (BLUE, "上传并核对", "每一列对应到哪个字段"), (BLUE, "选查重字段", "遇到重复怎么处理"), (GREEN, "预览并确认导入", "失败的行可下载错误报告")],
        "一次最多 5000 行。子表、附件、图片不能导入，流程表单没有导入。"),
    "d-permission": ("员工看不到数据，按这个顺序查", [
        (BLUE, "系统授权", "组织权限 → 系统管理，在不在「已授权人员」"), (BLUE, "表单权限", "「发布表单」的权限成员里有没有他"), (GREEN, "数据范围", "仅添加、本人、本部门还是全部"), (GRAY, "列表筛选", "有没有残留的搜索条件")],
        "多数情况是漏了其中一步。改完让他刷新页面或重新登录。"),
    "d-datafactory": ("数据工厂：先取数，再加工，最后给看板用", [
        (BLUE, "取数", "表单、外部数据库"), (BLUE, "加工", "合并、汇总、算公式、筛选"), (ORANGE, "发布并定时", "到点重算"), (GREEN, "输出结果表", "给看板和报表用")],
        "结果不能写回原来的表单。"),
    "d-transfer": ("对公转账买套餐", [
        (BLUE, "生成转账单", "费用中心选「对公转账」"), (ORANGE, "找客服要收款账户", "页面上目前不显示账户"), (BLUE, "转账并上传回单", "附言填转账单号"), (ORANGE, "平台财务审核", "「财务审核 → 对公转账」确认入账"), (GREEN, "余额入账", "再回「订单与账单」点「去支付」")],
        "收款账户还没配置，配置好之前都要先联系客服。"),
}


def wrap(text, n):
    return [text[i:i + n] for i in range(0, len(text), n)][:3]


def svg(title, boxes, note):
    per = len(boxes) if len(boxes) <= 5 else 4
    w, gap, pad = 1280, 44, 40
    bw = (w - pad * 2 - gap * (per - 1)) / per
    h = 330
    o = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{w}" height="{h}" font-family="PingFang SC"><rect width="{w}" height="{h}" fill="#fff"/>',
         f'<text x="{pad}" y="58" font-size="28" font-weight="600" fill="#1f2430">{html.escape(title)}</text>']
    for i, ((bg, fg), t, sub) in enumerate(boxes):
        x, y = pad + i * (bw + gap), 96
        o.append(f'<rect x="{x:.0f}" y="{y}" width="{bw:.0f}" height="150" rx="14" fill="{bg}" stroke="{fg}" stroke-width="1.5"/>')
        o.append(f'<text x="{x + 18:.0f}" y="{y + 34}" font-size="17" fill="{fg}">第 {i + 1} 步</text>' if "顺序" not in title else f'<text x="{x + 18:.0f}" y="{y + 34}" font-size="17" fill="{fg}">第 {i + 1} 查</text>')
        for j, line in enumerate(wrap(t, int((bw - 30) // 21))[:2]):
            o.append(f'<text x="{x + 18:.0f}" y="{y + 64 + j * 26}" font-size="21" font-weight="600" fill="#1f2430">{html.escape(line)}</text>')
        base = y + 64 + min(2, len(wrap(t, int((bw - 30) // 21)))) * 26
        for j, line in enumerate(wrap(sub, int((bw - 30) // 16.5))[:2]):
            o.append(f'<text x="{x + 18:.0f}" y="{base + 2 + j * 22}" font-size="16" fill="#596074">{html.escape(line)}</text>')
        if i < len(boxes) - 1:
            ax = x + bw + 8
            o.append(f'<path d="M{ax:.0f} {y + 75} h{gap - 20} m-9 -8 l9 8 l-9 8" fill="none" stroke="#9aa1b5" stroke-width="2.5"/>')
    o.append(f'<text x="{pad}" y="292" font-size="19" fill="#596074">{html.escape(note)}</text></svg>')
    return "".join(o)


if __name__ == "__main__":
    OUT.mkdir(exist_ok=True)
    for name, (title, boxes, note) in DIAGRAMS.items():
        with tempfile.NamedTemporaryFile("w", suffix=".svg", encoding="utf-8") as f:
            f.write(svg(title, boxes, note)); f.flush()
            subprocess.run(["sips", "-s", "format", "png", f.name, "--out", str(OUT / f"{name}.png")], check=True, capture_output=True)
        print(name)
