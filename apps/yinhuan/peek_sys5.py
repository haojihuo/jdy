# -*- coding: utf-8 -*-
"""只读：看用户自己搭的系统 5（隐患治理，分环节的表单）每个栏目的表单设计、发布、审批流、数据条数。"""
import json
import os

from common import HERE, call, client, say

c = client()
SID = 5
_, cols = call(c, "GET", f"/system-apps/{SID}/columns")
cols = cols if isinstance(cols, list) else (cols or {}).get("items", [])
dump = {}
for col in cols:
    if col.get("node_type") not in ("form", "flow_form"):
        continue
    cid = col["id"]
    say("==", cid, col.get("node_type"), col.get("name"))
    s, d = call(c, "GET", "/forms/designer/definitions", query={"system_id": SID, "column_id": cid}, system_id=SID,
                allow=(400, 403, 404, 422))
    if s != 200:
        say("   designer", s, d)
        continue
    dump[cid] = d
    top = d.get("definition") if isinstance(d.get("definition"), dict) else d
    say("   designer keys", [k for k in d.keys()][:14],
        {k: top.get(k) for k in ("id", "definition_id", "status", "version", "published_at", "name") if top.get(k) is not None})
    schema = top.get("schema") or d.get("schema") or {}
    if isinstance(schema, str):
        schema = json.loads(schema)
    fields = schema.get("fieldSchema", [])
    say("   fields", len(fields))
    for f in fields:
        st = f.get("specialSettings") or {}
        opts = st.get("options") or st.get("optionList") or []
        note = ""
        if opts:
            note = " 选项:" + "/".join(str(o.get("label", o)) if isinstance(o, dict) else str(o) for o in opts[:8])
        for k in ("dataSource", "relation", "linkConfig", "sourceConfig", "fillRules", "defaultValueType", "scope", "range"):
            if st.get(k) not in (None, "", [], {}):
                note += f" {k}:" + json.dumps(st.get(k), ensure_ascii=False)[:160]
        say("     ", ("    " if f.get("parentId") else "") + str(f.get("id")), "|", f.get("type"), "|", f.get("label"),
            "| 必填" if f.get("required") else "", "| 只读" if f.get("readonly") else "", note)
    s, pub = call(c, "GET", f"/system-apps/{SID}/columns/{cid}/publish", system_id=SID, allow=(400, 403, 404, 405, 422))
    say("   publish", s, json.dumps(pub, ensure_ascii=False)[:400])
    s, flow = call(c, "GET", "/approval-flows/current", query={"system_id": SID, "column_id": cid}, system_id=SID,
                   allow=(400, 403, 404, 422))
    if s == 200 and isinstance(flow, dict):
        g = flow.get("graph") or flow.get("definition") or {}
        nodes = g.get("nodes") if isinstance(g, dict) else None
        say("   flow", {k: flow.get(k) for k in ("id", "status", "version", "enabled", "name") if flow.get(k) is not None},
            "nodes", [(n.get("type"), n.get("name") or (n.get("data") or {}).get("name")) for n in nodes or []])
        dump[f"flow_{cid}"] = flow
    else:
        say("   flow", s, json.dumps(flow, ensure_ascii=False)[:200])

with open(os.path.join(HERE, "out", "sys5-design.json"), "w", encoding="utf-8") as fh:
    json.dump(dump, fh, ensure_ascii=False, indent=1)
