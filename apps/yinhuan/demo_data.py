# -*- coding: utf-8 -*-
"""演示数据：十来条隐患，停在不同的环节，给看板、打印模板看效果用。

    python demo_data.py          建（已经建过的按「隐患位置」跳过）
    python demo_data.py --list   看已建的
    python demo_data.py --purge  删掉本脚本建的全部演示数据

位置都以「〔演示〕」开头，方便认。照片是 demo_photos.py 画的示意图。
人员只有当前登录的这一个成员时，整改人、验证人、复核人都是他。
"""
import os
import sys

from common import HERE, call, client, load_state, save_state, say
from runtime import Hazard

TAG = "〔演示〕"

# (位置, 区域, 类别, 等级, 来源, 上报时间, 描述, 建议, 依据, 照片, 整改期限, 验证期限, 走到哪一步)
#   stage: report 待分派 / assign 待整改 / rectify 待验证 / verify 待复核 / close 已关闭 / reject 驳回后待整改
ROWS = [
    ("2 号车间东侧配电箱", "配电房", "电气安全", "较大", "员工随手拍", "2026-11-18 09:12:00",
     "配电箱门敞开未上锁，箱内积尘较多，箱体下方堆放 3 个纸箱，存在触电和火灾风险。",
     "清理箱内积尘，移走下方可燃物，箱门上锁并张贴警示标识。",
     "《用电安全导则》GB/T 13869；本单位电气安全管理制度。",
     "power", "2026-11-21", "2026-11-24", "close"),
    ("成品仓库北侧疏散通道", "仓库", "消防安全", "重大", "日常巡查", "2026-11-20 14:35:00",
     "疏散通道被整托货物和手推车完全堵塞，安全出口无法正常开启。",
     "立即清空通道，地面划黄色禁止占用线，纳入每日班前检查。",
     "《中华人民共和国消防法》第二十八条：任何单位、个人不得占用、堵塞、封闭疏散通道、安全出口。",
     "exit", "2026-11-21", "2026-11-22", "close"),
    ("机修车间气瓶暂存点", "生产车间", "气瓶安全", "较大", "专项检查", "2026-11-25 10:05:00",
     "氧气瓶与乙炔瓶混放，间距不足 5 米，其中 1 只气瓶倾倒未固定，无防倾倒装置。",
     "分区存放并加装防倾倒链，空瓶实瓶分开，补齐瓶帽和防震圈。",
     "《气瓶安全技术规程》TSG 23 关于气瓶存放的要求；本单位《危险作业管理规定》。",
     "cylinder", "2026-11-28", "2026-12-01", "verify"),
    ("1 号车间冲压线 3 号机", "生产车间", "机械安全", "重大", "员工随手拍", "2026-11-27 08:40:00",
     "冲床光电保护装置被人为短接，双手启动按钮中有一只失效，操作工单手操作。",
     "立即停机，恢复光电保护和双手按钮，对班组开展警示教育。",
     "《机械安全 防护装置 固定式和活动式防护装置的设计与制造一般要求》GB/T 8196。",
     None, "2026-11-28", "2026-11-29", "rectify"),
    ("办公楼三层茶水间", "办公室", "电气安全", "一般", "员工随手拍", "2026-11-28 16:20:00",
     "插线板串接使用，同时接入电水壶、微波炉、咖啡机，线体发热。",
     "增设墙面插座，禁止插线板串接，大功率电器单独回路。", "", None, "2026-12-01", "2026-12-04", "reject"),
    ("食堂后厨燃气灶间", "食堂", "燃气安全", "较大", "日常巡查", "2026-11-30 11:10:00",
     "燃气报警器电源被拔，连接软管超过 2 米且有龟裂。",
     "恢复报警器供电并测试联动切断，更换金属波纹软管。",
     "《城镇燃气管理条例》；《燃气工程项目规范》GB 55009。", None, "2026-12-02", "2026-12-05", "assign"),
    ("宿舍楼 B 栋二层走廊", "宿舍", "消防安全", "一般", "员工随手拍", "2026-12-01 20:15:00",
     "走廊灭火器压力指针在红区，检查卡 3 个月未填写；电动自行车电池在走廊充电。",
     "更换灭火器并恢复月检，电池集中到室外充电棚充电。", "", None, "2026-12-04", "2026-12-07", "assign"),
    ("原料仓库 2 号货架", "仓库", "其他安全", "一般", "管理员代报", "2026-12-02 09:30:00",
     "货架立柱被叉车撞击变形，未设置防撞护栏，上层货物超出限高线。",
     "更换变形立柱，加装防撞护栏，上层货物降至限高线以下。", "", None, "2026-12-05", "2026-12-08", "report"),
    ("危化品暂存间", "仓库", "危险化学品安全", "重大", "专项检查", "2026-12-02 15:00:00",
     "酸碱类化学品同柜存放，无二次围堰，安全技术说明书缺失，洗眼器无水。",
     "分类分柜存放，配置防泄漏托盘，补齐说明书并上墙，修复洗眼器。",
     "《危险化学品安全管理条例》第二十四条；《危险化学品仓库储存通则》GB 15603。",
     None, "2026-12-03", "2026-12-04", "report"),
    ("3 号车间屋面检修平台", "生产车间", "高处作业安全", "较大", "日常巡查", "2026-12-03 08:50:00",
     "检修平台一侧护栏缺失约 2 米，临边无警示，平台上存放杂物。",
     "补装护栏和踢脚板，清理平台，未整改前上锁禁止进入。",
     "《固定式钢梯及平台安全要求 第 3 部分：工业防护栏杆及钢平台》GB 4053.3。",
     None, "2026-12-06", "2026-12-09", "report"),
]

