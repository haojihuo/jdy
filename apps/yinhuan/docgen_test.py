# -*- coding: utf-8 -*-
"""单据生成（docgen-service）在 5174 上的实测脚本。走网关 /api/v1/docgen/*，和页面一样的入口。

  python docgen_test.py meta              看两张表单的字段清单（配规则用）
  python docgen_test.py rule [--lock]     建「随手拍记录 → 隐患上报与治理」的规则并启用（已有就更新）；
                                          --lock = 隐患表单只能由规则生成（会挡住 demo_data.py / msg_test.py 的手工建单，测完要关）
  python docgen_test.py lockcheck         看隐患表单现在能不能手工新建（effective-access + 真建一条草稿试，建成了马上删）
  python docgen_test.py snap              建一条带 2 行隐患的随手拍测试记录（位置以「〔测试〕」开头）
  python docgen_test.py gen [记录号]      预览 → 生成 → 等任务跑完 → 看关系
  python docgen_test.py look [记录号]     只看预览和上查下查，不生成
  python docgen_test.py edge              边角情况：草稿来源、不存在的记录、改行加行、作废关联（先 snap + gen 过一遍）
  python docgen_test.py gapcheck          锁着的时候，不带 system_id + column_id 的建单请求拦不拦得住（先 rule --lock，测完 rule 关掉）
  python docgen_test.py clean             删掉测试记录和它们生成的隐患单（先结束审批再删）

规则号、测试记录号记在 state.json 的 docgen_* 里。
"""
import glob
import json
import os
import sys
import time

from common import HERE, call, client, load_state, save_state, say
from runtime import Hazard

c, st = client(), load_state()
SID = st["system_id"]
SNAP, SNAP_DEF = st["col_snap"], st["snap_definition_id"]
HAZ, HAZ_DEF = st["col_hazard"], st["definition_id"]
ME = st["admin_member"]
RULE_NAME = "随手拍拆成隐患单"

ROWS = [
    {"h_description": "〔测试〕配电箱门未关闭，箱内积尘，下方堆放纸箱。", "h_category": "电气安全", "h_risk_level": "较大",
     "h_suggestion": "清理积尘和杂物，箱门上锁。", "h_legal_basis": "《用电安全导则》GB/T 13869。"},
    {"h_description": "〔测试〕灭火器压力表指针在红区，检查卡未填写。", "h_category": "消防安全", "h_risk_level": "一般",
     "h_suggestion": "更换灭火器并补填检查卡。", "h_legal_basis": ""},
]


def dump(label, obj, limit=3000):
    text = json.dumps(obj, ensure_ascii=False, indent=1)
    say(label, text if len(text) <= limit else text[:limit] + " …")


def api(method, path, body=None, query=None, allow=()):
    return call(c, method, "/docgen" + path, body, query=query, system_id=SID, allow=allow)


def meta():
    _, cols = api("GET", "/meta/columns", query={"system_id": SID})
    dump("columns", cols)
    for col in (SNAP, HAZ):
        _, f = api("GET", "/meta/fields", query={"system_id": SID, "column_id": col})
        say("== column", col, "definition", f.get("definition_id"))
        for x in f["root"]:
            say("   ", x["id"], x["type"], x["label"], "必填" if x["required"] else "", "只读" if x["readonly"] else "",
                "" if x["writable"] else "不能当目标")
        for sf in f["subforms"]:
            say("   [子表]", sf["id"], sf["label"])
            for x in sf["columns"]:
                say("       ", x["id"], x["type"], x["label"], "必填" if x["required"] else "")


def rule_body():
    row = lambda t, f: {"target": t, "source": {"kind": "row", "field": f}}
    root = lambda t, f: {"target": t, "source": {"kind": "root", "field": f}}
    mappings = [
        {"target": "source", "source": {"kind": "const", "value": "员工随手拍"}},
        root("reporter", "reporter"), root("report_dept", "report_dept"), root("report_time", "report_time"),
        root("area", "area"), root("location", "location"), root("photos", "photos"),
        row("category", "h_category"), row("risk_level", "h_risk_level"), row("description", "h_description"),
        row("suggestion", "h_suggestion"), row("legal_basis", "h_legal_basis"),
    ]
    if "--with-ref" in sys.argv:
        mappings.append(root("snap_ref", "snap_no"))
    return {
        "name": RULE_NAME, "source_system_id": SID, "source_column_id": SNAP,
        "target_system_id": SID, "target_column_id": HAZ,
        "split_mode": "row", "source_subform_id": "hazards",
        "config": {"mappings": mappings, "manual": {"enabled": True}, "actor": {"mode": "source_creator"},
                   "submit_mode": "submit", "max_items": 50, "lock_target": "--lock" in sys.argv},
    }


