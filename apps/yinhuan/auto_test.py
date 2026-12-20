# -*- coding: utf-8 -*-
"""单据生成 · 自动触发在 5174 上的实测脚本（临时表单建在系统 4 里，测完 clean 全删；系统 5 不碰）。

  python auto_test.py setup     建分组「〔测试〕自动生成」+ 三张临时流程表单（上报 / 整改 / 检查）+ 审批流 + 四条规则并启用
  python auto_test.py chain     主线：上报（发起人自动通过）→ 整改 → 检查（不通过）→ 整改 → 检查（通过）→ 不再生成
  python auto_test.py require   必须有值的字段空着 → 没成并说明原因 → 补上 → 重试 → 生成
  python auto_test.py reject    「被拒绝时」的规则：检查单被拒绝 → 生成上报单；整改单被拒绝（没有这种规则）→ 什么都不生成
  python auto_test.py revoke    整改单发起后撤回 → 什么都不生成
  python auto_test.py pause     手工占住 worker 的锁以后流程通过，放开以后补上（配合 %TEMP%\\jdy2-docgen-hold.sh）
  python auto_test.py links     审批详情里的「关联单据」接口（带 approval_instance_id）
  python auto_test.py look      看四条规则各自「自动生成记录」
  python auto_test.py clean     结束在办流程、删测试单据、删规则、删三张表单和分组

三张表单的字段：title 标题 / handler 整改人 / checker 检查人 / verdict 检查结论（只在检查单上）。
规则：A 上报→整改（通过时；整改人必须有值；以上报人名义）
      B 整改→检查（通过时；检查人必须有值；以整改人名义）
      C 检查→整改（通过时，且检查结论 = 不通过；以检查人名义）—— 带条件的回头路
      D 检查→上报（被拒绝时；以检查单创建人名义）
"""
import sys
import time

from common import call, client, load_state, save_state, say
from form_def import Builder

c, st = client(), load_state()
SID = st["system_id"]
ME = st["admin_member"]
T = st.setdefault("auto_test", {})
RESULTS = []


def check(name, ok, detail=""):
    RESULTS.append((name, bool(ok)))
    say(("  PASS  " if ok else "  FAIL  ") + name, detail if detail != "" else "")
    return ok


def api(method, path, body=None, query=None, allow=()):
    return call(c, method, "/docgen" + path, body, query=query, system_id=SID, allow=allow)


# ---------------------------------------------------------------- 搭建

def schema(title, with_verdict=False):
    b = Builder()
    b.text("title", "标题", max_len=100, span="full", required=True)
    b.member("handler", "整改人")
    b.member("checker", "检查人")
    if with_verdict:
        b.select("verdict", "检查结论", ["通过", "不通过"])
    b.text("note", "备注", max_len=200, span="full")
    return {
        "formSchema": {"title": title, "layoutMode": "double", "hiddenFieldPolicy": "recompute_on_hidden",
                       "frontendCache": False, "buttonConfig": {"submit": True, "draft": True},
                       "externalStyle": "default", "frontendEvents": "default", "fieldCodeSeq": len(b.fields)},
        "fieldSchema": b.fields,
        "runtimeState": {"selectedFieldId": None, "visibleFieldCount": len(b.fields)},
    }


def source(mode, members=None, field="", label="", strategy="any"):
    return {"mode": mode, "members": members or [], "roles": [], "memberFieldId": field, "memberFieldLabel": label,
            "memberFieldMulti": False, "deptLeaderLevel": 1, "strategy": strategy}


def buttons(reject):
    return [
        {"key": "approve", "name": "同意", "label": "通过", "enabled": True},
        {"key": "reject", "name": "拒绝", "label": "拒绝", "enabled": reject},
        {"key": "transfer", "name": "转交", "label": "转交", "enabled": False, "candidates": []},
        {"key": "addSign", "name": "加签", "label": "加签", "enabled": False, "candidates": []},
        {"key": "rollback", "name": "退回", "label": "退回", "enabled": False, "scope": "prev", "resumeMode": "restart",
         "commentRequired": True},
    ]


