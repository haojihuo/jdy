# -*- coding: utf-8 -*-
"""只读：量几个接口（表单、审批、单据生成、企业）的耗时，看是哪个服务慢。"""
import sys
import time

from common import client, call, load_state

c = client()
sid = load_state()["system_id"]
st = load_state().get("auto_test") or {}
chk = st.get("check") or {}
rounds = int(sys.argv[1]) if len(sys.argv) > 1 else 3
tests = [
    ("forms def pinned", "/forms/designer/definitions", {"system_id": sid, "definition_id": chk.get("def", 0)}),
    ("forms def by col", "/forms/designer/definitions", {"system_id": sid, "column_id": chk.get("col", 0)}),
    ("approval mine", "/approval-runtime/instances/mine", {"system_id": sid, "status": "all"}),
    ("docgen available", "/docgen/rules/available", {"system_id": sid, "column_id": chk.get("col", 0)}),
    ("company columns", f"/system-apps/{sid}/columns", {}),
]
for name, path, q in tests:
    out = []
    for _ in range(rounds):
        t0 = time.time()
        try:
            status, _ = call(c, "GET", path, query=q, timeout=40, allow=(400, 403, 404, 422, 500, 502, 504))
        except Exception as e:  # noqa: BLE001
            status = type(e).__name__
        out.append(f"{status} {time.time() - t0:.2f}s")
    print(name, out)
