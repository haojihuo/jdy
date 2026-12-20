# -*- coding: utf-8 -*-
"""隐患随手拍安全管理系统 · 搭建入口。

用法（在本目录下，先设好 JDY_MOBILE / JDY_PASSWORD / JDY_COMPANY_ID）：
    python build.py base        系统、栏目、表单定义、发布、审批流
    python build.py snap        「随手拍记录」表单（单据生成的来源单）
    python build.py print       三套打印模板
    python build.py flows       数据工厂数据流
    python build.py dashboard   仪表盘
    python build.py messages    消息推送任务（消息中心）
    python build.py status      看 state.json 里记了什么

每一步都先看 state.json：建过的不重建。改了定义想重新下发，带 --force。
只改了表单字段、审批流没变的：python build.py base --force --keep-flow（审批流不新开版本，在办的单据不受影响）。
"""
import sys

import approval_def
import form_def
from common import SYSTEM_NAME, call, client, load_state, save_state, say, write_json

FORCE = "--force" in sys.argv
KEEP_FLOW = "--keep-flow" in sys.argv      # base --force 时只重新下发表单定义，审批流不动（不新开版本）


def _column(c, st, key, sid, node_type, name, parent=None):
    if st.get(key):
        return st[key]
    body = {"node_type": node_type, "name": name}
    if parent:
        body["parent_id"] = parent
    _, data = call(c, "POST", f"/system-apps/{sid}/columns", body)
    st[key] = data["id"]
    save_state(st)
    say("column", name, "→", st[key])
    return st[key]


def step_base():
    c, st = client(), load_state()

    # 1 系统
    if not st.get("system_id"):
        _, apps = call(c, "GET", "/system-apps")
        same = [a for a in apps if a.get("name") == SYSTEM_NAME]
        if same:
            st["system_id"] = same[0]["id"]
        else:
            _, data = call(c, "POST", "/system-apps", {"name": SYSTEM_NAME})
            st["system_id"] = data["id"]
        save_state(st)
    sid = st["system_id"]
    say("system_id", sid)

    # 2 栏目
    g_main = _column(c, st, "group_main", sid, "group", "隐患治理")
    col_form = _column(c, st, "col_hazard", sid, "flow_form", "隐患上报与治理", g_main)
    g_stat = _column(c, st, "group_stat", sid, "group", "统计分析")
    _column(c, st, "col_dashboard", sid, "dashboard", "隐患治理看板", g_stat)

    # 3 表单定义
    schema = form_def.build()
    write_json("form-definition.json", schema)
    if FORCE or not st.get("definition_id"):
        _, data = call(c, "POST", "/forms/designer/definitions",
                       {"system_id": sid, "column_id": col_form, "schema": schema, "form_key": "hazard"},
                       system_id=sid)
        st["definition_id"] = data["id"]
        st.pop("published_definition_id", None)
        save_state(st)
    say("definition_id", st["definition_id"])

    # 4 发布：全员能上报、看自己的；安全管理员管全部
    if st.get("published_definition_id") != st["definition_id"]:
        _, me = call(c, "GET", "/auth/me")
        _, members = call(c, "GET", "/org/members", query={"page": 1, "page_size": 200}, allow=(404,))
        items = (members or {}).get("items") or []
        mine = [m for m in items if m.get("user_id") == me.get("user_id")]
        st["admin_member"] = {"id": str(mine[0]["id"]), "name": mine[0]["display_name"]} if mine else \
            {"id": str(me["user_id"]), "name": me.get("display_name") or ""}
        # 指定成员的发布范围只能从「系统访问成员」里选，先把安全管理员加进去（已有的成员保留）
        _, acc = call(c, "GET", f"/system-apps/{sid}/access-members")
        have = [int(m.get("iam_user_id") or m.get("id")) for m in (acc or {}).get("items") or []]
        want = sorted(set(have) | {int(st["admin_member"]["id"])})
        if want != sorted(have):
            call(c, "PUT", f"/system-apps/{sid}/access-members", {"iam_user_ids": want})
        scopes = [
            {"name": "全员上报", "data_scope": "manage_own", "member_scope": "all", "sort_order": 0},
            {"name": "安全管理员", "data_scope": "manage_all", "member_scope": "custom",
             "iam_user_ids": [int(st["admin_member"]["id"])], "sort_order": 1},
        ]
        _, pub = call(c, "PUT", f"/system-apps/{sid}/columns/{col_form}/publish",
                      {"definition_id": st["definition_id"], "scopes": scopes})
        st["published_definition_id"] = st["definition_id"]
        save_state(st)
        say("published", (pub or {}).get("id") if isinstance(pub, dict) else pub)

    # 5 审批流
    labels = {f["id"]: f["label"] for f in schema["fieldSchema"]}
    admins = [st["admin_member"]]
    flow = approval_def.build(labels, admins, admins)
    write_json("approval-flow.json", flow)
    if (FORCE and not KEEP_FLOW) or not st.get("approval_flow_id"):
        _, cur = call(c, "GET", "/approval-flows/current", query={"system_id": sid, "column_id": col_form},
                      allow=(404,))
        cur = cur if isinstance(cur, dict) else {}
        body = {"system_id": sid, "column_id": col_form, "flow": flow}
        cur = cur.get("flow") if isinstance(cur.get("flow"), dict) and cur["flow"].get("id") else cur
        if cur.get("id"):
            # 已有生效版本：新开一版再保存、启用
            _, ver = call(c, "POST", "/approval-flows/versions", {"system_id": sid, "column_id": col_form})
            body["id"] = ver["id"]
        _, data = call(c, "POST", "/approval-flows", body)
        _, en = call(c, "POST", f"/approval-flows/{data['id']}/enable", {"system_id": sid})
        st["approval_flow_id"] = data["id"]
        save_state(st)
        say("approval flow", data["id"], "enabled:", (en or {}).get("status") if isinstance(en, dict) else en)
    say("approval_flow_id", st["approval_flow_id"])