def lockcheck():
    """「只能由规则生成」有没有生效：看两张表单的 effective-access，再试着手工在隐患表单里建一条草稿。"""
    for col in (HAZ, SNAP):
        _, acc = call(c, "GET", f"/system-apps/{SID}/columns/{col}/publish/effective-access", system_id=SID)
        acc = acc.get("data", acc) if isinstance(acc, dict) else acc
        say("effective-access", col, {k: acc.get(k) for k in ("can_create", "create_locked", "can_read", "can_mutate", "is_super_admin")})
    ctx = {"definition_id": HAZ_DEF, "system_id": SID, "column_id": HAZ}
    status, out = call(c, "POST", "/forms/instances",
                       {**ctx, "submit_mode": "draft", "root_values": {"location": "〔测试〕锁检查，锁着的时候建不出来"}},
                       system_id=SID, allow=(403, 422))
    say("manual create in hazard column →", status, out if status >= 400 else out.get("mongo_instance_id"))
    if status < 300 and out.get("mongo_instance_id"):
        s2, _ = call(c, "DELETE", "/forms/instances", {**ctx, "mongo_instance_id": out["mongo_instance_id"]}, system_id=SID,
                     allow=(404, 409, 422))
        say("  deleted the probe draft", s2)


def rule():
    rid = st.get("docgen_rule_id")
    if rid:
        _, cur = api("GET", f"/rules/{rid}", allow=(404,))
        if not isinstance(cur, dict) or not cur.get("rule"):
            rid = None
    if rid:
        body = {**rule_body(), "version": cur["rule"]["version"]}
        status, out = api("PUT", f"/rules/{rid}", body, allow=(409, 422))
    else:
        status, out = api("POST", "/rules", rule_body(), allow=(409, 422))
    dump(f"save {status}", out)
    if status >= 400:
        return
    rid = out["rule"]["id"]
    st["docgen_rule_id"] = rid
    save_state(st)
    status, out = api("POST", f"/rules/{rid}/enable", {}, allow=(409, 422))
    dump(f"enable {status}", out, 600)


def snap():
    h = Hazard(c)
    pics = sorted(glob.glob(os.path.join(HERE, "demo", "*.jpg")))[:1]
    photos = [h.upload(p) for p in pics]
    ctx = {"definition_id": SNAP_DEF, "system_id": SID, "column_id": SNAP}
    rows = ROWS if "--one" not in sys.argv else ROWS[:1]
    _, made = call(c, "POST", "/forms/instances",
                   {**ctx, "submit_mode": "submit",
                    "root_values": {"reporter": ME, "report_time": time.strftime("%Y-%m-%d %H:%M:%S"),
                                    "area": "其他区域", "location": "〔测试〕单据生成实测 " + time.strftime("%H%M%S"),
                                    "photos": photos, "remark": "单据生成实测，测完删除"},
                    "subform_values": {"hazards": rows}}, system_id=SID)
    mid = made["mongo_instance_id"]
    st.setdefault("docgen_test_snaps", []).append(mid)
    save_state(st)
    say("snap created", mid, "lines", made.get("lines_inserted"))
    return mid


def target(argv):
    ids = [a for a in argv if len(a) == 24]
    return ids or st.get("docgen_test_snaps", [])[-1:]


def links(record, column=None):
    _, out = api("GET", "/links", query={"system_id": SID, "column_id": column or SNAP, "record_id": record})
    return out


def look(argv):
    ids = target(argv)
    status, pv = api("POST", "/preview", {"rule_id": st["docgen_rule_id"], "record_ids": ids}, allow=(403, 404, 409, 422))
    dump(f"preview {status}", pv)
    for rid in ids:
        dump("links of " + rid, links(rid))
    return pv if status == 200 else None


