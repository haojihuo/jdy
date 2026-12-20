# -*- coding: utf-8 -*-
"""把一条隐患从「待分派」走到关闭，中间验证驳回一次、复核退回一次。

    python e2e.py <mongo_instance_id>

每一步先核对当前节点是不是预期的那个，对不上就停，所以重复执行不会多办。
"""
import sys

from common import client, say
from runtime import Hazard


def current(h, mongo_id):
    for t in h.todos().get("items", []):
        if t.get("form_instance_id") == mongo_id:
            return t
    return None


def main():
    mongo_id = sys.argv[1]
    h = Hazard(client())
    me = h.me
    plan = [
        ("appr_assign", {"rectifier": me, "verifier": me, "rectify_deadline": "2026-12-06",
                         "verify_deadline": "2026-12-09", "assign_remark": "三天内整改完毕。"},
         "approve", "已分派"),
        ("appr_rectify", {"rectify_measures": "第一次整改：已清理。", "rectify_finished_at": "2026-12-04 10:00"},
         "approve", "整改完成"),
        ("appr_verify", {"verify_result": "不合格", "verify_opinion": "箱门仍未上锁，请重新整改。",
                         "rectify_deadline": "2026-12-08"},
         "rollback", "箱门仍未上锁，请重新整改。"),
        ("appr_rectify", {"rectify_measures": "第二次整改：已清理并加锁。", "rectify_finished_at": "2026-12-05 15:00"},
         "approve", "二次整改完成"),
        ("appr_verify", {"verify_result": "合格", "verify_time": "2026-12-05 16:00",
                         "verify_opinion": "整改符合安全要求，现场情况核实已消除，验证通过。"},
         "approve", "验证通过"),
        ("appr_review", {"review_result": "退回", "review_opinion": "验证照片缺失，请补充后再报。"},
         "rollback", "验证照片缺失，请补充后再报。"),
        ("appr_verify", {"verify_opinion": "整改符合安全要求，已补充核实，验证通过。"},
         "approve", "补充后验证通过"),
        ("appr_review", {"review_result": "通过", "reviewer": me, "review_time": "2026-12-05 17:00",
                         "review_opinion": "同意关闭。"},
         "approve", "复核通过"),
    ]
    for i, (node, values, action, comment) in enumerate(plan, 1):
        task = current(h, mongo_id)
        if not task:
            say(f"[{i}] 没有待办了，停。")
            break
        if task["node_id"] != node:
            say(f"[{i}] 当前在 {task['node_id']}（{task['node_name']}），预期 {node}，停。")
            break
        h.patch(mongo_id, values)
        res = h.act(task["id"], action, comment)
        inst = res.get("instance", res) if isinstance(res, dict) else {}
        say(f"[{i}] {task['node_name']} · {action} → 状态 {inst.get('status')}，当前节点 {inst.get('current_node_id')}")
    task = current(h, mongo_id)
    say("最后的待办：", (task or {}).get("node_name"))
    root = h.detail(mongo_id).get("root_values", {})
    say("整改措施：", root.get("rectify_measures"), "｜整改期限：", root.get("rectify_deadline"),
        "｜复核结论：", root.get("review_result"))


if __name__ == "__main__":
    main()