def step_snap():
    """「随手拍记录」普通表单（单据生成的来源单）：栏目、表单定义、发布。"""
    import snap_def
    c, st = client(), load_state()
    sid = st["system_id"]
    col = _column(c, st, "col_snap", sid, "form", "随手拍记录", st["group_main"])
    schema = snap_def.build()
    write_json("snap-definition.json", schema)
    if FORCE or not st.get("snap_definition_id"):
        _, data = call(c, "POST", "/forms/designer/definitions",
                       {"system_id": sid, "column_id": col, "schema": schema, "form_key": "snap"},
                       system_id=sid)
        st["snap_definition_id"] = data["id"]
        st.pop("snap_published_definition_id", None)
        save_state(st)
    say("snap_definition_id", st["snap_definition_id"])
    if st.get("snap_published_definition_id") != st["snap_definition_id"]:
        scopes = [
            {"name": "全员上报", "data_scope": "manage_own", "member_scope": "all", "sort_order": 0},
            {"name": "安全管理员", "data_scope": "manage_all", "member_scope": "custom",
             "iam_user_ids": [int(st["admin_member"]["id"])], "sort_order": 1},
        ]
        _, pub = call(c, "PUT", f"/system-apps/{sid}/columns/{col}/publish",
                      {"definition_id": st["snap_definition_id"], "scopes": scopes})
        st["snap_published_definition_id"] = st["snap_definition_id"]
        save_state(st)
        say("snap published", (pub or {}).get("id") if isinstance(pub, dict) else pub)


def _org(c, st):
    """印在文书上的单位名称：config.json 里写了就用它，没写用企业名称。"""
    import json
    import os
    cfg_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "config.json")
    if os.path.exists(cfg_path):
        with open(cfg_path, "r", encoding="utf-8") as fh:
            cfg = json.load(fh)
        if cfg.get("org"):
            return cfg["org"], cfg.get("dept") or "安全管理部门"
    _, me = call(c, "GET", "/auth/me")
    return me.get("company_name") or "本单位", "安全管理部门"


def step_print():
    import print_def
    c, st = client(), load_state()
    sid, cid = st["system_id"], st["col_hazard"]
    org, dept = _org(c, st)
    templates = st.setdefault("print_templates", {})
    _, existing = call(c, "GET", "/print-templates", query={"system_id": sid, "column_id": cid}, system_id=sid)
    items = existing if isinstance(existing, list) else (existing or {}).get("items") or []
    by_name = {t.get("name"): t.get("id") for t in items}
    for key, name, fn in print_def.TEMPLATES:
        data = fn(org, dept)
        info = print_def.check(data)
        write_json(f"print-{key}.json", data)
        tid = templates.get(key) or by_name.get(name)
        if tid:
            call(c, "PUT", f"/print-templates/{tid}", {"name": name, "data": data}, system_id=sid)
            say("print", key, "updated", tid, info)
        else:
            _, res = call(c, "POST", "/print-templates",
                          {"system_id": sid, "column_id": cid, "name": name, "data": data}, system_id=sid)
            tid = res["id"]
            say("print", key, "created", tid, info)
        templates[key] = tid
        save_state(st)
    call(c, "PATCH", f"/print-templates/{templates['notice']}/default", {}, system_id=sid)
    say("default →", templates["notice"])


def step_flows():
    import flows
    flows.step(force=FORCE)


def step_dashboard():
    """仪表盘：每次执行都按当前的数据流字段重新生成、保存、发布（保存只出新草稿，不发布成员看到的还是旧的）。"""
    import dashboard_def
    c, st = client(), load_state()
    sid, col = st["system_id"], st["col_dashboard"]
    if not st.get("flows", {}).get("detail"):
        say("先跑 python build.py flows")
        sys.exit(2)

    def source(key):
        fid = st["flows"][key]
        _, data = call(c, "GET", f"/system-apps/{sid}/dashboard/data-factory/flows/{fid}/fields")
        return {"flow_id": fid, "name": data.get("datasetName") or key,
                "fields": {f["fieldName"]: f["fieldId"] for f in data.get("fields") or []}}

    schema = dashboard_def.build(col, source("detail"), source("area"))
    write_json("dashboard.json", schema)
    _, saved = call(c, "POST", f"/system-apps/{sid}/columns/{col}/dashboard/definition", {"schema": schema})
    st["dashboard_definition_id"] = saved["id"]
    save_state(st)
    say("dashboard definition", saved["id"], "widgets", len(schema["widgets"]))
    _, pub = call(c, "PUT", f"/system-apps/{sid}/columns/{col}/publish",
                  {"definition_id": saved["id"],
                   "scopes": [{"name": "全员可看", "data_scope": "manage_all", "member_scope": "all",
                               "sort_order": 0}]})
    say("dashboard published", (pub or {}).get("id") if isinstance(pub, dict) else pub)


def step_messages():
    """消息推送：五条企业消息任务（新隐患、重大隐患、整改期限前后、验证期限当天）。"""
    import messages
    messages.step(force=FORCE)


def step_status():
    import json
    say(json.dumps(load_state(), ensure_ascii=False, indent=2))


STEPS = {"base": step_base, "snap": step_snap, "print": step_print, "flows": step_flows, "dashboard": step_dashboard,
         "messages": step_messages, "status": step_status}

if __name__ == "__main__":
    name = next((a for a in sys.argv[1:] if not a.startswith("--")), "status")
    if name not in STEPS:
        say("未知步骤：", name, "可选：", ", ".join(STEPS))
        sys.exit(2)
    STEPS[name]()