def gen(argv):
    pv = look(argv)
    if not pv:
        return
    keys = [i["key"] for i in pv["items"] if i["status"] == "new"]
    if not keys:
        say("没有可生成的行")
        return
    body = {"run_token": pv["run_token"], "keys": keys}
    status, out = api("POST", "/run", body, allow=(409, 422))
    dump(f"run {status}", out, 800)
    if status >= 400:
        return
    if "--twice" in sys.argv:  # 同一个令牌再点一次：应该回同一个任务
        status2, out2 = api("POST", "/run", body, allow=(409, 422))
        say("run again", status2, "same job" if out2.get("job", {}).get("id") == out["job"]["id"] else out2)
    job_id = out["job"]["id"]
    t0 = time.time()
    while time.time() - t0 < 150:
        _, job = api("GET", f"/jobs/{job_id}")
        j = job["job"]
        say("  job", j["status"], "done", j.get("done_count"), "failed", j.get("failed_count"), "t+%ds" % (time.time() - t0))
        if j["status"] in ("done", "partial", "failed"):
            break
        time.sleep(5)
    dump("job", job)
    h = Hazard(c)
    for rid in target(argv):
        tree = links(rid)
        dump("links of " + rid, tree)
        for d in tree.get("down", []):
            det = h.detail(d["record_id"])
            rv = det.get("root_values") or {}
            say("  ->", d["record_id"], det.get("status"), "by", det.get("created_by"),
                {k: rv.get(k) for k in ("hazard_no", "source", "area", "location", "category", "risk_level", "snap_ref")},
                "photos", len(rv.get("photos") or []), "reporter", rv.get("reporter"), "time", rv.get("report_time"))
            dump("  up of generated", links(d["record_id"], HAZ), 700)
    todos = [(t.get("id"), t.get("node_name"), t.get("form_instance_id")) for t in h.todos().get("items", [])]
    say("my pending todos", todos)


def gapcheck():
    """上游现有的口子：建单请求不带 system_id + column_id 时网关不算发布权限。锁着的时候这样还建不建得出来？
    （先 rule --lock 再跑；建成了马上删。）"""
    for label, body, sid in (
        ("带 system_id+column_id", {"definition_id": HAZ_DEF, "system_id": SID, "column_id": HAZ}, SID),
        ("只带 definition_id", {"definition_id": HAZ_DEF}, None),
    ):
        status, out = call(c, "POST", "/forms/instances",
                           {**body, "submit_mode": "draft", "root_values": {"location": "〔测试〕口子检查"}},
                           system_id=sid, allow=(400, 403, 404, 422))
        mid = out.get("mongo_instance_id") if isinstance(out, dict) else None
        say(label, "→", status, mid or out)
        if status < 300 and mid:
            s2, _ = call(c, "DELETE", "/forms/instances",
                         {"definition_id": HAZ_DEF, "system_id": SID, "column_id": HAZ, "mongo_instance_id": mid},
                         system_id=SID, allow=(404, 409, 422))
            say("  deleted the probe draft", s2)


def brief(pv):
    """预览结果缩成几行：每一行的情况 + 汇总。"""
    if not isinstance(pv, dict) or "items" not in pv:
        return pv
    return {"items": [(i.get("record_title"), i.get("row_no"), i["status"], i.get("problems")) for i in pv["items"]],
            "records": [(r.get("title"), r.get("status"), r.get("orphans")) for r in pv.get("records", [])],
            "new_count": pv.get("new_count")}


def preview(ids):
    status, pv = api("POST", "/preview", {"rule_id": st["docgen_rule_id"], "record_ids": ids}, allow=(403, 404, 409, 422))
    return status, pv


