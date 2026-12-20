# -*- coding: utf-8 -*-
"""摸接口返回的样子用的小脚本：python probe.py <动作> [参数]。只在搭建、排查时用。"""
import json
import sys

from common import call, client, load_state, say
from runtime import Hazard


def show(obj, limit=6000):
    text = json.dumps(obj, ensure_ascii=False, indent=1)
    say(text if len(text) <= limit else text[:limit] + "\n…(截断)")


def main():
    c = client()
    h = Hazard(c)
    st = load_state()
    act = sys.argv[1]
    if act == "create":
        me = h.me
        res = h.create({
            "source": "员工随手拍", "reporter": me, "report_dept": {"id": "1", "name": "无限测试企业"},
            "report_time": "2026-12-03 09:30:00", "area": "配电房", "location": "流程自测 · 可删除",
            "category": "电气安全", "risk_level": "一般", "description": "流程自测用的记录，测完删除。",
            "rectify_deadline": "2026-12-06", "verify_deadline": "2026-12-09",
        })
        show(res)
    elif act == "todos":
        show(h.todos())
    elif act == "instance":
        show(h.instance(sys.argv[2]))
    elif act == "detail":
        show(h.detail(sys.argv[2]))
    elif act == "patch":
        show(h.patch(sys.argv[2], json.loads(sys.argv[3])))
    elif act == "act":
        show(h.act(sys.argv[2], sys.argv[3], sys.argv[4] if len(sys.argv) > 4 else "",
                   sys.argv[5] if len(sys.argv) > 5 else None))
    elif act == "get":
        _, data = call(c, "GET", sys.argv[2], system_id=st["system_id"])
        show(data, int(sys.argv[3]) if len(sys.argv) > 3 else 6000)
    elif act == "list":
        _, data = call(c, "POST", "/forms/instances/query", {**h.ctx, "page": 1, "per_page": 50},
                       system_id=st["system_id"])
        show(data, 12000)
    elif act == "delete":
        _, data = call(c, "DELETE", "/forms/instances", {**h.ctx, "mongo_instance_id": sys.argv[2]},
                       system_id=st["system_id"])
        show(data)


if __name__ == "__main__":
    main()