def flow_start():
    """起头用的单节点流程：审批人 = 发起人自己，并且「发起人本人」自动通过 → 一提交流程就办结。"""
    return {"nodes": [{
        "id": "appr_self", "type": "approval", "name": "提交即通过",
        "approver": source("initiator"), "cc": source("member"), "fields": [],
        "buttons": buttons(False),
        "advanced": {"autoApprove": ["initiator"], "emptyPolicy": "pause", "emptyPolicyMembers": []},
        "signature": {"enabled": False, "required": False},
    }], "settings": {"revokeRule": "none"}}


def flow_handle(field, label, editable):
    """办理用的单节点流程：审批人取表单里的成员字段，没填转给管理员。"""
    return {"nodes": [{
        "id": "appr_handle", "type": "approval", "name": "办理",
        "approver": source("memberField", field=field, label=label, strategy="all"), "cc": source("member"),
        "fields": [{"fieldId": f, "label": l, "visibility": "editable"} for f, l in editable],
        "buttons": buttons(True),
        "advanced": {"autoApprove": [], "emptyPolicy": "toMember", "emptyPolicyMembers": [ME]},
        "signature": {"enabled": False, "required": False},
    }], "settings": {"revokeRule": "before_approve"}}


FORMS = (
    ("report", "〔测试〕上报", False, lambda: flow_start()),
    ("rectify", "〔测试〕整改", False, lambda: flow_handle("handler", "整改人", [("note", "备注")])),
    ("check", "〔测试〕检查", True, lambda: flow_handle("checker", "检查人", [("verdict", "检查结论"), ("note", "备注")])),
)


def setup():
    if not T.get("group"):
        _, data = call(c, "POST", f"/system-apps/{SID}/columns", {"node_type": "group", "name": "〔测试〕自动生成"})
        T["group"] = data["id"]
        save_state(st)
    for key, name, verdict, flow in FORMS:
        f = T.setdefault(key, {})
        if not f.get("col"):
            _, data = call(c, "POST", f"/system-apps/{SID}/columns",
                           {"node_type": "flow_form", "name": name, "parent_id": T["group"]})
            f["col"] = data["id"]
            save_state(st)
        if not f.get("def"):
            _, data = call(c, "POST", "/forms/designer/definitions",
                           {"system_id": SID, "column_id": f["col"], "schema": schema(name, verdict), "form_key": "at_" + key},
                           system_id=SID)
            f["def"] = data["id"]
            save_state(st)
        if not f.get("published"):
            scopes = [{"name": "全员", "data_scope": "manage_own", "member_scope": "all", "sort_order": 0},
                      {"name": "管理员", "data_scope": "manage_all", "member_scope": "custom",
                       "iam_user_ids": [int(ME["id"])], "sort_order": 1}]
            call(c, "PUT", f"/system-apps/{SID}/columns/{f['col']}/publish", {"definition_id": f["def"], "scopes": scopes})
            f["published"] = True
            save_state(st)
        if not f.get("flow"):
            _, data = call(c, "POST", "/approval-flows", {"system_id": SID, "column_id": f["col"], "flow": flow()})
            _, en = call(c, "POST", f"/approval-flows/{data['id']}/enable", {"system_id": SID})
            f["flow"] = data["id"]
            save_state(st)
        say(key, f)
    rules()


def mapping(*fields):
    return [{"target": x, "source": {"kind": "root", "field": x}} for x in fields]


