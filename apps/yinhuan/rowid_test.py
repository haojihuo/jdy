# -*- coding: utf-8 -*-
"""实测：整单保存以后，子表行的内部编号（mongo_line_id）换不换。

在「随手拍记录」里建一条带 2 行子表的测试记录（位置以「〔测试〕」开头），记下行编号；
照页面编辑保存的做法把完整的 subform_values 再 PATCH 一次（内容不变），再记一次行编号；两次对比。
测完删掉这条记录。只读结论，不留数据。
"""
import json

from common import call, client, load_state, say

c, st = client(), load_state()
sid, col, def_id = st["system_id"], st["col_snap"], st["snap_definition_id"]
ctx = {"definition_id": def_id, "system_id": sid, "column_id": col}
rows = [
    {"h_description": "测试行一", "h_category": "电气安全", "h_risk_level": "一般"},
    {"h_description": "测试行二", "h_category": "消防安全", "h_risk_level": "较大"},
]


def lines(mid):
    _, data = call(c, "GET", "/forms/instances/subform-lines",
                   query={**ctx, "mongo_instance_id": mid, "subform_field_id": "hazards", "page": 1, "per_page": 50},
                   system_id=sid)
    items = data.get("items") if isinstance(data, dict) else data
    return [(x.get("line_no"), x.get("mongo_line_id"), (x.get("values") or {}).get("h_description")) for x in items or []]


_, made = call(c, "POST", "/forms/instances",
               {**ctx, "submit_mode": "submit",
                "root_values": {"area": "其他区域", "location": "〔测试〕行编号实测", "photos": []},
                "subform_values": {"hazards": rows}}, system_id=sid)
mid = made["mongo_instance_id"]
say("created", mid, "lines_inserted", made.get("lines_inserted"), "approval", made.get("approval"))
try:
    before = lines(mid)
    say("before", json.dumps(before, ensure_ascii=False))
    _, det = call(c, "GET", "/forms/instances/detail", query={**ctx, "mongo_instance_id": mid}, system_id=sid)
    say("detail subform rows keys", [sorted(r.keys()) for r in (det.get("subform_values") or {}).get("hazards", [])])
    say("detail root keys", sorted((det.get("root_values") or {}).keys()))
    call(c, "PATCH", "/forms/instances",
         {**ctx, "mongo_instance_id": mid, "root_values": {"remark": "保存一次"},
          "subform_values": {"hazards": rows}}, system_id=sid)
    after = lines(mid)
    say("after ", json.dumps(after, ensure_ascii=False))
    same = [b[1] for b in before] == [a[1] for a in after]
    say("RESULT 行编号保存后" + ("不变" if same else "全部换了" if not set(b[1] for b in before) & set(a[1] for a in after) else "部分换了"))
finally:
    call(c, "DELETE", "/forms/instances", {**ctx, "mongo_instance_id": mid}, system_id=sid, allow=(404, 409, 422))
    say("deleted", mid)
