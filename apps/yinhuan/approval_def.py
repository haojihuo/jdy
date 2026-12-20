# -*- coding: utf-8 -*-
"""「隐患上报与治理」的审批流：待分派 → 待整改 → 待验证 → 待复核。

要点（依据 docs/yinhuan-research/01-审批流能力.md）：
- 驳回一律用「退回」（rollback，回上一步），不用「拒绝」（拒绝 = 整单终止且不能重提）。
  只有分派节点保留「拒绝」，当「不予受理」用。
- 整改人、验证人取表单成员字段，走到节点时按当时的值现算。
- 两个成员字段没填时转给安全管理员，不跳过。
- 不开自动通过：上报人恰好是整改人、整改人和验证人是同一人时都要本人处理。
- fieldId / memberFieldId 用的是表单字段 id（本表单 id 和 code 相同）。
"""


def _source(mode="member", members=None, field="", field_label="", strategy=None):
    cfg = {
        "mode": mode, "members": members or [], "roles": [],
        "memberFieldId": field, "memberFieldLabel": field_label, "memberFieldMulti": False,
        "deptLeaderLevel": 1,
    }
    if strategy:
        cfg["strategy"] = strategy
    return cfg


def _buttons(approve, reject=None, rollback=None, resume="restart"):
    return [
        {"key": "approve", "name": "同意", "label": approve, "enabled": True},
        {"key": "reject", "name": "拒绝", "label": reject or "拒绝", "enabled": bool(reject)},
        {"key": "transfer", "name": "转交", "label": "转交", "enabled": False, "candidates": []},
        {"key": "addSign", "name": "加签", "label": "加签", "enabled": False, "candidates": []},
        {"key": "rollback", "name": "退回", "label": rollback or "退回", "enabled": bool(rollback),
         "scope": "prev", "resumeMode": resume, "commentRequired": True},
    ]


def _fields(labels, ids):
    return [{"fieldId": fid, "label": labels[fid], "visibility": "editable"} for fid in ids]


def build(labels, admins, reviewers):
    """labels: {字段 id: 标题}；admins / reviewers: [{"id": "成员 id", "name": "姓名"}]"""
    fallback = {"autoApprove": [], "emptyPolicy": "toMember", "emptyPolicyMembers": admins}
    no_sign = {"enabled": False, "required": False}
    return {
        "nodes": [
            {
                "id": "appr_assign", "type": "approval", "name": "待分派",
                "approver": _source("member", admins, strategy="any"),
                "cc": _source("member"),
                "fields": _fields(labels, ["rectifier", "verifier", "rectify_deadline", "verify_deadline",
                                           "assign_remark", "risk_level", "category"]),
                "buttons": _buttons("分派", reject="不予受理", rollback="退回补充", resume="current"),
                "advanced": {"autoApprove": [], "emptyPolicy": "pause", "emptyPolicyMembers": []},
                "signature": dict(no_sign),
            },
            {
                "id": "appr_rectify", "type": "approval", "name": "待整改",
                "approver": _source("memberField", field="rectifier", field_label=labels["rectifier"], strategy="all"),
                "cc": _source("member"),
                "fields": _fields(labels, ["rectify_measures", "rectify_amount", "rectify_finished_at",
                                           "rectify_photos", "rectify_remark"]),
                "buttons": _buttons("提交整改", rollback="退回重新分派"),
                "advanced": dict(fallback),
                "signature": dict(no_sign),
            },
            {
                "id": "appr_verify", "type": "approval", "name": "待验证",
                "approver": _source("memberField", field="verifier", field_label=labels["verifier"], strategy="all"),
                "cc": _source("member"),
                # 验证人驳回时可以顺手重设整改期限
                "fields": _fields(labels, ["verify_result", "verify_time", "verify_opinion", "verify_photos",
                                           "rectify_deadline"]),
                "buttons": _buttons("验证通过", rollback="驳回整改"),
                "advanced": dict(fallback),
                "signature": dict(no_sign),
            },
            {
                "id": "appr_review", "type": "approval", "name": "待复核",
                "approver": _source("member", reviewers, strategy="any"),
                "cc": _source("initiator"),
                "fields": _fields(labels, ["review_result", "reviewer", "review_time", "review_opinion"]),
                "buttons": _buttons("复核通过", rollback="退回验证"),
                "advanced": {"autoApprove": [], "emptyPolicy": "pause", "emptyPolicyMembers": []},
                "signature": dict(no_sign),
            },
        ],
        "settings": {"revokeRule": "before_approve"},
    }
