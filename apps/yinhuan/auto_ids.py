# -*- coding: utf-8 -*-
"""只读：自动触发测试（auto_test.py）前后核对用。

列出系统里的栏目、名下的待办、审批实例和各栏目上的生成规则；测试表单清掉以后，这里应该只剩正式的那几样。
"""
from common import client, call, load_state

c = client()
st = load_state()
sid = st["system_id"]
print("auto_test in state.json:", "auto_test" in st)

_, tree = call(c, "GET", f"/system-apps/{sid}/columns")
cols = tree.get("items") if isinstance(tree, dict) else tree
names = {x["id"]: x.get("name") for x in cols or []}
print("== columns", sorted(names.items()))

_, todos = call(c, "GET", "/approval-runtime/tasks/mine", query={"system_id": sid, "status": "pending"})
print("== pending todos")
for t in (todos.get("items") if isinstance(todos, dict) else todos) or []:
    print("  task", t.get("id"), "instance", t.get("instance_id"), "column", t.get("column_id"), names.get(t.get("column_id")), t.get("node_name"))

_, mine = call(c, "GET", "/approval-runtime/instances/mine", query={"system_id": sid, "status": "all"})
left = [i for i in (mine.get("items") if isinstance(mine, dict) else mine) or [] if i.get("column_id") not in names]
print("== approval instances whose column is gone:", [(i.get("id"), i.get("column_id"), i.get("status")) for i in left])

print("== rules")
for col in sorted(names):
    status, data = call(c, "GET", "/docgen/rules", query={"system_id": sid, "column_id": col}, allow=(403, 404, 422))
    for r in (data.get("items") if isinstance(data, dict) else []) or []:
        cfg = r.get("config") or {}
        print("  rule", r["id"], r["name"], r["status"], "source", col, "→", r.get("target_column_id"),
              "lock", cfg.get("lock_target"), "auto", (cfg.get("auto") or {}).get("enabled"), "auto_failed", r.get("auto_failed"))