def edge():
    """几种边角情况，都在最后一条测试记录上做（先 snap + gen 过一遍再跑）：
    草稿来源不让生成；改了一行的内容、加了一行以后预览怎么说；作废关联以后能重新生成；别人的任务号、不存在的记录。"""
    snap_ctx = {"definition_id": SNAP_DEF, "system_id": SID, "column_id": SNAP}
    last = st["docgen_test_snaps"][-1]

    say("== 1 草稿来源")
    _, made = call(c, "POST", "/forms/instances",
                   {**snap_ctx, "submit_mode": "draft",
                    "root_values": {"reporter": ME, "report_time": time.strftime("%Y-%m-%d %H:%M:%S"), "area": "其他区域",
                                    "location": "〔测试〕草稿来源"},
                    "subform_values": {"hazards": ROWS[:1]}}, system_id=SID)
    draft_id = made["mongo_instance_id"]
    s, pv = preview([draft_id])
    say("  preview", s, brief(pv))
    s2, _ = call(c, "DELETE", "/forms/instances", {**snap_ctx, "mongo_instance_id": draft_id}, system_id=SID, allow=(404, 409, 422))
    say("  draft deleted", s2)

    say("== 2 不存在的记录、乱写的任务号、空的选择")
    s, pv = preview(["0123456789abcdef01234567"])
    say("  preview missing", s, brief(pv))
    s, out = api("GET", "/jobs/999999", allow=(403, 404))
    say("  job 999999", s, out)
    s, out = api("POST", "/run", {"run_token": "not-a-token", "keys": ["x"]}, allow=(409, 422))
    say("  run with bad token", s, out)
    s, out = api("POST", "/preview", {"rule_id": st["docgen_rule_id"], "record_ids": []}, allow=(422,))
    say("  preview with no records", s, out)

    say("== 3 改了已生成那一行的内容、又加了一行")
    _, cur = call(c, "GET", "/forms/instances/detail", query={**snap_ctx, "mongo_instance_id": last}, system_id=SID)
    rows = [dict(r) for r in (cur.get("subform_values") or {}).get("hazards") or []]
    say("  rows before", len(rows))
    keep = [{k: r.get(k) for k in ("h_description", "h_category", "h_risk_level", "h_suggestion", "h_legal_basis")} for r in rows]
    keep[0]["h_description"] = (keep[0]["h_description"] or "") + "（补充：箱体接地线松动）"
    keep.append(ROWS[1])
    s, out = call(c, "PATCH", "/forms/instances",
                  {**snap_ctx, "mongo_instance_id": last, "root_values": {}, "subform_values": {"hazards": keep}},
                  system_id=SID, allow=(403, 409, 422))
    say("  patch", s, out if s >= 400 else "ok")
    s, pv = preview([last])
    say("  preview", s, brief(pv))
    dump("  links", links(last), 900)

    say("== 4 作废一条关联，再预览")
    down = links(last).get("down", [])
    if down:
        # 作废以后这张隐患单不再挂在随手拍记录下面，clean 靠这份清单找到它
        st.setdefault("docgen_test_voided", []).append(down[0]["record_id"])
        save_state(st)
        s, out = api("POST", f"/links/{down[0]['link_id'] if 'link_id' in down[0] else down[0]['id']}/void", {"reason": "测试：作废后重新生成"},
                     allow=(403, 404, 409, 422))
        say("  void", s, out if s >= 400 else "ok")
        s, pv = preview([last])
        say("  preview", s, brief(pv))
        dump("  links after void", links(last), 900)


def drop_hazard(h, rid):
    for t in h.todos().get("items", []):
        if t.get("form_instance_id") == rid:
            try:
                h.act(t["id"], "reject", "测试数据，结束流程")
            except Exception as e:
                say("  act failed", e)
    s, _ = call(c, "DELETE", "/forms/instances", {**h.ctx, "mongo_instance_id": rid}, system_id=SID, allow=(404, 409, 422))
    say("deleted generated", rid, s)


def clean():
    h = Hazard(c)
    for rid in list(st.get("docgen_test_voided", [])):
        drop_hazard(h, rid)
        st["docgen_test_voided"].remove(rid)
        save_state(st)
    for mid in list(st.get("docgen_test_snaps", [])):
        try:
            tree = links(mid)
        except Exception:
            tree = {}
        for d in tree.get("down", []):
            for t in h.todos().get("items", []):
                if t.get("form_instance_id") == d["record_id"]:
                    try:
                        h.act(t["id"], "reject", "测试数据，结束流程")
                    except Exception as e:
                        say("  act failed", e)
            call(c, "DELETE", "/forms/instances", {**h.ctx, "mongo_instance_id": d["record_id"]}, system_id=SID,
                 allow=(404, 409, 422))
            say("deleted generated", d["record_id"])
        call(c, "DELETE", "/forms/instances",
             {"definition_id": SNAP_DEF, "system_id": SID, "column_id": SNAP, "mongo_instance_id": mid}, system_id=SID,
             allow=(404, 409, 422))
        say("deleted snap", mid)
        st["docgen_test_snaps"].remove(mid)
        save_state(st)


if __name__ == "__main__":
    cmd = sys.argv[1] if len(sys.argv) > 1 else "meta"
    {"meta": meta, "rule": rule, "snap": snap, "gen": lambda: gen(sys.argv[2:]), "look": lambda: look(sys.argv[2:]),
     "clean": clean, "lockcheck": lockcheck, "edge": edge, "gapcheck": gapcheck}[cmd]()