def rule_bodies():
    col = lambda k: T[k]["col"]
    base = {"source_system_id": SID, "target_system_id": SID, "split_mode": "record", "source_subform_id": None}
    cfg = lambda **kw: {"manual": {"enabled": False}, "submit_mode": "submit", "max_items": 50, "lock_target": False, **kw}
    return {
        "A": {**base, "name": "〔测试〕上报后生成整改单", "source_column_id": col("report"), "target_column_id": col("rectify"),
              "config": cfg(mappings=mapping("title", "handler", "checker"), auto={"enabled": True, "on": "approved"},
                            require=["handler"], actor={"mode": "source_creator"})},
        "B": {**base, "name": "〔测试〕整改完成后生成检查单", "source_column_id": col("rectify"), "target_column_id": col("check"),
              "config": cfg(mappings=mapping("title", "handler", "checker"), auto={"enabled": True, "on": "approved"},
                            require=["checker"], actor={"mode": "field", "field": "handler"})},
        "C": {**base, "name": "〔测试〕检查不通过退回整改", "source_column_id": col("check"), "target_column_id": col("rectify"),
              "config": cfg(mappings=mapping("title", "handler", "checker"), auto={"enabled": True, "on": "approved"},
                            conditions=[{"field": "verdict", "op": "eq", "value": "不通过"}],
                            actor={"mode": "field", "field": "checker"})},
        "D": {**base, "name": "〔测试〕检查被拒绝退回上报", "source_column_id": col("check"), "target_column_id": col("report"),
              "config": cfg(mappings=mapping("title"), auto={"enabled": True, "on": "rejected"},
                            actor={"mode": "source_creator"})},
    }


def rules():
    R = T.setdefault("rules", {})
    bodies = rule_bodies()
    # 先验一条：不带条件的回头路（检查 → 整改，通过时，没有条件）启用时应该被拒绝
    for key, body in bodies.items():
        if R.get(key):
            continue
        status, out = api("POST", "/rules", body, allow=(409, 422))
        if status >= 400:
            say("rule", key, "save failed", status, out)
            return
        R[key] = out["rule"]["id"]
        save_state(st)
    for key in bodies:
        status, out = api("POST", f"/rules/{R[key]}/enable", {}, allow=(409, 422))
        rule = out.get("rule", {}) if isinstance(out, dict) else {}
        say("rule", key, R[key], "enable", status, rule.get("status"), "auto_since", rule.get("auto_since"),
            out if status >= 400 else "")
    if not T.get("cycle_checked"):
        # 把 C 的条件拿掉再保存：成了「整改 ⇄ 检查」不带条件的圈，应该 422
        _, cur = api("GET", f"/rules/{R['C']}")
        body = {**bodies["C"], "version": cur["rule"]["version"]}
        body["config"] = {**body["config"], "conditions": []}
        status, out = api("PUT", f"/rules/{R['C']}", body, allow=(409, 422))
        check("不带条件的回头路保存时被拒绝", status == 422, f"{status} {out.get('message') if isinstance(out, dict) else out}")
        T["cycle_checked"] = True
        save_state(st)


# ---------------------------------------------------------------- 动作

def ctx(key):
    return {"definition_id": T[key]["def"], "system_id": SID, "column_id": T[key]["col"]}


def create(key, values):
    _, data = call(c, "POST", "/forms/instances", {**ctx(key), "submit_mode": "submit", "root_values": values},
                   system_id=SID)
    rid = data["mongo_instance_id"]
    T.setdefault("records", []).append([key, rid])
    save_state(st)
    return rid


def detail(key, rid):
    status, data = call(c, "GET", "/forms/instances/detail", query={**ctx(key), "mongo_instance_id": rid}, system_id=SID,
                        allow=(403, 404))
    return data if status == 200 else None


def patch(key, rid, values):
    status, data = call(c, "PATCH", "/forms/instances", {**ctx(key), "mongo_instance_id": rid, "root_values": values},
                        system_id=SID, allow=(403, 409, 422))
    return status, data


def flow_state(rid):
    """这张单据最新的审批实例（网关没开 instance-state，从「我发起的」里找；测试里发起人都是我）。"""
    _, data = call(c, "GET", "/approval-runtime/instances/mine", query={"system_id": SID, "status": "all"})
    for item in data.get("items", []):          # 新的在前
        if item.get("form_instance_id") == rid:
            return {**item, "instance_id": item.get("id")}
    return {}


def todo_of(rid):
    _, data = call(c, "GET", "/approval-runtime/tasks/mine", query={"system_id": SID, "status": "pending", "page": 1})
    for t in data.get("items", []):
        if t.get("form_instance_id") == rid:
            return t
    return None


