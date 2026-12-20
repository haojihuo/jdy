# -*- coding: utf-8 -*-
"""消息推送的实测工具：建一条测试隐患、在分派环节填字段、删掉。位置都以「〔测试〕」开头，测完要删。

    python msg_test.py new <说明> [风险等级] [键=值 …]     新建并提交（键=值 是额外的表单字段，如 rectify_deadline=2026-12-05）
    python msg_test.py patch <记录号> 键=值 …              改字段（成员字段写 me），不办理
    python msg_test.py assign <记录号> 键=值 …             在「待分派」环节填整改人、验证人和给的字段，然后同意
    python msg_test.py show <记录号>                       看几个关键字段和当前待办
    python msg_test.py close <记录号>                      把这张单的审批结束掉（退回到待分派再「不予受理」），删之前做
    python msg_test.py del <记录号>                        删掉（删单据不会结束审批，也不会取消已排的日期提醒）
    python msg_test.py task <分钟> / deltask               临时的「到点发送」测试任务：建 / 删
    python msg_test.py list                               还没删的测试记录

建的记录号记在 state.json 的 msg_test_records 里，删掉后从里面去掉。
"""
import sys

from common import call, client, load_state, save_state, say
from messages import now_beijing
from runtime import Hazard

TAG = "〔测试〕消息推送"


def _pairs(args, me):
    out = {}
    for a in args:
        k, v = a.split("=", 1)
        out[k] = me if v == "me" else v
    return out


def _todo(h, mongo_id):
    for t in h.todos().get("items", []):
        if t.get("form_instance_id") == mongo_id:
            return t
    return None


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else "list"
    st = load_state()
    recs = st.setdefault("msg_test_records", {})
    if cmd == "list":
        for k, v in recs.items():
            say(k, v)
        say("共", len(recs), "条")
        return
    h = Hazard(client())
    me = h.me
    if cmd == "new":
        note = sys.argv[2]
        rest = sys.argv[3:]
        risk = rest.pop(0) if rest and "=" not in rest[0] else "一般"
        values = {
            "source": "管理员代报", "reporter": me, "report_time": now_beijing().strftime("%Y-%m-%d %H:%M:%S"),
            "area": "其他区域", "location": "%s·%s" % (TAG, note), "category": "其他安全", "risk_level": risk,
            "description": "消息推送实测用的单据，测完删除。", "photos": [],
        }
        values.update(_pairs(rest, me))
        res = h.create(values)
        mid = res["mongo_instance_id"]
        recs[mid] = values["location"]
        save_state(st)
        say("新建", mid, values["location"], risk)
    elif cmd in ("patch", "assign"):
        mid = sys.argv[2]
        values = _pairs(sys.argv[3:], me)
        if cmd == "assign":
            task = _todo(h, mid)
            if not task or task["node_id"] != "appr_assign":
                say("当前不在待分派：", (task or {}).get("node_id"))
                sys.exit(1)
            values = {"rectifier": me, "verifier": me, **values}
        h.patch(mid, values)
        say("已改", mid, values)
        if cmd == "assign":
            res = h.act(task["id"], "approve", "实测：已分派。")
            inst = res.get("instance", res) if isinstance(res, dict) else {}
            say("待分派 · 同意 → 状态", inst.get("status"), "当前节点", inst.get("current_node_id"))
    elif cmd == "show":
        mid = sys.argv[2]
        root = h.detail(mid).get("root_values", {})
        for k in ("hazard_no", "location", "risk_level", "reporter", "rectifier", "verifier",
                  "rectify_deadline", "verify_deadline"):
            say("%-18s %s" % (k, root.get(k)))
        task = _todo(h, mid)
        say("待办：", (task or {}).get("node_id"), (task or {}).get("node_name"))
    elif cmd == "task":
        # 临时任务：验证期限那天 0 点之后 N 分钟发给验证人，用来在几分钟内看到一次「到点发送」。测完用 deltask 删。
        import messages
        # 「+4」= 从现在起 4 分钟后（按北京时间今天 0 点起算的分钟数），配合 verify_deadline=今天 用
        arg = sys.argv[2]
        now = now_beijing()
        minutes = now.hour * 60 + now.minute + int(arg[1:]) if arg.startswith("+") else int(arg)
        say("偏移", minutes, "分钟；北京时间今天", now.strftime("%Y-%m-%d"), "现在", now.strftime("%H:%M:%S"))
        t = {"key": "test_timer", "kind": "form", "title": "〔测试〕到点发送",
             "fields": [("verifier", "验证人")],
             "date": ("verify_deadline", "验证期限"), "offset": ("after", minutes, "minute"),
             "content": "〔测试〕到点发送：隐患 {{hazard_no}}（{{location}}），验证期限 {{verify_deadline}}，验证人 {{verifier}}。",
             "vars": {"hazard_no": "隐患编号", "location": "隐患位置", "verify_deadline": "验证期限",
                      "verifier": "验证人"}}
        body = messages.task_body(st, t, me["name"])
        status, data = messages.crontab(h.c, "addcompanymessage", body)
        say("addcompanymessage", status, data)
        tid = str((messages._unwrap(data) or {}).get("id") if isinstance(messages._unwrap(data), dict) else "")
        if not tid:
            tid = str(next(r["id"] for r in messages.tasks(h.c) if r.get("title") == body["title"]))
        st.setdefault("msg_test_tasks", []).append(tid)
        save_state(st)
        messages._enable(h.c, "test_timer", tid)
    elif cmd == "deltask":
        import messages
        for tid in list(st.get("msg_test_tasks", [])):
            status, data = messages.crontab(h.c, "delcompanymessage", {"id": tid})
            say("delcompanymessage", tid, status, data)
            if status == 200:
                st["msg_test_tasks"].remove(tid)
                save_state(st)
    elif cmd == "del":
        mid = sys.argv[2]
        call(h.c, "DELETE", "/forms/instances", {**h.ctx, "mongo_instance_id": mid}, system_id=h.sid)
        recs.pop(mid, None)
        save_state(st)
        say("已删", mid)
    elif cmd == "close":
        # 删单据不会结束它的审批：待办还留在审批中心。这里把这张单的审批走到头——
        # 不在待分派的先一步步退回，到待分派后点「不予受理」（拒绝 = 整单终止）。最好在删单据之前做。
        mid = sys.argv[2]
        for _ in range(6):
            task = _todo(h, mid)
            if not task:
                say("没有待办了", mid)
                break
            action = "reject" if task["node_id"] == "appr_assign" else "rollback"
            res = h.act(task["id"], action, "实测单据，结束审批。")
            inst = res.get("instance", res) if isinstance(res, dict) else {}
            say(task["node_name"], "·", action, "→ 状态", inst.get("status"), "当前节点", inst.get("current_node_id"))
    else:
        say(__doc__)


if __name__ == "__main__":
    main()