MEASURES = {
    "power": "1. 清理配电箱内积尘并紧固接线端子；2. 移走箱体下方纸箱，箱前 1.2 米范围划黄线禁止堆物；"
             "3. 箱门加装挂锁，钥匙由当班电工保管；4. 张贴“当心触电”标识，纳入电工日巡检表。",
    "exit": "1. 当班清空通道内全部货物和手推车；2. 地面划黄色禁止占用线并喷“消防通道 禁止占用”；"
            "3. 通道检查写入仓库班前会和日巡检；4. 对责任班组通报并考核。",
    "cylinder": "1. 氧气、乙炔分区存放，间距大于 5 米；2. 加装固定支架和防倾倒链；"
                "3. 补齐瓶帽、防震圈，空瓶实瓶分区挂牌；4. 对动火作业人员重新交底。",
    None: "已按整改要求逐项落实，现场已恢复安全状态，并对相关人员进行了安全教育。",
}


def _photos(h, key, when):
    if not key:
        return []
    path = os.path.join(HERE, "demo", "%s-%s.jpg" % (key, when))
    return [h.upload(path)] if os.path.exists(path) else []


def _todo(h, mongo_id):
    for t in h.todos().get("items", []):
        if t.get("form_instance_id") == mongo_id:
            return t
    return None


def _handled(h, st, location, mongo_id):
    """这条记录的审批里已经办完几步。审批实例号头一次用时按表单记录号找出来，记在 state 里。"""
    ids = st.setdefault("demo_approvals", {})
    if location not in ids:
        known = set(ids.values())
        for iid in range(1, 400):
            if iid in known:
                continue
            try:
                inst = h.instance(iid)
            except Exception:
                break
            if inst.get("form_instance_id") == mongo_id:
                ids[location] = iid
                save_state(st)
                break
        else:
            return 0
        if location not in ids:
            return 0
    inst = h.instance(ids[location])
    return sum(1 for t in inst.get("tasks") or []
               if t.get("task_type") == "approve" and t.get("status") == "done" and t.get("action"))


def _day(text, plus=0, hm=""):
    """'2026-11-21' 往后挪几天（演示数据都在同一个月内，不跨月进位用 datetime 算）。"""
    import datetime
    d = datetime.date.fromisoformat(text[:10]) + datetime.timedelta(days=plus)
    return d.isoformat() + ((" " + hm) if hm else "")