def act(rid, action, comment="自动触发实测"):
    t = None
    for _ in range(10):
        t = todo_of(rid)
        if t:
            break
        time.sleep(1)
    if not t:
        say("    no pending todo for", rid)
        return None
    _, data = call(c, "POST", f"/approval-runtime/tasks/{t['id']}/actions",
                   {"system_id": SID, "action": action, "comment": comment})
    return data


def triggers(rule_key):
    _, out = api("GET", f"/rules/{T['rules'][rule_key]}/triggers", query={"limit": 100})
    return out


def wait_trigger(rule_key, rid, timeout=90, settle=("done", "skipped", "failed")):
    """等这张来源单据在这条规则下的触发有了结局。返回 (那一条, 用了多少秒)；一直没有返回 (None, 秒)。"""
    t0 = time.time()
    last = None
    while time.time() - t0 < timeout:
        for item in triggers(rule_key).get("items", []):
            if item["record_id"] == rid:
                last = item
                if item["status"] in settle:
                    return item, time.time() - t0
        time.sleep(2)
    return last, time.time() - t0


def no_trigger(rule_key, rid, wait=20):
    time.sleep(wait)
    return not [i for i in triggers(rule_key).get("items", []) if i["record_id"] == rid]


def remember(key, ids):
    for rid in ids:
        if [key, rid] not in T.setdefault("records", []):
            T["records"].append([key, rid])
    save_state(st)


def stamp():
    return time.strftime("%H%M%S")


# ---------------------------------------------------------------- 场景

def chain():
    say("== 主线")
    title = "〔测试〕主线 " + stamp()
    t0 = time.time()
    r1 = create("report", {"title": title, "handler": ME, "checker": ME})
    fs = flow_state(r1)
    say("  report", r1, "flow", {k: fs.get(k) for k in ("instance_id", "status", "current_node_name")})
    check("上报单一提交流程就办结（审批人 = 发起人 + 发起人自动通过）", fs.get("status") == "approved", fs.get("status"))
    tr, secs = wait_trigger("A", r1)
    ok = check("A：上报通过 → 自动生成整改单", tr and tr["status"] == "done" and len(tr["targets"]) == 1,
               f"{tr and tr['status']} {tr and tr.get('reason')} 提交后 {time.time() - t0:.0f} 秒")
    if not ok:
        return
    z1 = tr["targets"][0]
    remember("rectify", [z1])
    d = detail("rectify", z1)
    rv = d.get("root_values") or {}
    check("整改单带过来了标题、整改人、检查人", rv.get("title") == title and (rv.get("handler") or {}).get("id") in (ME["id"], int(ME["id"]))
          and (rv.get("checker") or {}).get("id") in (ME["id"], int(ME["id"])), {k: rv.get(k) for k in ("title", "handler", "checker")})
    fz = flow_state(z1)
    check("整改单已提交、流程在办", fz.get("status") == "running", f"{d.get('status')} / {fz.get('status')} created_by {d.get('created_by')}")

    act(z1, "approve")
    tr, secs = wait_trigger("B", z1)
    ok = check("B：整改通过 → 自动生成检查单", tr and tr["status"] == "done" and len(tr["targets"]) == 1,
               f"{tr and tr['status']} {tr and tr.get('reason')} {secs:.0f} 秒")
    if not ok:
        return
    k1 = tr["targets"][0]
    remember("check", [k1])

    s, _ = patch("check", k1, {"verdict": "不通过"})
    v = (detail("check", k1).get("root_values") or {}).get("verdict")
    check("检查人在办理环节填了结论「不通过」", v == "不通过", f"patch {s} verdict {v}")
    act(k1, "approve")
    tr, secs = wait_trigger("C", k1)
    ok = check("C：检查通过且结论 = 不通过 → 回头生成新的整改单", tr and tr["status"] == "done" and len(tr["targets"]) == 1,
               f"{tr and tr['status']} {tr and tr.get('reason')} {secs:.0f} 秒")
    if not ok:
        return
    z2 = tr["targets"][0]
    remember("rectify", [z2])
    check("回头路生成的是一张新的整改单", z2 != z1, z2)

    act(z2, "approve")
    tr, secs = wait_trigger("B", z2)
    ok = check("B：第二张整改单通过 → 第二张检查单", tr and tr["status"] == "done" and len(tr["targets"]) == 1,
               f"{tr and tr['status']} {tr and tr.get('reason')} {secs:.0f} 秒")
    if not ok:
        return
    k2 = tr["targets"][0]
    remember("check", [k2])
    patch("check", k2, {"verdict": "通过"})
    act(k2, "approve")
    tr, secs = wait_trigger("C", k2)
    check("C：结论 = 通过 → 不生成，记一条「不满足生成条件」", tr and tr["status"] == "skipped" and not tr["targets"],
          f"{tr and tr['status']} {tr and tr.get('reason')}")

    _, up = api("GET", "/links", query={"system_id": SID, "column_id": T["check"]["col"], "record_id": k2})
    chain_up = []
    node = up
    say("  links of last check:", {"up": [(x.get("column_name"), x.get("record_id")) for x in up.get("up", [])],
                                    "down": len(up.get("down", []))})
    check("最后一张检查单能上查到第二张整改单", [x for x in up.get("up", []) if x.get("record_id") == z2], "")
    T["chain"] = {"report": r1, "rectify": [z1, z2], "check": [k1, k2]}
    save_state(st)


