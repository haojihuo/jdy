# -*- coding: utf-8 -*-
"""只读为主的小探针（自动触发实测用）：python auto_peek.py patch409 | triggers | timing"""
import json
import sys
import time

from common import call, client, load_state, say

c, st = client(), load_state()
SID = st["system_id"]
T = st.get("auto_test", {})


def patch409():
    """流程办结以后的单据还能不能改：拿「没填整改人」那张上报单试（改的是 note，一个无关紧要的字段）。"""
    key = "report"
    ctx = {"definition_id": T[key]["def"], "system_id": SID, "column_id": T[key]["col"]}
    rid = [r for k, r in T["records"] if k == key][1]
    s, d = call(c, "GET", "/forms/instances/detail", query={**ctx, "mongo_instance_id": rid}, system_id=SID)
    say("detail", s, {k: d.get(k) for k in ("status", "approval_status", "locked", "editable", "can_edit")},
        json.dumps(d.get("root_values"), ensure_ascii=False)[:200])
    s, d = call(c, "PATCH", "/forms/instances", {**ctx, "mongo_instance_id": rid, "root_values": {"note": "办结后改一下"}},
                system_id=SID, allow=(403, 409, 422))
    say("patch", s, json.dumps(d, ensure_ascii=False)[:500])


def triggers():
    for key, rid in T["rules"].items():
        _, out = call(c, "GET", f"/docgen/rules/{rid}/triggers", query={"limit": 100}, system_id=SID)
        say("== rule", key, rid, out["rule"]["name"], "failed_count", out.get("failed_count"))
        for i in out.get("items", []):
            say("   ", i["id"], i["status"], i["flow_status"], "ended", i["ended_at"], "upd", i["updated_at"], "|",
                i["record_title"], "→", len(i["targets"]), "张", "|", i.get("reason") or "")
    _, rules = call(c, "GET", "/docgen/rules", query={"system_id": SID}, system_id=SID)
    items = rules.get("items") if isinstance(rules, dict) else rules
    for r in items or []:
        say("rule", r.get("id"), r.get("name"), r.get("status"), "auto_failed", r.get("auto_failed"), "auto_since", r.get("auto_since"),
            json.dumps((r.get("config") or {}).get("auto"), ensure_ascii=False), json.dumps((r.get("config") or {}).get("manual")))


def timing():
    """几个页面会调的接口各要多久（各调 3 次）。"""
    col = (T.get("rectify") or {}).get("col") or st["col_hazard"]
    for label, path, query in (
        ("meta/columns", "/docgen/meta/columns", {"system_id": SID}),
        ("meta/fields", "/docgen/meta/fields", {"system_id": SID, "column_id": col}),
        ("rules (by source)", "/docgen/rules", {"source_system_id": SID, "source_column_id": col}),
        ("rules/available", "/docgen/rules/available", {"system_id": SID, "column_id": col}),
        ("columns tree (platform)", f"/system-apps/{SID}/columns/tree", None),
    ):
        took = []
        for _ in range(3):
            t0 = time.time()
            s, out = call(c, "GET", path, query=query, system_id=SID, allow=(403, 404, 422))
            took.append(f"{s} {time.time() - t0:.2f}s")
        n = len(out.get("items", [])) if isinstance(out, dict) and isinstance(out.get("items"), list) else ""
        say(label, took, n)


if __name__ == "__main__":
    {"patch409": patch409, "triggers": triggers, "timing": timing}[sys.argv[1] if len(sys.argv) > 1 else "triggers"]()