def create_all():
    c = client()
    h = Hazard(c)
    st = load_state()
    done = st.setdefault("demo_records", {})
    me = h.me
    _, depts = call(c, "GET", "/org/depts/tree", allow=(404,))
    dept_items = ((depts or {}).get("items") or []) if isinstance(depts, dict) else []
    dept = {"id": str(dept_items[0]["id"]), "name": dept_items[0]["name"]} if dept_items else None

    for (loc, area, cat, risk, source, rtime, desc, sug, basis, photo, d_rect, d_ver, stage) in ROWS:
        location = TAG + loc
        if location not in done:
            values = {
                "source": source, "reporter": me, "report_time": rtime, "area": area, "location": location,
                "category": cat, "risk_level": risk, "description": desc, "suggestion": sug, "legal_basis": basis,
                "photos": _photos(h, photo, "before"), "rectify_deadline": d_rect, "verify_deadline": d_ver,
            }
            if dept:
                values["report_dept"] = dept
            res = h.create(values)
            done[location] = res["mongo_instance_id"]
            appr = ((res.get("approval") or {}).get("instance") or {}).get("id")
            if appr:
                st.setdefault("demo_approvals", {})[location] = appr
            save_state(st)
            say("新建", location, done[location], "→", stage)
        mid = done[location]

        # 这条要走的步骤（值用函数现算：图片到了那一步才上传）
        assign = ("appr_assign", lambda: {
            "rectifier": me, "verifier": me, "rectify_deadline": d_rect, "verify_deadline": d_ver,
            "assign_remark": "按整改建议逐项落实，整改期间采取临时管控措施，完成后上传整改后照片。"},
            "approve", "已分派，请按期整改。")
        rectify = ("appr_rectify", lambda: {
            "rectify_measures": MEASURES.get(photo, MEASURES[None]),
            "rectify_finished_at": _day(d_rect, -1, "16:30"),
            "rectify_amount": {"power": 380, "exit": 0, "cylinder": 1260}.get(photo, 500),
            "rectify_photos": _photos(h, photo, "after"), "rectify_remark": ""},
            "approve", "整改完成，请验证。")
        verify_no = ("appr_verify", lambda: {
            "verify_result": "不合格", "verify_time": _day(d_rect, 0, "10:00"),
            "verify_opinion": "插线板仍在串接使用，墙面插座尚未增设，请重新整改。",
            "rectify_deadline": _day(d_rect, 3)},
            "rollback", "插线板仍在串接使用，墙面插座尚未增设，请重新整改。")
        verify_ok = ("appr_verify", lambda: {
            "verify_result": "合格", "verify_time": _day(d_rect, 0, "10:00"),
            "verify_opinion": "整改符合安全要求，现场情况核实已消除，验证通过。",
            "verify_photos": _photos(h, photo, "after")},
            "approve", "验证通过。")
        review = ("appr_review", lambda: {
            "review_result": "通过", "reviewer": me, "review_time": _day(d_rect, 0, "15:00"),
            "review_opinion": "整改措施落实到位，验证资料齐全，同意关闭。"},
            "approve", "复核通过，同意关闭。")
        steps = {"report": [], "assign": [assign], "rectify": [assign, rectify],
                 "reject": [assign, rectify, verify_no], "verify": [assign, rectify, verify_ok],
                 "close": [assign, rectify, verify_ok, review]}[stage]

        # 已经办过几步，以审批记录为准（中途断过也接得上）
        n = _handled(h, st, location, mid)
        while n < len(steps):
            node, make, action, comment = steps[n]
            task = _todo(h, mid)
            if not task or task["node_id"] != node:
                say("   ! ", location, "当前在", (task or {}).get("node_id"), "，预期", node, "，这条先放下")
                break
            h.patch(mid, make())
            h.act(task["id"], action, comment)
            n += 1
            say("   ", location, "·", task["node_name"], action)


def purge():
    c = client()
    h = Hazard(c)
    st = load_state()
    done = st.get("demo_records", {})
    for location, mid in list(done.items()):
        try:
            call(c, "DELETE", "/forms/instances", {**h.ctx, "mongo_instance_id": mid}, system_id=h.sid)
            say("已删", location)
            done.pop(location)
        except Exception as e:  # 审批中的记录可能删不掉：留在清单里，报出来
            say("没删掉", location, mid, e)
        save_state(st)


if __name__ == "__main__":
    if "--purge" in sys.argv:
        purge()
    elif "--list" in sys.argv:
        for k, v in load_state().get("demo_records", {}).items():
            say(v, k)
    else:
        create_all()