def require():
    say("== 必须有值的字段空着")
    r = create("report", {"title": "〔测试〕没填整改人 " + stamp(), "checker": ME})
    tr, secs = wait_trigger("A", r)
    ok = check("整改人空着 → 没成，原因说得清", tr and tr["status"] == "failed" and not tr["targets"] and tr.get("can_retry"),
               f"{tr and tr['status']}：{tr and tr.get('reason')}")
    if not ok:
        return
    s, out = patch("report", r, {"handler": ME})
    h = (detail("report", r).get("root_values") or {}).get("handler")
    say("  patch handler", s, "now", h)
    if not h:
        say("  流程办结以后这个字段改不了（平台的规矩），重试这一步没法在这张单上验；看重试接口本身")
    s, out = api("POST", f"/triggers/{tr['id']}/retry", {}, allow=(409, 422))
    check("重试接口受理", s == 200, f"{s} {out}")
    tr2, secs = wait_trigger("A", r)
    if h:
        ok = check("补上整改人后重试 → 生成", tr2 and tr2["status"] == "done" and len(tr2["targets"]) == 1,
                   f"{tr2 and tr2['status']} {tr2 and tr2.get('reason')} {secs:.0f} 秒")
        if ok:
            remember("rectify", tr2["targets"])
    else:
        check("没补上时重试 → 还是没成，原因不变", tr2 and tr2["status"] == "failed", f"{tr2 and tr2.get('reason')}")
    s, out = api("POST", f"/triggers/{tr['id']}/retry", {}, allow=(409, 422))
    check("已经成了的再点重试 → 409", (s == 409) if h else (s == 200), f"{s} {out.get('message') if isinstance(out, dict) else out}")


def reject():
    say("== 被拒绝时")
    r = create("report", {"title": "〔测试〕拒绝 " + stamp(), "handler": ME, "checker": ME})
    tr, _ = wait_trigger("A", r)
    if not check("先生成整改单", tr and tr["status"] == "done", f"{tr and tr['status']} {tr and tr.get('reason')}"):
        return
    z = tr["targets"][0]
    remember("rectify", [z])
    act(z, "approve")
    tr, _ = wait_trigger("B", z)
    if not check("再生成检查单", tr and tr["status"] == "done", f"{tr and tr['status']} {tr and tr.get('reason')}"):
        return
    k = tr["targets"][0]
    remember("check", [k])
    act(k, "reject", "实测：拒绝")
    say("  check flow", flow_state(k).get("status"))
    tr, secs = wait_trigger("D", k)
    ok = check("D：检查单被拒绝 → 生成上报单", tr and tr["status"] == "done" and len(tr["targets"]) == 1 and tr["flow_status"] == "rejected",
               f"{tr and tr['status']} {tr and tr.get('reason')} {secs:.0f} 秒")
    check("C（通过时）对被拒绝的检查单不触发", not [i for i in triggers("C").get("items", []) if i["record_id"] == k], "")
    if ok:
        r2 = tr["targets"][0]
        remember("report", [r2])
        fs = flow_state(r2)
        check("生成的上报单自己也是提交即通过", fs.get("status") == "approved", fs.get("status"))
        tr, _ = wait_trigger("A", r2)
        check("它接着触发 A，但整改人没带过来 → 没成并说明原因（链不会悄悄断）",
              tr and tr["status"] == "failed", f"{tr and tr['status']}：{tr and tr.get('reason')}")

    # 整改单被拒绝：没有「整改被拒绝时」的规则，什么都不生成
    r3 = create("report", {"title": "〔测试〕整改被拒绝 " + stamp(), "handler": ME, "checker": ME})
    tr, _ = wait_trigger("A", r3)
    if tr and tr["status"] == "done":
        z3 = tr["targets"][0]
        remember("rectify", [z3])
        act(z3, "reject", "实测：拒绝")
        say("  rectify flow", flow_state(z3).get("status"))
        check("整改单被拒绝 → B（通过时）不触发", no_trigger("B", z3), "")


