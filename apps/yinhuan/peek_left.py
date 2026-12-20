# -*- coding: utf-8 -*-
"""只读：两张表单里现在各有多少条记录，有没有「〔测试〕」开头的留下来。"""
from common import call, client, load_state, say

c, st = client(), load_state()
SID = st["system_id"]
for name, col, did in (("随手拍记录", st["col_snap"], st["snap_definition_id"]),
                       ("隐患上报与治理", st["col_hazard"], st["definition_id"])):
    _, out = call(c, "POST", "/forms/instances/query",
                  {"definition_id": did, "system_id": SID, "column_id": col, "page": 1, "per_page": 200,
                   "field_ids": ["location", "source"]}, system_id=SID)
    rows = out.get("data") or out.get("items") or out.get("rows") or []
    if isinstance(rows, dict):
        rows = rows.get("data") or rows.get("items") or []
    say(name, "total", out.get("total", out.get("meta", {}).get("total") if isinstance(out.get("meta"), dict) else None), "rows", len(rows))
    if not rows:
        say("  keys", list(out.keys())[:12])
    for r in rows:
        vals = r.get("root_values") or r.get("values") or r
        loc = str(vals.get("location", ""))
        say("  ", r.get("mongo_instance_id") or r.get("_id"), r.get("status"), loc[:30], "| 来源:", vals.get("source", ""))