def revoke():
    say("== 撤回")
    r = create("report", {"title": "〔测试〕撤回 " + stamp(), "handler": ME, "checker": ME})
    tr, _ = wait_trigger("A", r)
    if not check("先生成整改单", tr and tr["status"] == "done", f"{tr and tr['status']} {tr and tr.get('reason')}"):
        return
    z = tr["targets"][0]
    remember("rectify", [z])
    fs = flow_state(z)
    iid = fs.get("instance_id") or fs.get("id")
    s, out = call(c, "POST", f"/approval-runtime/instances/{iid}/revoke", {"system_id": SID, "comment": "实测：撤回"},
                  allow=(403, 409, 422))
    say("  revoke", s, out, "→", flow_state(z).get("status"))
    if check("整改单撤回成功", s == 200 and flow_state(z).get("status") == "revoked", ""):
        check("撤回 → B 不触发", no_trigger("B", z), "")


def pause():
    """先在服务器上占住 worker 的锁（%TEMP%\\jdy2-docgen-hold.sh，占 150 秒），再跑这个。"""
    say("== worker 停着的时候流程通过")
    r = create("report", {"title": "〔测试〕停着 " + stamp(), "handler": ME, "checker": ME})
    t0 = time.time()
    tr, secs = wait_trigger("A", r, timeout=45)
    check("worker 停着：45 秒里没有生成", tr is None or tr["status"] in ("pending", "queued"), f"{tr and tr['status']}")
    tr, secs = wait_trigger("A", r, timeout=240)
    ok = check("worker 放开以后补上了", tr and tr["status"] == "done" and len(tr["targets"]) == 1,
               f"{tr and tr['status']} {tr and tr.get('reason')}，流程办结后 {time.time() - t0:.0f} 秒")
    if ok:
        remember("rectify", tr["targets"])


def links():
    say("== 审批详情里的关联单据")
    ch = T.get("chain")
    if not ch:
        say("  先跑 chain")
        return
    z2 = ch["rectify"][1]
    fs = flow_state(z2)
    iid = fs.get("instance_id") or fs.get("id")
    q = {"system_id": SID, "column_id": T["rectify"]["col"], "record_id": z2}
    _, a = api("GET", "/links", query={**q, "approval_instance_id": iid})
    say("  with approval_instance_id", iid, {"up": [(x.get("column_name"), x.get("record_title"), x.get("record_id")) for x in a.get("up", [])],
                                            "down": [(x.get("column_name"), x.get("record_id")) for x in a.get("down", [])],
                                            "hidden": {k: a.get(k) for k in a if "hidden" in k}})
    check("第二张整改单：上面是第一张检查单，下面是第二张检查单",
          [x for x in a.get("up", []) if x.get("record_id") == ch["check"][0]]
          and [x for x in a.get("down", []) if x.get("record_id") == ch["check"][1]], "")
    s, b = api("GET", "/links", query={**q, "approval_instance_id": 99999999}, allow=(403, 404, 422))
    check("审批实例号乱写：管理员凭表单权限照常看得到，不报错", s == 200 and len(b.get("up", [])) == len(a.get("up", [])), s)
    s, b = api("GET", "/links", query={"system_id": SID, "column_id": T["rectify"]["col"], "record_id": "0123456789abcdef01234567",
                                       "approval_instance_id": iid}, allow=(403, 404, 422))
    check("记录号和审批实例对不上：什么都不给", s != 200 or (not b.get("up") and not b.get("down")), f"{s}")


def look():
    for key in ("A", "B", "C", "D"):
        out = triggers(key)
        say("== rule", key, T["rules"][key], out["rule"]["name"], "failed_count", out.get("failed_count"))
        for i in out.get("items", []):
            say("   ", i["id"], i["status"], i["flow_status"], i["ended_at"], "|", i["record_title"], "→", len(i["targets"]), "张",
                "|", i.get("reason") or "")


def clean():
    # 1 先停规则（停了就不会再生成新的），等在排的任务做完
    for key, rid in list(T.get("rules", {}).items()):
        s, _ = api("POST", f"/rules/{rid}/disable", {}, allow=(404, 409, 422))
        say("rule", key, rid, "disable", s)
    time.sleep(8)
    # 2 三张表单里的记录全删（先把在办的流程结束）
    for key in ("check", "rectify", "report"):
        f = T.get(key) or {}
        if not f.get("def"):
            continue
        _, out = call(c, "POST", "/forms/instances/query",
                      {**ctx(key), "page": 1, "per_page": 200, "field_ids": ["title"]}, system_id=SID)
        rows = out.get("data") or out.get("items") or out.get("rows") or []
        if isinstance(rows, dict):
            rows = rows.get("data") or rows.get("items") or []
        ids = {r.get("mongo_instance_id") or r.get("_id") for r in rows} | {rid for k, rid in T.get("records", []) if k == key}
        for rid in sorted(x for x in ids if x):
            t = todo_of(rid)
            if t:
                try:
                    call(c, "POST", f"/approval-runtime/tasks/{t['id']}/actions",
                         {"system_id": SID, "action": "reject", "comment": "测试数据，结束流程"})
                except Exception as e:
                    say("  act failed", e)
            s, _ = call(c, "DELETE", "/forms/instances", {**ctx(key), "mongo_instance_id": rid}, system_id=SID,
                        allow=(404, 409, 422))
            say("  deleted", key, rid, s)
    T["records"] = []
    save_state(st)
    # 3 删规则
    for key, rid in list(T.get("rules", {}).items()):
        s, out = api("DELETE", f"/rules/{rid}", allow=(404, 409, 422))
        say("rule", key, rid, "delete", s, out if s >= 400 else "")
        if s in (200, 204, 404):
            T["rules"].pop(key)
            save_state(st)
    # 4 删表单栏目和分组
    for key in ("check", "rectify", "report"):
        f = T.get(key) or {}
        if f.get("col"):
            s, out = call(c, "DELETE", f"/system-apps/{SID}/columns/{f['col']}", allow=(404, 409, 422))
            say("column", key, f["col"], "delete", s, out if s >= 400 else "")
            if s in (200, 204, 404):
                T.pop(key)
                save_state(st)
    if T.get("group") and not any(T.get(k) for k in ("check", "rectify", "report")):
        s, out = call(c, "DELETE", f"/system-apps/{SID}/columns/{T['group']}", allow=(404, 409, 422))
        say("group", T["group"], "delete", s, out if s >= 400 else "")
        if s in (200, 204, 404):
            st.pop("auto_test", None)
            save_state(st)


if __name__ == "__main__":
    cmds = {"setup": setup, "chain": chain, "require": require, "reject": reject, "revoke": revoke, "pause": pause,
            "links": links, "look": look, "clean": clean}
    for name in sys.argv[1:] or ["look"]:
        cmds[name]()
    if RESULTS:
        bad = [n for n, ok in RESULTS if not ok]
        say(f"\n{len(RESULTS) - len(bad)} / {len(RESULTS)} 通过" + ("；没过的：" + "；".join(bad) if bad else ""))
